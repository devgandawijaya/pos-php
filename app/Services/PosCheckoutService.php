<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\HeldOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PosCheckoutService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected PromotionService $promotionService,
        protected CommissionService $commissionService
    ) {}

    /**
     * Process checkout transaction atomically with row-level locking.
     */
    public function checkout(array $data, ?string $idempotencyKey = null): Order
    {
        $store = Store::findOrFail($data['store_id']);
        $tenantId = $data['tenant_id'] ?? auth()->user()?->tenant_id ?? app(TenantManager::class)->getTenantId() ?? $store->tenant_id;

        if (auth()->check() && auth()->user()->tenant_id && auth()->user()->tenant_id !== $store->tenant_id) {
            throw new DomainException('Akses ke toko tenant lain ditolak.');
        }

        // 1. Idempotency Check: Prevent duplicate payments / charges
        if (! empty($idempotencyKey)) {
            $existingOrder = Order::where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items.product', 'payments', 'customer', 'store', 'cashier'])
                ->first();

            if ($existingOrder) {
                return $existingOrder;
            }
        }

        return DB::transaction(function () use ($data, $idempotencyKey, $tenantId, $store) {
            $prepared = $this->prepareOrderCalculation($store, $tenantId, $data, lockStock: true);
            $warehouse = $prepared['warehouse'];
            $customer = $prepared['customer'];
            $orderLines = $prepared['orderLines'];
            $subtotal = $prepared['subtotal'];
            $appliedPromotion = $prepared['appliedPromotion'];
            $couponCode = $prepared['couponCode'];
            $discountAmount = $prepared['discountAmount'];
            $taxAmount = $prepared['taxAmount'];
            $serviceCharge = $prepared['serviceCharge'];
            $totalAmount = $prepared['totalAmount'];
            $shiftId = $prepared['shiftId'];

            // Payment Calculations (Single or Split Payments)
            $paymentRecords = [];
            $splitPayments = $data['payments'] ?? null;

            if (! empty($splitPayments) && is_array($splitPayments)) {
                $totalPaid = 0;
                $totalAllocated = 0;
                $totalChange = 0;

                foreach ($splitPayments as $p) {
                    $pMethod = $p['payment_method'] ?? 'cash';
                    $pAmount = (float) ($p['amount'] ?? 0);
                    $pPaidAmount = (float) ($p['paid_amount'] ?? $pAmount);

                    if ($pAmount <= 0) {
                        throw new DomainException("Nominal pembayaran untuk metode {$pMethod} harus lebih dari 0.");
                    }

                    if ($pMethod === 'cash' && $pPaidAmount < $pAmount) {
                        throw new DomainException('Uang tunai yang dibayarkan kurang dari nominal split tunai.');
                    }

                    $lineChange = ($pMethod === 'cash') ? max(0, $pPaidAmount - $pAmount) : 0;
                    $totalChange += $lineChange;
                    $totalPaid += $pPaidAmount;
                    $totalAllocated += $pAmount;

                    $paymentRecords[] = [
                        'payment_method' => $pMethod,
                        'amount' => $pAmount,
                        'reference_number' => $p['reference_number'] ?? null,
                        'gateway_transaction_id' => $p['gateway_transaction_id'] ?? null,
                        'payment_channel' => $p['payment_channel'] ?? null,
                        'approval_code' => $p['approval_code'] ?? null,
                        'status' => $p['status'] ?? 'success',
                        'metadata' => $p['metadata'] ?? null,
                    ];
                }

                if ($totalAllocated < $totalAmount) {
                    $shortage = $totalAmount - $totalAllocated;
                    throw new DomainException('Total pembayaran gabungan ('.number_format($totalAllocated, 0, ',', '.').') kurang dari total belanja ('.number_format($totalAmount, 0, ',', '.').'). Kurang: '.number_format($shortage, 0, ',', '.'));
                }

                $paymentMethod = count($splitPayments) > 1 ? 'split' : ($splitPayments[0]['payment_method'] ?? 'cash');
                $paidAmount = $totalPaid;
                $changeAmount = $totalChange;
            } else {
                $paymentMethod = $data['payment_method'] ?? 'cash';
                $paidAmount = (float) ($data['paid_amount'] ?? $totalAmount);

                if ($paymentMethod === 'cash' && $paidAmount < $totalAmount) {
                    throw new DomainException(
                        'Jumlah uang tunai yang dibayarkan ('.number_format($paidAmount, 0, ',', '.').') kurang dari total belanja ('.number_format($totalAmount, 0, ',', '.').').'
                    );
                }

                $changeAmount = max(0, $paidAmount - $totalAmount);

                $paymentRecords[] = [
                    'payment_method' => $paymentMethod,
                    'amount' => $totalAmount,
                    'reference_number' => $data['payment_reference'] ?? $data['reference_number'] ?? null,
                    'gateway_transaction_id' => $data['gateway_transaction_id'] ?? null,
                    'payment_channel' => $data['payment_channel'] ?? null,
                    'approval_code' => $data['approval_code'] ?? null,
                    'status' => 'success',
                    'metadata' => null,
                ];
            }

            $orderNumber = $this->generateNextOrderNumberLocked($store, $tenantId);

            // Create Order Record
            $order = Order::create([
                'tenant_id' => $tenantId,
                'store_id' => $store->id,
                'register_id' => $data['register_id'] ?? null,
                'shift_id' => $shiftId,
                'user_id' => auth()->id() ?? $data['user_id'] ?? null,
                'customer_id' => $customer?->id,
                'promotion_id' => $appliedPromotion?->id,
                'coupon_code' => $appliedPromotion?->code ?? $couponCode,
                'order_number' => $orderNumber,
                'idempotency_key' => $idempotencyKey,
                'status' => 'completed',
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'service_charge' => $serviceCharge,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'change_amount' => $changeAmount,
                'payment_method' => $paymentMethod,
                'notes' => $data['notes'] ?? null,
                'completed_at' => now(),
            ]);

            $this->createOrderItems($order, $orderLines, $tenantId, $warehouse, deductStock: true, userId: $data['user_id'] ?? null);

            // Record Payments (single or multi-split)
            foreach ($paymentRecords as $pRec) {
                OrderPayment::create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'shift_id' => $shiftId,
                    'payment_method' => $pRec['payment_method'],
                    'amount' => $pRec['amount'],
                    'reference_number' => $pRec['reference_number'],
                    'gateway_transaction_id' => $pRec['gateway_transaction_id'],
                    'payment_channel' => $pRec['payment_channel'],
                    'approval_code' => $pRec['approval_code'],
                    'status' => $pRec['status'] ?? 'success',
                    'metadata' => $pRec['metadata'],
                ]);
            }

            $this->applyPostPaymentEffects($order, $appliedPromotion, $discountAmount, $customer, (float) ($data['commission_rate'] ?? 2.00));

            return $order->load(['items.product', 'payments', 'customer', 'store', 'cashier', 'promotion']);
        });
    }

    /**
     * Create a pending POS Order awaiting Dynamic QRIS webhook settlement.
     */
    public function createPendingQrisOrder(array $data, ?string $idempotencyKey = null): Order
    {
        $store = Store::findOrFail($data['store_id']);
        $tenantId = $data['tenant_id'] ?? auth()->user()?->tenant_id ?? app(TenantManager::class)->getTenantId() ?? $store->tenant_id;

        if (auth()->check() && auth()->user()->tenant_id && auth()->user()->tenant_id !== $store->tenant_id) {
            throw new DomainException('Akses ke toko tenant lain ditolak.');
        }

        if (! empty($idempotencyKey)) {
            $existingOrder = Order::where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items.product', 'payments', 'customer', 'store', 'cashier', 'qrisTransaction'])
                ->first();

            if ($existingOrder) {
                return $existingOrder;
            }
        }

        return DB::transaction(function () use ($data, $idempotencyKey, $tenantId, $store) {
            $prepared = $this->prepareOrderCalculation($store, $tenantId, $data, lockStock: false);
            $orderNumber = $this->generateNextOrderNumberLocked($store, $tenantId);

            $order = Order::create([
                'tenant_id' => $tenantId,
                'store_id' => $store->id,
                'register_id' => $data['register_id'] ?? null,
                'shift_id' => $prepared['shiftId'],
                'user_id' => auth()->id() ?? $data['user_id'] ?? null,
                'customer_id' => $prepared['customer']?->id,
                'promotion_id' => $prepared['appliedPromotion']?->id,
                'coupon_code' => $prepared['appliedPromotion']?->code ?? $prepared['couponCode'],
                'order_number' => $orderNumber,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending_payment',
                'subtotal' => $prepared['subtotal'],
                'discount_amount' => $prepared['discountAmount'],
                'tax_amount' => $prepared['taxAmount'],
                'service_charge' => $prepared['serviceCharge'],
                'total_amount' => $prepared['totalAmount'],
                'paid_amount' => 0,
                'change_amount' => 0,
                'payment_method' => 'qris',
                'notes' => $data['notes'] ?? null,
                'completed_at' => null,
            ]);

            $this->createOrderItems($order, $prepared['orderLines'], $tenantId, $prepared['warehouse'], deductStock: false, userId: $data['user_id'] ?? null);

            OrderPayment::create([
                'tenant_id' => $tenantId,
                'order_id' => $order->id,
                'shift_id' => $prepared['shiftId'],
                'payment_method' => 'qris',
                'amount' => $prepared['totalAmount'],
                'payment_channel' => 'QRIS',
                'status' => 'pending',
            ]);

            return $order->load(['items.product', 'payments', 'customer', 'store', 'cashier']);
        });
    }

    /**
     * Finalize a pending QRIS POS Order cleanly when webhook settles payment.
     */
    public function finalizePendingQrisOrder(Order $order, ?string $referenceNumber = null, ?string $approvalCode = null): Order
    {
        if (in_array($order->status, ['paid', 'completed'], true)) {
            return $order;
        }

        $tenantId = $order->tenant_id;
        $warehouse = Warehouse::where('tenant_id', $tenantId)
            ->where('store_id', $order->store_id)
            ->where('is_active', true)
            ->first()
            ?: Warehouse::where('tenant_id', $tenantId)->where('is_active', true)->first();

        $order->loadMissing(['items.product', 'customer', 'promotion', 'cashier']);

        if ($warehouse) {
            foreach ($order->items as $item) {
                $product = $item->product;
                if ($product && $product->track_inventory) {
                    $movement = $this->inventoryService->recordMovement(
                        warehouseId: $warehouse->id,
                        productId: $product->id,
                        movementType: 'SALE',
                        quantityChange: -(float) $item->quantity,
                        unitCost: (float) $item->unit_cost,
                        referenceType: Order::class,
                        referenceId: $order->id,
                        notes: "Penjualan QRIS POS Faktur #{$order->order_number}",
                        userId: $order->user_id,
                        allowNegative: true
                    );

                    if ((float) $movement->balance_after < 0) {
                        \Illuminate\Support\Facades\Log::warning('QRIS Webhook settlement caused negative stock discrepancy.', [
                            'order_id' => $order->id,
                            'product_id' => $product->id,
                            'balance_after' => $movement->balance_after,
                        ]);
                    }
                }
            }
        }

        $order->update([
            'status' => 'paid',
            'paid_amount' => $order->total_amount,
            'change_amount' => 0,
            'completed_at' => now(),
        ]);

        $this->applyPostPaymentEffects(
            $order,
            $order->promotion,
            (float) $order->discount_amount,
            $order->customer,
            2.00
        );

        return $order->fresh(['items.product', 'payments', 'customer', 'store', 'cashier', 'promotion', 'qrisTransaction']);
    }

    /**
     * Cancel an unpaid pending QRIS POS Order cleanly (without touching stock).
     */
    public function cancelPendingQrisOrder(Order $order): void
    {
        if ($order->status !== 'pending_payment') {
            return;
        }

        OrderPayment::where('order_id', $order->id)
            ->where('status', 'pending')
            ->update(['status' => 'failed']);

        $order->update(['status' => 'cancelled']);
    }

    private function prepareOrderCalculation(Store $store, string $tenantId, array $data, bool $lockStock): array
    {
        $warehouse = Warehouse::where('tenant_id', $tenantId)
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->first()
            ?: Warehouse::where('tenant_id', $tenantId)->where('is_active', true)->first();

        $itemsData = $data['items'] ?? [];
        if (empty($itemsData)) {
            throw new DomainException('Keranjang belanja kasir masih kosong.');
        }

        $customer = ! empty($data['customer_id'])
            ? Customer::where('tenant_id', $tenantId)->find($data['customer_id'])
            : null;

        $orderLines = [];
        $subtotal = 0;

        foreach ($itemsData as $item) {
            $product = Product::where('tenant_id', $tenantId)->findOrFail($item['product_id']);
            $qty = (float) ($item['quantity'] ?? 1);

            if ($qty <= 0) {
                throw new DomainException("Kuantitas produk {$product->name} harus lebih dari 0.");
            }

            if ($warehouse && $product->track_inventory) {
                $balanceQuery = StockBalance::where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id);

                $stockBalance = $lockStock
                    ? $balanceQuery->lockForUpdate()->first()
                    : $balanceQuery->first();

                $availableStock = $stockBalance ? (float) $stockBalance->quantity : 0;

                if ($availableStock < $qty && ! ($store->allow_negative_stock ?? false)) {
                    throw new DomainException(
                        "Stok tidak mencukupi untuk {$product->name} (SKU: {$product->sku}). Stok tersedia: {$availableStock}, diminta: {$qty}."
                    );
                }
            }

            $unitPrice = (float) $product->selling_price;
            $unitCost = (float) $product->purchase_cost;
            $itemDiscount = (float) ($item['discount_amount'] ?? 0);
            $lineSubtotal = max(0, ($unitPrice * $qty) - $itemDiscount);

            $subtotal += $lineSubtotal;

            $orderLines[] = [
                'product' => $product,
                'product_id' => $product->id,
                'category_id' => $product->category_id,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'unit_cost' => $unitCost,
                'discount_amount' => $itemDiscount,
                'subtotal' => $lineSubtotal,
                'notes' => $item['notes'] ?? null,
            ];
        }

        $appliedPromotion = null;
        $couponCode = $data['coupon_code'] ?? null;
        $discountAmount = (float) ($data['discount_amount'] ?? 0);

        if (! empty($couponCode)) {
            $promoValidation = $this->promotionService->validateCoupon(
                code: $couponCode,
                subtotal: $subtotal,
                cartItems: $orderLines,
                customer: $customer,
                tenantId: $tenantId
            );
            $appliedPromotion = $promoValidation['promotion'];
            $discountAmount = max($discountAmount, (float) $promoValidation['discount_amount']);
        }

        $discountAmount = min($discountAmount, $subtotal);
        $taxPercentage = (float) ($store->tax_percentage ?? 11.00);
        $taxAmount = round(max(0, $subtotal - $discountAmount) * ($taxPercentage / 100), 2);
        $serviceCharge = (float) ($data['service_charge'] ?? 0);
        $totalAmount = max(0, $subtotal - $discountAmount + $taxAmount + $serviceCharge);

        $shiftId = $data['shift_id'] ?? null;
        if (! $shiftId && ! empty($data['register_id'])) {
            $activeShift = Shift::where('tenant_id', $tenantId)
                ->where('register_id', $data['register_id'])
                ->where('status', 'open')
                ->first();
            $shiftId = $activeShift?->id;
        }

        return [
            'warehouse' => $warehouse,
            'customer' => $customer,
            'orderLines' => $orderLines,
            'subtotal' => $subtotal,
            'appliedPromotion' => $appliedPromotion,
            'couponCode' => $couponCode,
            'discountAmount' => $discountAmount,
            'taxAmount' => $taxAmount,
            'serviceCharge' => $serviceCharge,
            'totalAmount' => $totalAmount,
            'shiftId' => $shiftId,
        ];
    }

    private function generateNextOrderNumberLocked(Store $store, string $tenantId): string
    {
        $datePrefix = date('Ymd');
        $storeCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $store->code ?? 'STORE'));
        $orderPrefix = "INV/{$storeCode}/{$datePrefix}/";
        $latestOrderNumber = Order::where('tenant_id', $tenantId)
            ->where('store_id', $store->id)
            ->where('order_number', 'like', $orderPrefix.'%')
            ->lockForUpdate()
            ->orderByDesc('order_number')
            ->value('order_number');
        $nextSeq = $latestOrderNumber
            ? ((int) substr($latestOrderNumber, strlen($orderPrefix))) + 1
            : 1;

        return $orderPrefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    private function createOrderItems(
        Order $order,
        array $orderLines,
        string $tenantId,
        ?Warehouse $warehouse,
        bool $deductStock,
        ?string $userId = null
    ): void {
        foreach ($orderLines as $line) {
            $prod = $line['product'];

            OrderItem::create([
                'tenant_id' => $tenantId,
                'order_id' => $order->id,
                'product_id' => $prod->id,
                'product_variant_id' => null,
                'product_name' => $prod->name,
                'product_sku' => $prod->sku,
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'unit_price' => $line['unit_price'],
                'discount_amount' => $line['discount_amount'],
                'tax_amount' => 0,
                'subtotal' => $line['subtotal'],
                'notes' => $line['notes'],
            ]);

            if ($deductStock && $warehouse && $prod->track_inventory) {
                $this->inventoryService->recordMovement(
                    warehouseId: $warehouse->id,
                    productId: $prod->id,
                    movementType: 'SALE',
                    quantityChange: -$line['quantity'],
                    unitCost: $line['unit_cost'],
                    referenceType: Order::class,
                    referenceId: $order->id,
                    notes: "Penjualan POS Faktur #{$order->order_number}",
                    userId: auth()->id() ?? $userId
                );
            }
        }
    }

    private function applyPostPaymentEffects(
        Order $order,
        mixed $appliedPromotion,
        float $discountAmount,
        ?Customer $customer,
        float $commissionRate = 2.00
    ): void {
        if ($appliedPromotion) {
            $this->promotionService->recordUsage($appliedPromotion, $order, $discountAmount, $customer);
        }

        if ($customer && (float) $order->total_amount >= 10000) {
            $pointsEarned = (int) floor((float) $order->total_amount / 10000);
            $customer->increment('loyalty_points', $pointsEarned);
        }

        $this->commissionService->calculateAndRecordCommission(
            order: $order,
            salesRep: auth()->user() ?? $order->cashier,
            ratePercentage: $commissionRate
        );
    }

    /**
     * Hold a cart for later resumption.
     */
    public function holdCart(array $data): HeldOrder
    {
        $store = Store::findOrFail($data['store_id']);
        $tenantId = $data['tenant_id'] ?? auth()->user()?->tenant_id ?? app(TenantManager::class)->getTenantId() ?? $store->tenant_id;

        return HeldOrder::create([
            'tenant_id' => $tenantId,
            'store_id' => $store->id,
            'register_id' => $data['register_id'] ?? null,
            'user_id' => auth()->id() ?? $data['user_id'] ?? null,
            'customer_id' => $data['customer_id'] ?? null,
            'reference_note' => $data['reference_note'] ?? 'Antrean '.date('H:i'),
            'cart_payload' => $data['cart_payload'],
            'expires_at' => now()->addHours(12),
        ]);
    }

    /**
     * Retrieve and delete held order for resumption.
     */
    public function resumeCart(string $heldOrderId): array
    {
        $query = HeldOrder::query();
        if (auth()->check() && auth()->user()->tenant_id) {
            $query->where('tenant_id', auth()->user()->tenant_id);
        }

        $held = $query->findOrFail($heldOrderId);

        $payload = $held->cart_payload;
        $held->delete();

        return $payload;
    }

    /**
     * List held orders for a given store.
     */
    public function getHeldOrders(string $storeId): Collection
    {
        $store = Store::findOrFail($storeId);
        $tenantId = auth()->user()?->tenant_id ?? app(TenantManager::class)->getTenantId() ?? $store->tenant_id;

        return HeldOrder::where('tenant_id', $tenantId)
            ->where('store_id', $store->id)
            ->with('customer:id,name,phone')
            ->orderByDesc('created_at')
            ->get();
    }
}
