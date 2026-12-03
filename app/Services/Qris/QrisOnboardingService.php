<?php

namespace App\Services\Qris;

use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class QrisOnboardingService
{
    public function __construct(
        protected QrisGatewayAdapterInterface $gateway
    ) {}

    /**
     * Submit 1x QRIS Merchant onboarding for a Store (strictly 1 Store = 1 QRIS Merchant).
     */
    public function submitOnboarding(Store $store, array $data, ?User $submittedBy = null): StoreQrisMerchant
    {
        return DB::transaction(function () use ($store, $data, $submittedBy) {
            // Lock Store row to eliminate concurrent duplicate registration race conditions
            $lockedStore = Store::where('id', $store->id)->lockForUpdate()->firstOrFail();

            $existing = StoreQrisMerchant::where('store_id', $lockedStore->id)->lockForUpdate()->first();
            if ($existing && $existing->status !== 'rejected') {
                throw new DomainException('Toko ini sudah terdaftar atau pernah mengajukan QRIS Merchant (maksimal 1 QRIS per toko).');
            }

            $ktpPath = $existing?->ktp_image_path;
            if (! empty($data['ktp_image']) && $data['ktp_image'] instanceof UploadedFile) {
                $ktpPath = $data['ktp_image']->store("qris-kyc/{$lockedStore->tenant_id}/{$lockedStore->id}", 'public');
            } elseif (! empty($data['ktp_image_path'])) {
                $ktpPath = $data['ktp_image_path'];
            }

            $storePhotoPath = $existing?->store_photo_path;
            if (! empty($data['store_photo']) && $data['store_photo'] instanceof UploadedFile) {
                $storePhotoPath = $data['store_photo']->store("qris-kyc/{$lockedStore->tenant_id}/{$lockedStore->id}", 'public');
            } elseif (! empty($data['store_photo_path'])) {
                $storePhotoPath = $data['store_photo_path'];
            }

            $merchantName = strtoupper(substr(trim($data['merchant_name'] ?? $lockedStore->name), 0, 25));
            $merchantCity = strtoupper(substr(trim($data['merchant_city'] ?? 'JAKARTA'), 0, 15));

            $merchant = $existing ?: new StoreQrisMerchant([
                'tenant_id' => $lockedStore->tenant_id,
                'store_id' => $lockedStore->id,
                'available_balance' => 0,
                'pending_balance' => 0,
                'total_settled' => 0,
            ]);

            $merchant->fill([
                'merchant_name' => $merchantName,
                'merchant_city' => $merchantCity,
                'postal_code' => $data['postal_code'] ?? '10110',
                'gateway_provider' => config('services.qris.driver', 'mock'),
                'mdr_rate' => (float) config('services.qris.default_mdr_rate', 0.70),
                'owner_name' => trim($data['owner_name']),
                'owner_nik' => trim($data['owner_nik']),
                'business_type' => $data['business_type'] ?? 'usaha_kecil',
                'ktp_image_path' => $ktpPath,
                'store_photo_path' => $storePhotoPath,
                'bank_code' => ! empty($data['bank_code']) ? strtoupper(trim($data['bank_code'])) : $merchant->bank_code,
                'bank_name' => $data['bank_name'] ?? $merchant->bank_name,
                'bank_account_number' => $data['bank_account_number'] ?? $merchant->bank_account_number,
                'bank_account_holder' => $data['bank_account_holder'] ?? $merchant->bank_account_holder,
                'status' => 'pending_verification',
                'rejection_reason' => null,
                'submitted_by' => $submittedBy?->id ?? auth()->id(),
                'submitted_at' => now(),
            ]);

            $registration = $this->gateway->registerSubMerchant($lockedStore, $merchant);

            $merchant->nmid = $registration['nmid'];
            $merchant->sub_merchant_id = $registration['sub_merchant_id'];
            $merchant->static_qris_payload = $registration['static_qris_payload'];
            $merchant->status = $registration['status'] ?? 'pending_verification';

            if ($merchant->status === 'active') {
                $merchant->verified_at = now();
            }

            $merchant->save();

            return $merchant;
        });
    }

    /**
     * Verify, approve, reject, or suspend a store QRIS merchant (Platform Admin / Verification Desk).
     */
    public function verifyMerchant(
        StoreQrisMerchant $merchant,
        string $status,
        ?User $verifier = null,
        ?string $rejectionReason = null
    ): StoreQrisMerchant {
        if (! in_array($status, ['active', 'rejected', 'suspended', 'pending_verification'], true)) {
            throw new DomainException('Status verifikasi QRIS Merchant tidak valid.');
        }

        if ($status === 'rejected' && empty(trim((string) $rejectionReason))) {
            throw new DomainException('Alasan penolakan wajib diisi jika pengajuan ditolak.');
        }

        $merchant->update([
            'status' => $status,
            'rejection_reason' => $status === 'rejected' ? trim((string) $rejectionReason) : null,
            'verified_by' => $verifier?->id ?? auth()->id(),
            'verified_at' => $status === 'active' ? now() : $merchant->verified_at,
        ]);

        return $merchant->fresh();
    }

    /**
     * Update settlement bank account for an existing store QRIS merchant.
     */
    public function updateBankAccount(StoreQrisMerchant $merchant, array $bankData): StoreQrisMerchant
    {
        $merchant->update([
            'bank_code' => strtoupper(trim($bankData['bank_code'])),
            'bank_name' => trim($bankData['bank_name']),
            'bank_account_number' => trim($bankData['bank_account_number']),
            'bank_account_holder' => strtoupper(trim($bankData['bank_account_holder'])),
        ]);

        return $merchant->fresh();
    }
}
