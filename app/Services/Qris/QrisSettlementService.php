<?php

namespace App\Services\Qris;

use App\Models\StoreQrisMerchant;
use App\Models\StoreSettlement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QrisSettlementService
{
    public function __construct(
        protected QrisGatewayAdapterInterface $gateway
    ) {}

    /**
     * Withdraw available QRIS balance to the store's registered bank account atomically.
     */
    public function requestSettlement(
        StoreQrisMerchant $merchant,
        float $amount,
        ?User $requestedBy = null,
        ?string $notes = null
    ): StoreSettlement {
        $amount = round($amount, 2);
        if ($amount < 10000) {
            throw new DomainException('Minimal penarikan saldo QRIS adalah Rp 10.000.');
        }

        return DB::transaction(function () use ($merchant, $amount, $requestedBy, $notes) {
            $lockedMerchant = StoreQrisMerchant::where('id', $merchant->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedMerchant->status !== 'active') {
                throw new DomainException('Penarikan dana hanya dapat dilakukan oleh QRIS Merchant yang berstatus aktif.');
            }

            if (empty($lockedMerchant->bank_account_number) || empty($lockedMerchant->bank_code)) {
                throw new DomainException('Harap lengkapi rekening bank pencairan toko terlebih dahulu sebelum menarik saldo.');
            }

            $available = (float) $lockedMerchant->available_balance;
            if ($amount > $available) {
                throw new DomainException(
                    'Saldo siap cair tidak mencukupi. Saldo tersedia: Rp '.number_format($available, 0, ',', '.')
                );
            }

            $transferFee = min((float) config('services.qris.transfer_fee', 2500), $amount);
            $netDisbursed = max(0, round($amount - $transferFee, 2));

            // Deduct available balance and hold in pending_balance until disbursement settles
            $lockedMerchant->available_balance = round($available - $amount, 2);
            $lockedMerchant->pending_balance = round((float) $lockedMerchant->pending_balance + $amount, 2);
            $lockedMerchant->save();

            $settlementNumber = 'STL-'.date('YmdHis').'-'.strtoupper(Str::random(5));

            $settlement = StoreSettlement::create([
                'tenant_id' => $lockedMerchant->tenant_id,
                'store_id' => $lockedMerchant->store_id,
                'store_qris_merchant_id' => $lockedMerchant->id,
                'requested_by' => $requestedBy?->id ?? auth()->id(),
                'settlement_number' => $settlementNumber,
                'amount' => $amount,
                'transfer_fee' => $transferFee,
                'net_disbursed' => $netDisbursed,
                'bank_code' => $lockedMerchant->bank_code,
                'bank_name' => $lockedMerchant->bank_name ?: $lockedMerchant->bank_code,
                'bank_account_number' => $lockedMerchant->bank_account_number,
                'bank_account_holder' => $lockedMerchant->bank_account_holder ?: $lockedMerchant->owner_name,
                'status' => 'processing',
                'notes' => $notes,
            ]);

            $result = $this->gateway->disburseSettlement($settlement);

            if (($result['status'] ?? 'completed') === 'completed') {
                $settlement->update([
                    'status' => 'completed',
                    'external_reference' => $result['external_reference'] ?? null,
                    'processed_at' => $result['processed_at'] ?? now(),
                ]);

                $lockedMerchant->pending_balance = max(0, round((float) $lockedMerchant->pending_balance - $amount, 2));
                $lockedMerchant->total_settled = round((float) $lockedMerchant->total_settled + $amount, 2);
                $lockedMerchant->save();
            }

            return $settlement->fresh(['merchant', 'requester']);
        });
    }
}
