<?php

namespace App\Services\Qris;

use App\Models\Order;
use App\Models\QrisTransaction;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\StoreSettlement;
use Illuminate\Support\Str;

class MockQrisGatewayAdapter implements QrisGatewayAdapterInterface
{
    public function __construct(
        protected EmvQrisGenerator $emvGenerator
    ) {}

    public function registerSubMerchant(Store $store, StoreQrisMerchant $merchant): array
    {
        $prefix = config('services.qris.master_nmid_prefix', 'ID1026');
        $nmid = $merchant->nmid ?: $prefix.str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
        $subMerchantId = $merchant->sub_merchant_id ?: 'SUB-'.strtoupper(Str::random(10));

        $staticPayload = $this->emvGenerator->generate(
            merchantName: $merchant->merchant_name,
            merchantCity: $merchant->merchant_city,
            nmid: $nmid,
            subMerchantId: $subMerchantId,
            amount: null,
            referenceId: null,
            postalCode: $merchant->postal_code ?? '10110'
        );

        $status = config('services.qris.auto_approve_mock', false)
            ? 'active'
            : 'pending_verification';

        return [
            'nmid' => $nmid,
            'sub_merchant_id' => $subMerchantId,
            'static_qris_payload' => $staticPayload,
            'status' => $status,
        ];
    }

    public function createDynamicQris(
        StoreQrisMerchant $merchant,
        string $referenceId,
        float $amount,
        int $expiresInMinutes = 15
    ): array {
        $nmid = $merchant->nmid ?: 'ID1026000000001';
        $subMerchantId = $merchant->sub_merchant_id ?: 'SUB-MASTER';

        $qrPayload = $this->emvGenerator->generate(
            merchantName: $merchant->merchant_name,
            merchantCity: $merchant->merchant_city,
            nmid: $nmid,
            subMerchantId: $subMerchantId,
            amount: $amount,
            referenceId: $referenceId,
            postalCode: $merchant->postal_code ?? '10110'
        );

        return [
            'gateway_transaction_id' => 'QRGW-'.strtoupper(Str::random(12)),
            'qr_payload' => $qrPayload,
            'expires_at' => now()->addMinutes($expiresInMinutes)->toIso8601String(),
        ];
    }

    public function inquireStatus(QrisTransaction $transaction): array
    {
        return [
            'status' => $transaction->status,
            'issuer_name' => $transaction->issuer_name,
            'rrn' => $transaction->rrn,
            'customer_pan' => $transaction->customer_pan,
            'paid_at' => $transaction->paid_at?->toIso8601String(),
        ];
    }

    public function disburseSettlement(StoreSettlement $settlement): array
    {
        return [
            'status' => 'completed',
            'external_reference' => 'DISB-'.date('Ymd').'-'.strtoupper(Str::random(8)),
            'processed_at' => now()->toIso8601String(),
        ];
    }

    public function createCharge(Order $order, float $amount, string $paymentMethod, array $params = []): array
    {
        $referenceId = $params['reference_id'] ?? 'QRIS-'.strtoupper(Str::random(10));
        $merchant = $order->store?->qrisMerchant;

        if ($merchant) {
            return $this->createDynamicQris($merchant, $referenceId, $amount);
        }

        $qrPayload = $this->emvGenerator->generate(
            merchantName: $order->store?->name ?? 'RIPOS MERCHANT',
            merchantCity: 'JAKARTA',
            nmid: 'ID1026000000000',
            subMerchantId: 'MASTER-POS',
            amount: $amount,
            referenceId: $referenceId
        );

        return [
            'gateway_transaction_id' => 'QRGW-'.strtoupper(Str::random(12)),
            'qr_payload' => $qrPayload,
            'expires_at' => now()->addMinutes(15)->toIso8601String(),
        ];
    }

    public function verifyWebhookSignature(string $signature, string $payload, ?string $secret = null): bool
    {
        $secretKey = $secret ?: config('services.qris.webhook_secret', 'pos_default_secret_token_123');
        $computed = hash_hmac('sha256', $payload, $secretKey);

        return hash_equals($computed, $signature);
    }

    public function processWebhook(array $payload): array
    {
        return app(QrisWebhookService::class)->processWebhookPayload($payload);
    }
}
