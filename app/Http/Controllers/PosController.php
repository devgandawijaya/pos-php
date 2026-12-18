<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\HeldOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\QrisTransaction;
use App\Models\Register;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\Warehouse;
use App\Services\PosCheckoutService;
use App\Services\Qris\QrisPaymentService;
use App\Services\Qris\QrisWebhookService;
use App\Services\ShiftService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    /**
     * Render the fixed-viewport POS Terminal screen.
     */
    public function terminal(Request $request, ShiftService $shiftService): Response
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        // Resolve active store
        $storeId = $request->session()->get('active_store_id');
        $store = null;
        if ($storeId) {
            $store = $user->stores()->where('stores.id', $storeId)->first();
        }
        if (! $store) {
            $store = $user->defaultStore() ?? $user->stores()->first() ?? Store::where('tenant_id', $tenantId)->first();
            if ($store) {
                $request->session()->put('active_store_id', $store->id);
            }
        }

        // Resolve register
        $register = Register::where('store_id', $store?->id)->where('is_active', true)->first();
        if (! $register && $store) {
            $register = Register::firstOrCreate(
                ['store_id' => $store->id, 'code' => 'POS-01'],
                [
                    'tenant_id' => $tenantId,
                    'name' => 'Register Kasir 01',
                    'printer_type' => 'thermal_80mm',
                    'is_active' => true,
                ]
            );
        }

        // Resolve warehouse for stock lookup
        $warehouse = Warehouse::where('store_id', $store?->id)->where('is_active', true)->first()
            ?: Warehouse::where('tenant_id', $tenantId)->where('is_active', true)->first();

        // Product Catalog with current warehouse stock
        $products = Product::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->with(['category:id,name', 'unit:id,code'])
            ->select('id', 'name', 'sku', 'barcode', 'category_id', 'unit_id', 'image_url', 'selling_price', 'purchase_cost', 'track_inventory')
            ->orderBy('name')
            ->get();

        // Map stock balance per product
        $stockMap = [];
        if ($warehouse) {
            $balances = StockBalance::where('warehouse_id', $warehouse->id)
                ->whereIn('product_id', $products->pluck('id'))
                ->selectRaw('product_id, quantity - reserved_quantity as quantity')
                ->pluck('quantity', 'product_id');
            $stockMap = $balances->toArray();
        }

        $catalog = $products->map(function ($p) use ($stockMap) {
            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'category_id' => $p->category_id,
                'category_name' => $p->category?->name ?? 'Umum',
                'unit_code' => $p->unit?->code ?? 'PCS',
                'image_url' => $p->image_url,
                'selling_price' => (float) $p->selling_price,
                'stock' => (float) ($stockMap[$p->id] ?? 0),
                'track_inventory' => (bool) $p->track_inventory,
            ];
        });

        // Categories for filter chips
        $categories = ProductCategory::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        // Customers list
        $customers = Customer::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->select('id', 'code', 'name', 'phone', 'loyalty_points')
            ->orderBy('name')
            ->get();

        // Held orders for this store
        $heldOrders = HeldOrder::where('tenant_id', $tenantId)
            ->where('store_id', $store?->id)
            ->with('customer:id,name')
            ->orderByDesc('created_at')
            ->get();

        // Active shift and summary for register
        $activeShift = null;
        $shiftSummary = null;
        if ($store) {
            $activeShift = $shiftService->getActiveShift($store->id, $register?->id);
            if ($activeShift) {
                $shiftSummary = $shiftService->calculateExpectedCash($activeShift);
            }
        }

        $qrisMerchant = $store
            ? StoreQrisMerchant::where('store_id', $store->id)
                ->select('id', 'store_id', 'merchant_name', 'merchant_city', 'nmid', 'status', 'mdr_rate')
                ->first()
            : null;

        return Inertia::render('Pos/Terminal', [
            'store' => $store,
            'register' => $register,
            'warehouse' => $warehouse,
            'activeShift' => $activeShift,
            'shiftSummary' => $shiftSummary,
            'catalog' => $catalog,
            'categories' => $categories,
            'customers' => $customers,
            'heldOrders' => $heldOrders,
            'qrisMerchant' => $qrisMerchant,
            'isMockQris' => config('services.qris.driver', 'mock') === 'mock',
        ]);
    }

    /**
     * Process checkout transaction.
     */
    public function checkout(Request $request, PosCheckoutService $checkoutService): JsonResponse
    {
        $user = $request->user();
        $validated = $this->validateCheckoutPayload($request);

        if (! $user->canAccessStore($validated['store_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses ke toko ini.',
            ], 403);
        }

        if (empty($validated['payments']) && empty($validated['payment_method'])) {
            $validated['payment_method'] = 'cash';
        }

        try {
            $order = $checkoutService->checkout(
                data: $validated,
                idempotencyKey: $validated['idempotency_key'] ?? null
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Transaksi checkout berhasil diselesaikan.',
                'order' => $order,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create a pending POS order + Dynamic QRIS payload for cashier QR display.
     */
    public function createQrisCharge(
        Request $request,
        PosCheckoutService $checkoutService,
        QrisPaymentService $qrisService
    ): JsonResponse {
        $user = $request->user();
        $validated = $this->validateCheckoutPayload($request, qrisCharge: true);

        if (! $user->canAccessStore($validated['store_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses ke toko ini.',
            ], 403);
        }

        try {
            $merchant = StoreQrisMerchant::where('store_id', $validated['store_id'])->first();
            if (! $merchant || $merchant->status !== 'active') {
                throw new DomainException('Toko ini belum memiliki QRIS Merchant aktif. Aktifkan terlebih dahulu di menu Manajemen QRIS.');
            }

            $order = $checkoutService->createPendingQrisOrder(
                data: $validated,
                idempotencyKey: $validated['idempotency_key'] ?? null
            );

            if ($order->status !== 'pending_payment' || $order->payment_method !== 'qris') {
                throw new DomainException('Idempotency key sudah digunakan untuk transaksi lain.');
            }

            try {
                $qrisTx = $order->qrisTransaction ?: $qrisService->createDynamicQrisForOrder($order, $merchant);
            } catch (DomainException $e) {
                $checkoutService->cancelPendingQrisOrder($order);

                throw $e;
            }
            $qrSvgDataUri = $qrisService->renderQrSvgDataUri($qrisTx->qr_payload);

            return response()->json([
                'status' => 'success',
                'order' => $order,
                'qris_transaction' => $qrisTx,
                'qr_svg_data_uri' => $qrSvgDataUri,
                'merchant' => [
                    'merchant_name' => $merchant->merchant_name,
                    'nmid' => $merchant->nmid,
                ],
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Poll real-time Dynamic QRIS payment status from POS Terminal.
     */
    public function qrisStatus(Request $request, string $referenceId, QrisPaymentService $qrisService): JsonResponse
    {
        $user = $request->user();
        $tx = QrisTransaction::where('tenant_id', $user->tenant_id)
            ->where('reference_id', $referenceId)
            ->firstOrFail();

        if (! $user->canAccessStore($tx->store_id)) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }

        $updated = $qrisService->inquireTransaction($tx);
        $order = $updated->order?->load(['items.product', 'payments', 'customer', 'store', 'cashier', 'qrisTransaction']);

        return response()->json([
            'status' => 'success',
            'qris_status' => $updated->status,
            'qris_transaction' => $updated,
            'order' => $order,
        ]);
    }

    /**
     * Cancel an unpaid pending Dynamic QRIS transaction from POS Terminal.
     */
    public function cancelQrisCharge(Request $request, string $referenceId, QrisPaymentService $qrisService): JsonResponse
    {
        $user = $request->user();
        $tx = QrisTransaction::where('tenant_id', $user->tenant_id)
            ->where('reference_id', $referenceId)
            ->firstOrFail();

        if (! $user->canAccessStore($tx->store_id)) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }

        $updated = $qrisService->cancelOrExpireTransaction($tx, 'cancelled');

        return response()->json([
            'status' => 'success',
            'message' => 'Transaksi QRIS dinamis dibatalkan.',
            'qris_status' => $updated->status,
        ]);
    }

    /**
     * Sandbox helper for cashier screen: trigger mock webhook settlement on a pending Dynamic QRIS.
     */
    public function simulateDynamicQrisPay(
        Request $request,
        string $referenceId,
        QrisWebhookService $webhookService
    ): JsonResponse {
        if (config('services.qris.driver', 'mock') !== 'mock') {
            abort(403, 'Simulasi pembayaran QRIS hanya tersedia pada mode sandbox.');
        }

        $user = $request->user();
        $tx = QrisTransaction::where('tenant_id', $user->tenant_id)
            ->where('reference_id', $referenceId)
            ->firstOrFail();

        if (! $user->canAccessStore($tx->store_id)) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }

        $issuer = (string) ($request->input('issuer_name') ?: 'GoPay');

        $result = $webhookService->processWebhookPayload([
            'provider' => 'mock',
            'event_id' => 'SIM-DYN-'.Str::uuid(),
            'event_type' => 'qris.dynamic.payment',
            'reference_id' => $tx->reference_id,
            'amount' => (float) $tx->gross_amount,
            'status' => 'paid',
            'issuer_name' => $issuer,
        ]);

        return response()->json([
            'status' => 'success',
            'result' => $result,
        ]);
    }

    private function validateCheckoutPayload(Request $request, bool $qrisCharge = false): array
    {
        $tenantId = $request->user()->tenant_id;
        $storeId = $request->input('store_id');
        $registerId = $request->input('register_id');

        $registerRule = Rule::exists('registers', 'id')
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId);
        $shiftRule = Rule::exists('shifts', 'id')
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->where('status', 'open');

        if ($registerId) {
            $shiftRule->where('register_id', $registerId);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenantId)],
            'register_id' => ['nullable', 'uuid', $registerRule],
            'shift_id' => ['nullable', 'uuid', $shiftRule],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'payment_method' => ['nullable', 'string', 'in:cash,qris,debit,credit,transfer,split'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'gateway_transaction_id' => ['nullable', 'string', 'max:100'],
            'approval_code' => ['nullable', 'string', 'max:50'],
            'payments' => ['nullable', 'array'],
            'payments.*.payment_method' => ['required_with:payments', 'string', 'in:cash,qris,debit,credit,transfer'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0.01'],
            'payments.*.paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:100'],
            'payments.*.gateway_transaction_id' => ['nullable', 'string', 'max:100'],
            'payments.*.approval_code' => ['nullable', 'string', 'max:50'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'service_charge' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        if ($qrisCharge && ($validated['payment_method'] ?? null) !== 'qris') {
            throw ValidationException::withMessages([
                'payment_method' => ['Endpoint ini hanya digunakan untuk membuat pembayaran QRIS dinamis.'],
            ]);
        }

        if (! $qrisCharge) {
            $hasSplitPayments = ! empty($validated['payments']);
            if (($validated['payment_method'] ?? null) === 'split' && ! $hasSplitPayments) {
                throw ValidationException::withMessages([
                    'payments' => ['Rincian pembayaran wajib diisi untuk transaksi split.'],
                ]);
            }

            if ($hasSplitPayments && ($validated['payment_method'] ?? null) !== 'split') {
                throw ValidationException::withMessages([
                    'payment_method' => ['Pilih metode split untuk mengirim beberapa pembayaran.'],
                ]);
            }

            if (($validated['payment_method'] ?? null) === 'qris' && blank($validated['payment_reference'] ?? null)) {
                throw ValidationException::withMessages([
                    'payment_reference' => ['Nomor referensi wajib diisi untuk konfirmasi QRIS manual.'],
                ]);
            }

            foreach ($validated['payments'] ?? [] as $index => $payment) {
                if ($payment['payment_method'] === 'qris' && blank($payment['reference_number'] ?? null)) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.reference_number" => ['Nomor referensi wajib diisi untuk pembayaran QRIS manual.'],
                    ]);
                }
            }
        }

        $hasManualDiscount = (float) ($validated['discount_amount'] ?? 0) > 0;
        foreach ($validated['items'] as $item) {
            $hasManualDiscount = $hasManualDiscount || (float) ($item['discount_amount'] ?? 0) > 0;
        }

        if ($hasManualDiscount && ! $request->user()->hasPermissionTo('pos.discount.override')) {
            abort(403, 'Anda tidak memiliki izin untuk memberikan diskon manual.');
        }

        return $validated;
    }

    /**
     * Hold the current cart.
     */
    public function hold(Request $request, PosCheckoutService $checkoutService): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenantId)],
            'register_id' => ['nullable', 'uuid', Rule::exists('registers', 'id')->where('tenant_id', $tenantId)],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'reference_note' => ['nullable', 'string', 'max:100'],
            'cart_payload' => ['required', 'array'],
        ]);

        if (! $request->user()->canAccessStore($validated['store_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Anda tidak memiliki akses ke toko ini.',
            ], 403);
        }

        $held = $checkoutService->holdCart($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Keranjang berhasil ditangguhkan (Hold).',
            'held_order' => $held,
        ]);
    }

    /**
     * Resume a held cart.
     */
    public function resume(string $id, PosCheckoutService $checkoutService): JsonResponse
    {
        $payload = $checkoutService->resumeCart($id);

        return response()->json([
            'status' => 'success',
            'cart_payload' => $payload,
        ]);
    }

    /**
     * Delete a held cart without resuming.
     */
    public function destroyHeld(string $id): JsonResponse
    {
        $tenantId = auth()->user()->tenant_id;
        HeldOrder::where('tenant_id', $tenantId)->where('id', $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Keranjang hold berhasil dihapus.',
        ]);
    }

    /**
     * Get order details for thermal receipt printing.
     */
    public function receipt(Order $order): JsonResponse
    {
        $tenantId = auth()->user()->tenant_id;
        if ($order->tenant_id !== $tenantId) {
            abort(403);
        }

        $order->load(['items.product', 'payments', 'customer', 'store', 'cashier', 'qrisTransaction']);

        $register = Register::where('store_id', $order->store_id)
            ->where('tenant_id', $tenantId)
            ->first();

        return response()->json([
            'status' => 'success',
            'order' => $order,
            'register' => $register,
        ]);
    }
}
