<?php

namespace App\Http\Controllers;

use App\Models\QrisTransaction;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\StoreSettlement;
use App\Services\Qris\QrisOnboardingService;
use App\Services\Qris\QrisPaymentService;
use App\Services\Qris\QrisSettlementService;
use App\Services\Qris\QrisWebhookService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QrisManagementController extends Controller
{
    /**
     * Render Manajemen QRIS page (4 tabs: Dashboard, Profil & Cetak, Riwayat, Settlement).
     */
    public function index(Request $request, QrisPaymentService $paymentService): Response
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $stores = $user->isSuperAdmin()
            ? Store::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'address', 'phone'])
            : $user->stores()->where('stores.tenant_id', $tenantId)->where('stores.is_active', true)->orderBy('stores.name')->get(['stores.id', 'stores.name', 'stores.code', 'stores.address', 'stores.phone']);

        if ($stores->isEmpty() && $tenantId) {
            $stores = Store::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'address', 'phone']);
        }

        $requestedStoreId = $request->query('store_id') ?: $request->session()->get('active_store_id');
        $selectedStore = $stores->firstWhere('id', $requestedStoreId) ?: $stores->first();

        $merchant = $selectedStore
            ? StoreQrisMerchant::where('store_id', $selectedStore->id)->first()
            : null;

        $staticQrSvg = ($merchant && $merchant->static_qris_payload)
            ? $paymentService->renderQrSvg($merchant->static_qris_payload, 8)
            : null;

        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $statusFilter = $request->query('status');
        $typeFilter = $request->query('qris_type');
        $search = $request->query('search');

        $kpis = [
            'today_omzet' => 0.0,
            'today_count' => 0,
            'available_balance' => (float) ($merchant?->available_balance ?? 0),
            'pending_balance' => (float) ($merchant?->pending_balance ?? 0),
            'total_settled' => (float) ($merchant?->total_settled ?? 0),
            'total_transactions' => 0,
            'total_mdr_fee' => 0.0,
        ];

        $trend7Days = [];
        $issuerBreakdown = [];
        $transactions = new LengthAwarePaginator([], 0, 15);
        $settlements = collect();

        if ($selectedStore && $merchant) {
            $todayStart = now()->startOfDay();
            $todayEnd = now()->endOfDay();

            $todayStats = DB::table('qris_transactions')
                ->where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->where('status', 'paid')
                ->whereBetween('paid_at', [$todayStart, $todayEnd])
                ->selectRaw('COALESCE(SUM(gross_amount), 0) as omzet, COUNT(*) as tx_count')
                ->first();

            $overallStats = DB::table('qris_transactions')
                ->where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->where('status', 'paid')
                ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(mdr_fee), 0) as total_mdr')
                ->first();

            $kpis['today_omzet'] = (float) ($todayStats->omzet ?? 0);
            $kpis['today_count'] = (int) ($todayStats->tx_count ?? 0);
            $kpis['total_transactions'] = (int) ($overallStats->total_count ?? 0);
            $kpis['total_mdr_fee'] = (float) ($overallStats->total_mdr ?? 0);

            // 7-day trend
            $sevenDaysStart = now()->subDays(6)->startOfDay();
            $dailyRows = DB::table('qris_transactions')
                ->where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->where('status', 'paid')
                ->where('paid_at', '>=', $sevenDaysStart)
                ->selectRaw('DATE(paid_at) as tx_date, COALESCE(SUM(gross_amount), 0) as gross_total, COALESCE(SUM(net_amount), 0) as net_total, COUNT(*) as tx_count')
                ->groupBy('tx_date')
                ->orderBy('tx_date')
                ->get()
                ->keyBy('tx_date');

            for ($i = 6; $i >= 0; $i--) {
                $dateObj = now()->subDays($i);
                $key = $dateObj->format('Y-m-d');
                $row = $dailyRows->get($key);
                $trend7Days[] = [
                    'date' => $dateObj->format('d M'),
                    'gross_amount' => (float) ($row->gross_total ?? 0),
                    'net_amount' => (float) ($row->net_total ?? 0),
                    'count' => (int) ($row->tx_count ?? 0),
                ];
            }

            // Payment issuer breakdown (GoPay, DANA, OVO, ShopeePay, Mobile Banking, etc.)
            $issuerRows = DB::table('qris_transactions')
                ->where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->where('status', 'paid')
                ->selectRaw("COALESCE(NULLIF(issuer_name, ''), 'Lainnya / Mobile Banking') as issuer, COALESCE(SUM(gross_amount), 0) as total_amount, COUNT(*) as tx_count")
                ->groupBy('issuer')
                ->orderByDesc('total_amount')
                ->get();

            $issuerGrandTotal = (float) $issuerRows->sum('total_amount');
            $issuerBreakdown = $issuerRows->map(function ($row) use ($issuerGrandTotal) {
                $amount = (float) $row->total_amount;

                return [
                    'issuer' => $row->issuer,
                    'total_amount' => $amount,
                    'count' => (int) $row->tx_count,
                    'percentage' => $issuerGrandTotal > 0 ? round(($amount / $issuerGrandTotal) * 100, 1) : 0,
                ];
            })->values()->all();

            // Filtered transaction history
            $txQuery = QrisTransaction::where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->with('order:id,order_number');

            if ($dateFrom) {
                $txQuery->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
            }
            if ($dateTo) {
                $txQuery->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
            }
            if ($statusFilter && $statusFilter !== 'all') {
                $txQuery->where('status', $statusFilter);
            }
            if ($typeFilter && $typeFilter !== 'all') {
                $txQuery->where('qris_type', $typeFilter);
            }
            if ($search) {
                $txQuery->where(function ($q) use ($search) {
                    $q->where('reference_id', 'ilike', "%{$search}%")
                        ->orWhere('issuer_name', 'ilike', "%{$search}%")
                        ->orWhere('rrn', 'ilike', "%{$search}%");
                });
            }

            $transactions = $txQuery->orderByDesc('created_at')->paginate(15)->withQueryString();

            $settlements = StoreSettlement::where('tenant_id', $tenantId)
                ->where('store_id', $selectedStore->id)
                ->with('requester:id,name')
                ->orderByDesc('created_at')
                ->limit(25)
                ->get();
        }

        $payload = [
            'stores' => $stores,
            'selectedStore' => $selectedStore,
            'merchant' => $merchant,
            'staticQrSvg' => $staticQrSvg,
            'kpis' => $kpis,
            'trend7Days' => $trend7Days,
            'issuerBreakdown' => $issuerBreakdown,
            'transactions' => $transactions,
            'settlements' => $settlements,
            'transferFee' => (float) config('services.qris.transfer_fee', 2500),
            'filters' => [
                'store_id' => $selectedStore?->id,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'status' => $statusFilter ?: 'all',
                'qris_type' => $typeFilter ?: 'all',
                'search' => $search ?: '',
            ],
            'isMockDriver' => config('services.qris.driver', 'mock') === 'mock',
        ];

        return Inertia::render('Qris/Index', $payload);
    }

    /**
     * JSON summary endpoint for REST API clients.
     */
    public function apiSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $storeId = $request->query('store_id') ?: $user->defaultStore()?->id;

        $merchant = $storeId
            ? StoreQrisMerchant::where('tenant_id', $tenantId)->where('store_id', $storeId)->first()
            : StoreQrisMerchant::where('tenant_id', $tenantId)->first();

        $transactions = $merchant
            ? QrisTransaction::where('tenant_id', $tenantId)->where('store_qris_merchant_id', $merchant->id)->orderByDesc('created_at')->paginate(15)
            : new LengthAwarePaginator([], 0, 15);

        $settlements = $merchant
            ? StoreSettlement::where('tenant_id', $tenantId)->where('store_qris_merchant_id', $merchant->id)->orderByDesc('created_at')->limit(25)->get()
            : collect();

        return response()->json([
            'status' => 'success',
            'merchant' => $merchant,
            'transfer_fee' => (float) config('services.qris.transfer_fee', 2500),
            'transactions' => $transactions,
            'settlements' => $settlements,
        ]);
    }

    /**
     * Submit 1x QRIS Merchant onboarding application (locked read-only after creation).
     */
    public function submitOnboarding(Request $request, QrisOnboardingService $onboardingService): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenantId)],
            'merchant_name' => ['required', 'string', 'max:25'],
            'merchant_city' => ['required', 'string', 'max:15'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'owner_name' => ['required', 'string', 'max:150'],
            'owner_nik' => ['required', 'string', 'min:8', 'max:20'],
            'business_type' => ['required', 'in:usaha_mikro,usaha_kecil,usaha_menengah,usaha_besar'],
            'ktp_image' => ['nullable', 'image', 'max:2048'],
            'store_photo' => ['nullable', 'image', 'max:2048'],
            'bank_code' => ['nullable', 'string', 'max:30'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'max:50'],
            'bank_account_holder' => ['nullable', 'string', 'max:150'],
        ]);

        if (! $user->canAccessStore($validated['store_id'])) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }

        $store = Store::where('tenant_id', $tenantId)->findOrFail($validated['store_id']);

        try {
            $merchant = $onboardingService->submitOnboarding($store, $validated, $user);

            $statusLabel = $merchant->status === 'active'
                ? 'aktif dan siap menerima pembayaran'
                : 'terkirim dan menunggu verifikasi';

            if ($request->wantsJson()) {
                return response()->json(['status' => 'success', 'merchant' => $merchant]);
            }

            return back()->with('success', "Pengajuan QRIS Merchant {$merchant->merchant_name} berhasil {$statusLabel}.");
        } catch (DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Sandbox helper: Activate pending merchant immediately when mock driver is used.
     */
    public function sandboxActivate(Request $request, StoreQrisMerchant $merchant, QrisOnboardingService $onboardingService): RedirectResponse
    {
        if (config('services.qris.driver', 'mock') !== 'mock' && ! $request->user()->isSuperAdmin()) {
            abort(403, 'Aktivasi instan hanya tersedia pada mode sandbox atau oleh Super Admin.');
        }

        $this->authorizeStoreMerchantAccess($request, $merchant);

        $onboardingService->verifyMerchant($merchant, 'active', $request->user());

        return back()->with('success', "QRIS Merchant {$merchant->merchant_name} telah diaktifkan.");
    }

    /**
     * Super Admin verification endpoint (approve / reject / suspend).
     */
    public function verifyMerchant(Request $request, StoreQrisMerchant $merchant, QrisOnboardingService $onboardingService): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,rejected,suspended,pending_verification'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $onboardingService->verifyMerchant(
                merchant: $merchant,
                status: $validated['status'],
                verifier: $request->user(),
                rejectionReason: $validated['rejection_reason'] ?? null
            );

            return back()->with('success', "Status QRIS Merchant {$updated->merchant_name} diperbarui ke {$updated->status}.");
        } catch (DomainException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Update destination bank account for store QRIS settlements.
     */
    public function updateBank(Request $request, QrisOnboardingService $onboardingService): RedirectResponse|JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenantId)],
            'bank_code' => ['required', 'string', 'max:30'],
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_account_number' => ['required', 'string', 'max:50'],
            'bank_account_holder' => ['required', 'string', 'max:150'],
        ]);

        $merchant = StoreQrisMerchant::where('tenant_id', $tenantId)
            ->where('store_id', $validated['store_id'])
            ->firstOrFail();

        $this->authorizeStoreMerchantAccess($request, $merchant);

        $updated = $onboardingService->updateBankAccount($merchant, $validated);

        if ($request->wantsJson()) {
            return response()->json(['status' => 'success', 'merchant' => $updated]);
        }

        return back()->with('success', 'Rekening bank pencairan QRIS berhasil diperbarui.');
    }

    /**
     * Request fund settlement (withdrawal) to bank account.
     */
    public function requestSettlement(Request $request, QrisSettlementService $settlementService): RedirectResponse|JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenantId)],
            'amount' => ['required', 'numeric', 'min:10000'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $merchant = StoreQrisMerchant::where('tenant_id', $tenantId)
            ->where('store_id', $validated['store_id'])
            ->firstOrFail();

        $this->authorizeStoreMerchantAccess($request, $merchant);

        try {
            $settlement = $settlementService->requestSettlement(
                merchant: $merchant,
                amount: (float) $validated['amount'],
                requestedBy: $request->user(),
                notes: $validated['notes'] ?? null
            );

            if ($request->wantsJson()) {
                return response()->json(['status' => 'success', 'settlement' => $settlement]);
            }

            return back()->with('success', "Penarikan dana {$settlement->settlement_number} sebesar Rp ".number_format((float) $settlement->amount, 0, ',', '.').' berhasil diproses.');
        } catch (DomainException $e) {
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /**
     * Download Static QRIS as PNG image.
     */
    public function downloadPng(Request $request, QrisPaymentService $paymentService)
    {
        $merchant = $this->resolveStoreMerchant($request);
        if ($merchant->status !== 'active') {
            abort(403, 'QRIS Statis hanya dapat diunduh setelah merchant diverifikasi aktif.');
        }
        if (! $merchant->static_qris_payload) {
            abort(404, 'Payload QRIS Statis tidak ditemukan.');
        }

        $pngBinary = $paymentService->renderQrPngBinary($merchant->static_qris_payload, 12);
        $filename = 'QRIS-'.Str::slug($merchant->merchant_name).'.png';

        return response($pngBinary, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Download printable A5 Static QRIS poster PDF.
     */
    public function downloadPosterPdf(Request $request, QrisPaymentService $paymentService)
    {
        $merchant = $this->resolveStoreMerchant($request);
        if ($merchant->status !== 'active') {
            abort(403, 'Poster QRIS A5 hanya dapat dicetak setelah merchant diverifikasi aktif.');
        }
        $pdf = $paymentService->generateStaticPosterPdf($merchant);
        $filename = 'QRIS-Poster-A5-'.Str::slug($merchant->merchant_name).'.pdf';

        return $pdf->download($filename);
    }

    /**
     * Manual status inquiry for a QRIS transaction.
     */
    public function inquire(Request $request, QrisTransaction $transaction, QrisPaymentService $paymentService): JsonResponse|RedirectResponse
    {
        if (! $request->user()->isSuperAdmin() && $transaction->tenant_id !== $request->user()->tenant_id) {
            abort(403, 'Akses transaksi lintas tenant ditolak.');
        }

        if (! $request->user()->canAccessStore($transaction->store_id)) {
            abort(403, 'Anda tidak memiliki akses ke toko ini.');
        }

        $updated = $paymentService->inquireTransaction($transaction);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'success',
                'transaction' => $updated,
            ]);
        }

        return back()->with('success', "Status transaksi {$updated->reference_id}: ".strtoupper($updated->status).'.');
    }

    /**
     * Sandbox helper: Simulate a Static QRIS scan payment from table/counter.
     */
    public function simulateStaticPayment(Request $request, QrisWebhookService $webhookService): RedirectResponse
    {
        if (config('services.qris.driver', 'mock') !== 'mock') {
            abort(403, 'Simulasi pembayaran hanya tersedia pada mode sandbox.');
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:1000'],
            'issuer_name' => ['required', 'string', 'max:60'],
        ]);

        $merchant = StoreQrisMerchant::where('tenant_id', $request->user()->tenant_id)
            ->where('store_id', $validated['store_id'])
            ->firstOrFail();

        $this->authorizeStoreMerchantAccess($request, $merchant);

        if ($merchant->status !== 'active') {
            return back()->withErrors(['error' => 'Aktifkan QRIS Merchant terlebih dahulu sebelum simulasi pembayaran.']);
        }

        $webhookService->processWebhookPayload([
            'provider' => 'mock',
            'event_id' => 'SIM-STATIC-'.Str::uuid(),
            'event_type' => 'qris.static.payment',
            'nmid' => $merchant->nmid,
            'store_id' => $merchant->store_id,
            'amount' => (float) $validated['amount'],
            'status' => 'paid',
            'issuer_name' => $validated['issuer_name'],
        ]);

        return back()->with('success', 'Simulasi pembayaran QRIS Statis sebesar Rp '.number_format((float) $validated['amount'], 0, ',', '.').' berhasil dicatat.');
    }

    private function resolveStoreMerchant(Request $request): StoreQrisMerchant
    {
        $user = $request->user();
        $storeId = $request->query('store_id') ?: $request->session()->get('active_store_id');

        $query = StoreQrisMerchant::where('tenant_id', $user->tenant_id);
        if ($storeId) {
            $query->where('store_id', $storeId);
        }

        $merchant = $query->firstOrFail();
        $this->authorizeStoreMerchantAccess($request, $merchant);

        return $merchant;
    }

    private function authorizeStoreMerchantAccess(Request $request, StoreQrisMerchant $merchant): void
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && $merchant->tenant_id !== $user->tenant_id) {
            abort(403, 'Akses ditolak.');
        }

        if (! $user->canAccessStore($merchant->store_id)) {
            abort(403, 'Anda tidak memiliki akses ke cabang toko ini.');
        }
    }
}
