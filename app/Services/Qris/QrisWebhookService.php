<?php

namespace App\Services\Qris;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\QrisTransaction;
use App\Models\QrisWebhookLog;
use App\Models\StoreQrisMerchant;
use App\Services\PosCheckoutService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QrisWebhookService
{
    public function __construct(
        protected QrisGatewayAdapterInterface $gateway
    ) {}

    public function verifySignature(string $signature, string $rawPayload, ?string $secret = null): bool
    {
        return $this->gateway->verifyWebhookSignature($signature, $rawPayload, $secret);
    }

    /**
     * Process incoming QRIS payment notification with idempotency, signature audit,
     * row-level locking, ledger MDR split, and automatic POS order finalization.
     */
    public function processWebhookPayload(array $payload, ?string $signature = null): array
    {
        $provider = (string) ($payload['provider'] ?? config('services.qris.driver', 'mock'));
        $eventId = $payload['event_id'] ?? $payload['id'] ?? null;
        $referenceId = $payload['reference_id'] ?? $payload['external_id'] ?? null;
        $eventType = $payload['event_type'] ?? 'qris.payment';

        if (! $eventId) {
            throw new DomainException('Payload webhook QRIS wajib menyertakan event_id.');
        }

        // Idempotency guard before heavy transaction work
        $existingLog = QrisWebhookLog::where('provider', $provider)
            ->where('event_id', $eventId)
            ->first();

        if ($existingLog) {
            return [
                'status' => 'already_processed',
                'message' => 'Webhook QRIS ini sudah pernah diproses sebelumnya (Idempotent).',
                'webhook_id' => $existingLog->id,
                'reference_id' => $existingLog->reference_id,
            ];
        }

        return DB::transaction(function () use ($payload, $provider, $eventId, $referenceId, $eventType, $signature) {
            // Double-check idempotency inside transaction
            $existingInsideTx = QrisWebhookLog::where('provider', $provider)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();

            if ($existingInsideTx) {
                return [
                    'status' => 'already_processed',
                    'message' => 'Webhook QRIS ini sudah pernah diproses sebelumnya (Idempotent).',
                    'webhook_id' => $existingInsideTx->id,
                    'reference_id' => $existingInsideTx->reference_id,
                ];
            }

            $incomingStatus = strtolower((string) ($payload['status'] ?? $payload['transaction_status'] ?? 'paid'));
            $normalizedStatus = match ($incomingStatus) {
                'paid', 'settlement', 'capture', 'success', 'completed', 'succeeded' => 'paid',
                'expired', 'expire' => 'expired',
                'failed', 'deny', 'cancel', 'cancelled' => 'failed',
                default => 'pending',
            };

            $transaction = null;
            if ($referenceId) {
                $transaction = QrisTransaction::where('reference_id', $referenceId)
                    ->lockForUpdate()
                    ->first();
            }

            $reportedAmount = $payload['amount'] ?? $payload['gross_amount'] ?? null;
            if (
                $transaction
                && $normalizedStatus === 'paid'
                && $reportedAmount !== null
                && abs((float) $reportedAmount - (float) $transaction->gross_amount) >= 0.01
            ) {
                throw new DomainException('Nominal webhook QRIS tidak sesuai dengan nominal transaksi.');
            }

            $merchant = null;
            if ($transaction) {
                $merchant = StoreQrisMerchant::where('id', $transaction->store_qris_merchant_id)
                    ->lockForUpdate()
                    ->first();
            } else {
                // Static QRIS (Counter / Table scan) without prior Dynamic QrisTransaction record
                $merchant = $this->resolveMerchantFromStaticPayload($payload);
                if ($merchant && $normalizedStatus === 'paid') {
                    $grossAmount = round((float) ($payload['amount'] ?? $payload['gross_amount'] ?? 0), 2);
                    if ($grossAmount <= 0) {
                        throw new DomainException('Nominal pembayaran QRIS Statis harus lebih dari 0.');
                    }

                    $mdrRate = (float) $merchant->mdr_rate;
                    $mdrFee = round($grossAmount * ($mdrRate / 100), 2);
                    $netAmount = round($grossAmount - $mdrFee, 2);

                    $transaction = QrisTransaction::create([
                        'tenant_id' => $merchant->tenant_id,
                        'store_id' => $merchant->store_id,
                        'store_qris_merchant_id' => $merchant->id,
                        'order_id' => null,
                        'reference_id' => $referenceId ?: 'STATIC-'.date('YmdHis').'-'.strtoupper(Str::random(6)),
                        'gateway_transaction_id' => $payload['gateway_transaction_id'] ?? ('QRGW-'.strtoupper(Str::random(10))),
                        'qris_type' => 'static',
                        'qr_payload' => $merchant->static_qris_payload,
                        'gross_amount' => $grossAmount,
                        'mdr_rate' => $mdrRate,
                        'mdr_fee' => $mdrFee,
                        'net_amount' => $netAmount,
                        'status' => 'pending',
                    ]);
                }
            }

            if ($transaction && $normalizedStatus === 'paid') {
                $transaction = $this->applyPaidTransitionLocked($transaction, $merchant, $payload);
            } elseif ($transaction && in_array($normalizedStatus, ['expired', 'failed'], true) && $transaction->status === 'pending') {
                $transaction->update(['status' => $normalizedStatus]);
                if ($transaction->order_id) {
                    $order = Order::where('id', $transaction->order_id)
                        ->lockForUpdate()
                        ->first();
                    if ($order) {
                        app(PosCheckoutService::class)->cancelPendingQrisOrder($order);
                    }
                }
            }

            $log = QrisWebhookLog::create([
                'tenant_id' => $merchant?->tenant_id ?? $transaction?->tenant_id,
                'store_id' => $merchant?->store_id ?? $transaction?->store_id,
                'qris_transaction_id' => $transaction?->id,
                'provider' => $provider,
                'event_id' => $eventId,
                'reference_id' => $transaction?->reference_id ?? $referenceId,
                'event_type' => $eventType,
                'signature' => $signature,
                'payload' => $payload,
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            return [
                'status' => 'processed',
                'qris_status' => $transaction?->status ?? $normalizedStatus,
                'webhook_id' => $log->id,
                'transaction_id' => $transaction?->id,
                'reference_id' => $transaction?->reference_id,
                'order_id' => $transaction?->order_id,
            ];
        });
    }

    /**
     * Mark a pending QRIS transaction as paid atomically (used by inquiry or internal trigger).
     */
    public function markTransactionAsPaid(QrisTransaction $transaction, array $meta = []): QrisTransaction
    {
        return DB::transaction(function () use ($transaction, $meta) {
            $lockedTx = QrisTransaction::where('id', $transaction->id)->lockForUpdate()->firstOrFail();
            $merchant = StoreQrisMerchant::where('id', $lockedTx->store_qris_merchant_id)->lockForUpdate()->firstOrFail();

            return $this->applyPaidTransitionLocked($lockedTx, $merchant, $meta);
        });
    }

    private function applyPaidTransitionLocked(
        QrisTransaction $transaction,
        ?StoreQrisMerchant $merchant,
        array $payload
    ): QrisTransaction {
        if ($transaction->status === 'paid') {
            return $transaction;
        }

        if ($transaction->status !== 'pending') {
            return $transaction;
        }

        $issuerName = $payload['issuer_name'] ?? $payload['payment_channel'] ?? $payload['ewallet'] ?? 'QRIS E-Wallet';
        $rrn = $payload['rrn'] ?? $payload['approval_code'] ?? ('RRN'.random_int(100000000000, 999999999999));

        $transaction->update([
            'status' => 'paid',
            'issuer_name' => $issuerName,
            'customer_pan' => $payload['customer_pan'] ?? $transaction->customer_pan,
            'rrn' => $rrn,
            'paid_at' => ! empty($payload['paid_at']) ? $payload['paid_at'] : now(),
            'metadata' => array_merge($transaction->metadata ?? [], ['webhook_rrn' => $rrn]),
        ]);

        // Credit merchant's net balance atomically under row lock
        if ($merchant) {
            $merchant->available_balance = round((float) $merchant->available_balance + (float) $transaction->net_amount, 2);
            $merchant->save();
        }

        // Update linked POS Order & OrderPayment to PAID & finalize inventory/commission/loyalty
        if ($transaction->order_id) {
            $order = Order::where('id', $transaction->order_id)->lockForUpdate()->first();
            if ($order) {
                OrderPayment::where('order_id', $order->id)
                    ->where(function ($q) use ($transaction) {
                        $q->where('gateway_transaction_id', $transaction->reference_id)
                            ->orWhere('payment_method', 'qris');
                    })
                    ->update([
                        'status' => 'success',
                        'payment_channel' => $issuerName,
                        'reference_number' => $transaction->reference_id,
                        'approval_code' => $rrn,
                    ]);

                app(PosCheckoutService::class)->finalizePendingQrisOrder(
                    order: $order,
                    referenceNumber: $transaction->reference_id,
                    approvalCode: $rrn
                );
            }
        }

        return $transaction->fresh();
    }

    private function resolveMerchantFromStaticPayload(array $payload): ?StoreQrisMerchant
    {
        $query = StoreQrisMerchant::query()->lockForUpdate();

        if (! empty($payload['store_qris_merchant_id'])) {
            return $query->where('id', $payload['store_qris_merchant_id'])->first();
        }

        if (! empty($payload['nmid'])) {
            return $query->where('nmid', $payload['nmid'])->first();
        }

        if (! empty($payload['sub_merchant_id'])) {
            return $query->where('sub_merchant_id', $payload['sub_merchant_id'])->first();
        }

        if (! empty($payload['store_id'])) {
            return $query->where('store_id', $payload['store_id'])->first();
        }

        return null;
    }
}
