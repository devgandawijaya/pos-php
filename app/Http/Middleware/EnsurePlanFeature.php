<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use App\Services\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlanFeature
{
    private const FEATURE_LABELS = [
        'pos' => 'POS Terminal',
        'inventory' => 'Manajemen Inventaris',
        'basic_reports' => 'Laporan Dasar',
        'multi_store' => 'Multi-Cabang Toko',
        'multi_warehouse' => 'Transfer Stok Antar Gudang',
        'advanced_reports' => 'Export & Analitik Lanjutan',
        'crm' => 'Pelanggan & CRM Loyalty',
        'promotions' => 'Promosi & Kupon Diskon',
    ];

    public function __construct(
        protected TenantManager $tenantManager,
        protected SubscriptionService $subscriptionService
    ) {}

    /**
     * Handle an incoming request and verify the tenant's plan includes the required feature.
     */
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        $tenant = $this->tenantManager->getTenant() ?? $user->tenant;
        if ($tenant && ! $this->subscriptionService->hasFeature($tenant, $feature)) {
            $label = self::FEATURE_LABELS[$feature] ?? $feature;
            $message = "Fitur '{$label}' tidak tersedia pada paket langganan Anda saat ini. Silakan upgrade ke paket Professional atau Enterprise.";

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                    'required_feature' => $feature,
                ], 403);
            }

            abort(403, $message);
        }

        return $next($request);
    }
}
