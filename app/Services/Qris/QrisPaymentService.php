<?php

namespace App\Services\Qris;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\QrisTransaction;
use App\Models\StoreQrisMerchant;
use App\Services\PosCheckoutService;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QrisPaymentService
{
    public function __construct(
        protected QrisGatewayAdapterInterface $gateway
    ) {}

    /**
     * Generate Dynamic QRIS payment record for a POS Order.
     */
    public function createDynamicQrisForOrder(Order $order, ?StoreQrisMerchant $merchant = null): QrisTransaction
    {
        $merchant = $merchant ?: StoreQrisMerchant::where('store_id', $order->store_id)->first();

        if (! $merchant) {
            throw new DomainException('Toko ini belum memiliki QRIS Merchant aktif. Silakan ajukan & aktivasi QRIS di menu Manajemen QRIS.');
        }

        if ($merchant->status !== 'active') {
            throw new DomainException("QRIS Merchant toko saat ini berstatus '{$merchant->status}' dan belum aktif untuk menerima transaksi.");
        }

        $grossAmount = round((float) $order->total_amount, 2);
        if ($grossAmount <= 0) {
            throw new DomainException('Nominal transaksi QRIS harus lebih dari Rp 0.');
        }

        $mdrRate = (float) $merchant->mdr_rate;
        $mdrFee = round($grossAmount * ($mdrRate / 100), 2);
        $netAmount = round($grossAmount - $mdrFee, 2);

        $storeCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $order->store?->code ?? 'STR'));
        $referenceId = 'QRIS-'.$storeCode.'-'.date('YmdHis').'-'.strtoupper(Str::random(6));

        $gatewayResponse = $this->gateway->createDynamicQris(
            merchant: $merchant,
            referenceId: $referenceId,
            amount: $grossAmount,
            expiresInMinutes: 15
        );

        $transaction = QrisTransaction::create([
            'tenant_id' => $order->tenant_id,
            'store_id' => $order->store_id,
            'store_qris_merchant_id' => $merchant->id,
            'order_id' => $order->id,
            'reference_id' => $referenceId,
            'gateway_transaction_id' => $gatewayResponse['gateway_transaction_id'],
            'qris_type' => 'dynamic',
            'qr_payload' => $gatewayResponse['qr_payload'],
            'gross_amount' => $grossAmount,
            'mdr_rate' => $mdrRate,
            'mdr_fee' => $mdrFee,
            'net_amount' => $netAmount,
            'status' => 'pending',
            'expires_at' => $gatewayResponse['expires_at'] ?? now()->addMinutes(15),
        ]);

        // Link gateway reference to OrderPayment record
        OrderPayment::where('order_id', $order->id)
            ->where('payment_method', 'qris')
            ->update([
                'gateway_transaction_id' => $referenceId,
                'payment_channel' => 'QRIS',
                'metadata' => [
                    'qris_transaction_id' => $transaction->id,
                    'nmid' => $merchant->nmid,
                ],
            ]);

        return $transaction;
    }

    /**
     * Inquire real-time QRIS status from gateway and auto-settle if paid.
     */
    public function inquireTransaction(QrisTransaction $transaction): QrisTransaction
    {
        if ($transaction->status === 'paid') {
            return $transaction;
        }

        if ($transaction->status === 'pending' && $transaction->expires_at && now()->greaterThan($transaction->expires_at)) {
            return $this->cancelOrExpireTransaction($transaction, 'expired');
        }

        $inquiry = $this->gateway->inquireStatus($transaction);

        if (($inquiry['status'] ?? null) === 'paid') {
            app(QrisWebhookService::class)->markTransactionAsPaid($transaction, [
                'issuer_name' => $inquiry['issuer_name'] ?? 'QRIS App',
                'rrn' => $inquiry['rrn'] ?? null,
                'customer_pan' => $inquiry['customer_pan'] ?? null,
                'paid_at' => $inquiry['paid_at'] ?? now(),
            ]);
        }

        return $transaction->fresh(['order', 'merchant']);
    }

    /**
     * Cancel or expire a pending QRIS transaction and cancel its unpaid POS order atomically.
     */
    public function cancelOrExpireTransaction(QrisTransaction $transaction, string $targetStatus = 'cancelled'): QrisTransaction
    {
        if (! in_array($targetStatus, ['cancelled', 'expired'], true)) {
            throw new DomainException('Status pembatalan QRIS tidak valid.');
        }

        return DB::transaction(function () use ($transaction, $targetStatus) {
            $lockedTx = QrisTransaction::where('id', $transaction->id)->lockForUpdate()->firstOrFail();
            if ($lockedTx->status !== 'pending') {
                return $lockedTx->fresh(['order', 'merchant']);
            }

            $lockedTx->update(['status' => $targetStatus]);

            if ($lockedTx->order_id) {
                $order = Order::where('id', $lockedTx->order_id)->lockForUpdate()->first();
                if ($order) {
                    app(PosCheckoutService::class)->cancelPendingQrisOrder($order);
                }
            }

            return $lockedTx->fresh(['order', 'merchant']);
        });
    }

    /**
     * Batch-expire all overdue pending QRIS transactions and clean up unpaid orders.
     */
    public function expireOverduePendingTransactions(): int
    {
        $overdue = QrisTransaction::where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($overdue as $tx) {
            $updated = $this->cancelOrExpireTransaction($tx, 'expired');
            if ($updated->status === 'expired') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Render crisp SVG markup locally for a QRIS payload string.
     */
    public function renderQrSvg(string $payload, int $scale = 8): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => false,
            'scale' => $scale,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
        ]);

        return (new QRCode($options))->render($payload);
    }

    /**
     * Render base64 SVG data URI safe for embedding in HTML / DomPDF without external network calls.
     */
    public function renderQrSvgDataUri(string $payload): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($this->renderQrSvg($payload, 8));
    }

    /**
     * Render binary PNG bytes for downloadable Static QRIS.
     */
    public function renderQrPngBinary(string $payload, int $scale = 12): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => false,
            'scale' => $scale,
            'addQuietzone' => true,
            'quietzoneSize' => 3,
            'imageTransparent' => false,
        ]);

        return (new QRCode($options))->render($payload);
    }

    /**
     * Generate print-ready A5 PDF poster for Store Static QRIS.
     */
    public function generateStaticPosterPdf(StoreQrisMerchant $merchant)
    {
        if (! $merchant->static_qris_payload) {
            throw new DomainException('Payload QRIS Statis belum tersedia untuk toko ini.');
        }

        $qrSvgDataUri = $this->renderQrSvgDataUri($merchant->static_qris_payload);

        return Pdf::loadView('qris.poster-a5', [
            'merchant' => $merchant->loadMissing('store'),
            'qrImage' => $qrSvgDataUri,
        ])->setPaper('a5', 'portrait');
    }
}
