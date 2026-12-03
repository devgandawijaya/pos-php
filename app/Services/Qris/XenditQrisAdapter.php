<?php

namespace App\Services\Qris;

use App\Models\Order;
use App\Models\QrisTransaction;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\StoreSettlement;
use DomainException;

/**
 * Adapter blueprint for Indonesian Payment Gateways (Xendit / Midtrans / Duitku).
 * Implements QrisGatewayAdapterInterface so drivers can switch via QRIS_GATEWAY_DRIVER.
 */
class XenditQrisAdapter implements QrisGatewayAdapterInterface
{
    public function __construct(
        protected EmvQrisGenerator $emvGenerator
    ) {}

    public function registerSubMerchant(Store $store, StoreQrisMerchant $merchant): array
    {
        // Production integration hook: POST https://api.xendit.co/v2/accounts (xenPlatform sub-account)
        throw new DomainException('Xendit Sub-Merchant API key belum dikonfigurasi pada environment.');
    }

    public function createDynamicQris(
        StoreQrisMerchant $merchant,
        string $referenceId,
        float $amount,
        int $expiresInMinutes = 15
    ): array {
        // Production integration hook: POST https://api.xendit.co/qr_codes with for-user-id header
        throw new DomainException('Xendit QRIS API key belum dikonfigurasi pada environment.');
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
        throw new DomainException('Xendit Disbursement API key belum dikonfigurasi pada environment.');
    }

    public function createCharge(Order $order, float $amount, string $paymentMethod, array $params = []): array
    {
        throw new DomainException('Xendit QRIS API key belum dikonfigurasi pada environment.');
    }

    public function verifyWebhookSignature(string $signature, string $payload, ?string $secret = null): bool
    {
        $callbackToken = $secret ?: (string) config('services.qris.webhook_secret', '');

        return $callbackToken !== '' && hash_equals($callbackToken, $signature);
    }

    public function processWebhook(array $payload): array
    {
        return app(QrisWebhookService::class)->processWebhookPayload($payload);
    }
}
