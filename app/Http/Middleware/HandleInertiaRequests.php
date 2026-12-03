<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Models\Tenant;
use App\Services\SubscriptionService;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $tenantManager = app(TenantManager::class);
        $tenant = $tenantManager->getTenant();

        $activeStoreId = $request->hasSession() ? $request->session()->get('active_store_id') : null;
        $activeStore = null;
        $availableStores = [];
        $planFeatures = ['*'];
        $subscriptionStatus = null;

        if ($user) {
            $user->loadMissing('roles.permissions');

            $isSuperAdmin = $user->isSuperAdmin();
            if ($tenant && ! $isSuperAdmin) {
                $subscriptionService = app(SubscriptionService::class);
                $planFeatures = $subscriptionService->getAllowedFeatures($tenant);
                $activeSub = $subscriptionService->getActiveSubscription($tenant);
                $subscriptionStatus = [
                    'isExpired' => $subscriptionService->isSubscriptionExpired($tenant),
                    'planSlug' => $activeSub?->plan?->slug,
                    'planName' => $activeSub?->plan?->name,
                    'status' => $activeSub?->status,
                    'endsAt' => $activeSub?->ends_at?->toIso8601String(),
                ];
            }
            $availableStores = $isSuperAdmin
                ? ($tenant
                    ? Store::where('tenant_id', $tenant->id)->where('is_active', true)->select('id', 'code', 'name', 'tax_percentage')->get()
                    : Store::where('is_active', true)->select('id', 'code', 'name', 'tax_percentage')->get())
                : ($user->isTenantOwner() || $user->hasRole('company-admin')
                    ? Store::where('tenant_id', $user->tenant_id)->where('is_active', true)->select('id', 'code', 'name', 'tax_percentage')->get()
                    : $user->stores()->where('is_active', true)->select('stores.id', 'stores.code', 'stores.name', 'stores.tax_percentage')->get());

            if ($activeStoreId) {
                $activeStore = $availableStores->firstWhere('id', $activeStoreId);
            }
            if (! $activeStore) {
                $activeStore = $availableStores->first() ?? $user->defaultStore();
                if ($activeStore && $request->hasSession()) {
                    $request->session()->put('active_store_id', $activeStore->id);
                }
            }
        }

        return [
            ...parent::share($request),
            'appName' => config('app.name', 'RIPos'),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'roles' => $user->roles->pluck('slug')->toArray(),
                    'permissions' => $user->isSuperAdmin() ? ['*'] : $user->roles->flatMap->permissions->pluck('name')->unique()->values()->toArray(),
                    'isSuperAdmin' => $user->isSuperAdmin(),
                ] : null,
                'tenant' => $tenant ? [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'currency' => $tenant->currency,
                    'timezone' => $tenant->timezone,
                    'status' => $tenant->status,
                ] : null,
                'allTenants' => $user && $user->isSuperAdmin()
                    ? Tenant::where('is_active', true)->select('id', 'name', 'slug')->get()
                    : [],
                'activeStore' => $activeStore ? [
                    'id' => $activeStore->id,
                    'code' => $activeStore->code,
                    'name' => $activeStore->name,
                    'taxPercentage' => $activeStore->tax_percentage,
                ] : null,
                'availableStores' => collect($availableStores)->map(fn ($s) => [
                    'id' => $s->id,
                    'code' => $s->code,
                    'name' => $s->name,
                ])->values(),
                'planFeatures' => $planFeatures,
                'subscriptionStatus' => $subscriptionStatus,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'info' => fn () => $request->session()->get('info'),
            ],
        ];
    }
}
