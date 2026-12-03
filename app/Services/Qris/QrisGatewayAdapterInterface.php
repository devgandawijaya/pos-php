<?php

namespace App\Services\Qris;

use App\Contracts\PaymentGatewayInterface;
use App\Models\QrisTransaction;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\StoreSettlement;

interface QrisGatewayAdapterInterface extends PaymentGatewayInterface
{
    /**
     * Register store as a QRIS sub-merchant under the master aggregator account.
     *
     * @return array{nmid: string, sub_merchant_id: string, static_qris_payload: string, status: string}
     */
    public function registerSubMerchant(Store $store, StoreQrisMerchant $merchant): array;

    /**
     * Generate dynamic QRIS charge payload for an exact transaction amount.
     *
     * @return array{gateway_transaction_id: string, qr_payload: string, expires_at: string}
     */
    public function createDynamicQris(
        StoreQrisMerchant $merchant,
        string $referenceId,
        float $amount,
        int $expiresInMinutes = 15
    ): array;

    /**
     * Inquire real-time QRIS payment status from provider.
     *
     * @return array{status: string, issuer_name?: string|null, rrn?: string|null, customer_pan?: string|null, paid_at?: string|null}
     */
    public function inquireStatus(QrisTransaction $transaction): array;

    /**
     * Execute bank disbursement for store QRIS settlement.
     *
     * @return array{status: string, external_reference: string, processed_at: string}
     */
    public function disburseSettlement(StoreSettlement $settlement): array;
}
