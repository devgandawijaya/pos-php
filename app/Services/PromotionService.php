<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\PromotionUsage;
use DomainException;

class PromotionService
{
    /**
     * Validate coupon code against cart/order payload and compute discount deterministically.
     */
    public function validateCoupon(
        string $code,
        float $subtotal,
        array $cartItems = [],
        ?Customer $customer = null,
        ?string $tenantId = null
    ): array {
        $code = strtoupper(trim($code));
        $tenantId = $tenantId ?? auth()->user()?->tenant_id;

        $promotion = Promotion::where('tenant_id', $tenantId)
            ->whereRaw('UPPER(code) = ?', [$code])
            ->first();

        if (! $promotion) {
            throw new DomainException("Kupon atau kode promo '{$code}' tidak ditemukan.");
        }

        if (! $promotion->isValidNow()) {
            if (! $promotion->is_active) {
                throw new DomainException("Kode promo '{$code}' sudah tidak aktif.");
            }
            if ($promotion->usage_limit !== null && $promotion->usage_count >= $promotion->usage_limit) {
                throw new DomainException("Batas kuota penggunaan promo '{$code}' sudah habis.");
            }
            throw new DomainException("Kode promo '{$code}' belum berlaku atau sudah kedaluwarsa.");
        }

        // Minimum order purchase requirement
        if ($subtotal < (float) $promotion->min_order_amount) {
            throw new DomainException(
                "Minimal pembelanjaan untuk promo '{$code}' adalah Rp ".number_format($promotion->min_order_amount, 0, ',', '.').' (Subtotal saat ini: Rp '.number_format($subtotal, 0, ',', '.').').'
            );
        }

        // Target validation & eligible item filtering
        if ($promotion->target_type === 'customer_group' && $promotion->target_id) {
            if (! $customer || $customer->customer_group_id !== $promotion->target_id) {
                throw new DomainException("Promo '{$code}' khusus untuk grup pelanggan tertentu.");
            }
        }

        $eligibleItems = $cartItems;
        $eligibleSubtotal = $subtotal;

        if (in_array($promotion->target_type, ['product', 'category'], true) && $promotion->target_id) {
            $productIdsToFetch = [];
            foreach ($cartItems as $item) {
                if ($promotion->target_type === 'category' && empty($item['category_id']) && ! empty($item['product_id'])) {
                    $productIdsToFetch[] = $item['product_id'];
                }
            }
            $categoryMap = ! empty($productIdsToFetch)
                ? Product::where('tenant_id', $tenantId)
                    ->whereIn('id', array_unique($productIdsToFetch))
                    ->pluck('category_id', 'id')
                    ->toArray()
                : [];

            $eligibleItems = array_values(array_filter($cartItems, function ($item) use ($promotion, $categoryMap) {
                $itemProductId = $item['product_id'] ?? ($item['product']->id ?? null);
                if ($promotion->target_type === 'product') {
                    return $itemProductId === $promotion->target_id;
                }

                $itemCategoryId = $item['category_id'] ?? ($item['product']->category_id ?? ($itemProductId ? ($categoryMap[$itemProductId] ?? null) : null));

                return $itemCategoryId === $promotion->target_id;
            }));

            if (empty($eligibleItems)) {
                $targetLabel = $promotion->target_type === 'product' ? 'produk' : 'kategori produk';
                throw new DomainException("Promo '{$code}' hanya berlaku untuk {$targetLabel} tertentu yang belum ada di keranjang.");
            }

            $eligibleSubtotal = array_reduce($eligibleItems, function ($carry, $item) {
                $qty = (float) ($item['quantity'] ?? 0);
                $price = (float) ($item['unit_price'] ?? 0);
                $itemDiscount = (float) ($item['discount_amount'] ?? 0);

                return $carry + max(0, ($qty * $price) - $itemDiscount);
            }, 0.0);
        }

        $discountAmount = 0;

        switch ($promotion->type) {
            case 'percentage':
                $discountAmount = round($eligibleSubtotal * ((float) $promotion->discount_value / 100), 2);
                if ($promotion->max_discount_amount !== null) {
                    $discountAmount = min($discountAmount, (float) $promotion->max_discount_amount);
                }
                break;

            case 'fixed':
                $discountAmount = min($eligibleSubtotal, (float) $promotion->discount_value);
                break;

            case 'buy_x_get_y':
                $buyQty = $promotion->buy_quantity ?: 1;
                $getQty = $promotion->get_quantity ?: 1;

                foreach ($eligibleItems as $item) {
                    $qty = (float) ($item['quantity'] ?? 0);
                    $unitPrice = (float) ($item['unit_price'] ?? 0);

                    if ($qty >= ($buyQty + $getQty)) {
                        $freeItems = floor($qty / ($buyQty + $getQty)) * $getQty;
                        $discountAmount += round($freeItems * $unitPrice, 2);
                    }
                }

                if ($discountAmount <= 0) {
                    throw new DomainException("Syarat kuantitas beli {$buyQty} gratis {$getQty} belum terpenuhi dalam keranjang.");
                }
                break;

            default:
                $discountAmount = 0;
        }

        return [
            'valid' => true,
            'promotion' => $promotion,
            'discount_amount' => $discountAmount,
            'message' => "Kode promo '{$promotion->name}' berhasil diterapkan.",
        ];
    }

    /**
     * Record usage of promotion upon order completion.
     */
    public function recordUsage(Promotion $promotion, Order $order, float $discountAmount, ?Customer $customer = null): PromotionUsage
    {
        $usage = PromotionUsage::create([
            'tenant_id' => $order->tenant_id,
            'promotion_id' => $promotion->id,
            'order_id' => $order->id,
            'customer_id' => $customer?->id ?? $order->customer_id,
            'discount_amount' => $discountAmount,
        ]);

        $promotion->increment('usage_count');

        return $usage;
    }
}
