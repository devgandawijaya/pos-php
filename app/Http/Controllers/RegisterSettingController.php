<?php

namespace App\Http\Controllers;

use App\Models\Register;
use App\Models\Store;
use App\Models\Warehouse;
use App\Services\SubscriptionService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RegisterSettingController extends Controller
{
    /**
     * Display cash register and receipt printout settings.
     */
    public function index(Request $request): Response
    {
        $tenantId = $request->user()->tenant_id;

        $stores = Store::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'address', 'phone', 'email', 'tax_percentage']);

        $selectedStoreId = $request->input('store_id') ?: $request->session()->get('active_store_id') ?: $stores->first()?->id;

        $selectedStore = $stores->firstWhere('id', $selectedStoreId) ?? $stores->first();

        // Get or create default register for the store
        $registers = [];
        if ($selectedStore) {
            $registers = Register::where('store_id', $selectedStore->id)
                ->where('tenant_id', $tenantId)
                ->orderBy('code')
                ->get();

            if ($registers->isEmpty()) {
                $defaultRegister = Register::create([
                    'tenant_id' => $tenantId,
                    'store_id' => $selectedStore->id,
                    'code' => 'POS-01',
                    'name' => 'Mesin Kasir Utama 01',
                    'printer_type' => 'thermal_80mm',
                    'paper_size' => '80mm',
                    'header_text' => 'Selamat Datang di Toko Kami',
                    'footer_text' => 'Barang yang sudah dibeli dapat ditukar maksimal 2x24 jam dengan membawa struk asli. Terima kasih!',
                    'show_logo' => true,
                    'show_cashier' => true,
                    'show_customer' => true,
                    'show_tax_details' => true,
                    'show_barcode' => true,
                    'auto_print' => false,
                    'open_cash_drawer' => true,
                    'auto_cut' => true,
                    'connection_type' => 'browser',
                    'is_active' => true,
                ]);
                $registers = collect([$defaultRegister]);
            }
        }

        $warehouses = $selectedStore
            ? Warehouse::where('store_id', $selectedStore->id)
                ->where('tenant_id', $tenantId)
                ->orderBy('code')
                ->get(['id', 'store_id', 'code', 'name', 'address', 'is_active'])
            : collect();

        return Inertia::render('Settings/PosRegister', [
            'stores' => $stores,
            'selectedStore' => $selectedStore,
            'registers' => $registers,
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * Create a new store branch with subscription quota enforcement.
     */
    public function storeBranch(Request $request, SubscriptionService $subscriptionService): RedirectResponse
    {
        $user = $request->user();
        $tenant = $user->tenant;
        if (! $tenant) {
            abort(403, 'Organisasi tenant tidak ditemukan.');
        }

        try {
            $subscriptionService->assertCanCreateStore($tenant);
        } catch (DomainException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('stores', 'code')->where('tenant_id', $tenant->id)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'tax_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $store = Store::create([
            'tenant_id' => $tenant->id,
            'code' => strtoupper(trim($validated['code'])),
            'name' => $validated['name'],
            'address' => $validated['address'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'timezone' => $tenant->timezone ?? 'Asia/Jakarta',
            'tax_percentage' => $validated['tax_percentage'],
            'is_active' => true,
        ]);

        $user->stores()->syncWithoutDetaching([
            $store->id => ['tenant_id' => $tenant->id, 'is_default' => false],
        ]);

        return back()->with('success', "Cabang toko {$store->name} berhasil ditambahkan.");
    }

    /**
     * Create a new warehouse with subscription quota enforcement.
     */
    public function storeWarehouse(Request $request, SubscriptionService $subscriptionService): RedirectResponse
    {
        $tenant = $request->user()->tenant;
        if (! $tenant) {
            abort(403, 'Organisasi tenant tidak ditemukan.');
        }

        try {
            $subscriptionService->assertCanCreateWarehouse($tenant);
        } catch (DomainException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenant->id)],
            'code' => ['required', 'string', 'max:30', Rule::unique('warehouses', 'code')->where('tenant_id', $tenant->id)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        $warehouse = Warehouse::create([
            'tenant_id' => $tenant->id,
            'store_id' => $validated['store_id'],
            'code' => strtoupper(trim($validated['code'])),
            'name' => $validated['name'],
            'address' => $validated['address'] ?? null,
            'is_active' => true,
        ]);

        return back()->with('success', "Gudang {$warehouse->name} berhasil ditambahkan.");
    }

    /**
     * Create a new POS register with subscription quota enforcement.
     */
    public function storeRegister(Request $request, SubscriptionService $subscriptionService): RedirectResponse
    {
        $tenant = $request->user()->tenant;
        if (! $tenant) {
            abort(403, 'Organisasi tenant tidak ditemukan.');
        }

        try {
            $subscriptionService->assertCanCreateRegister($tenant);
        } catch (DomainException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid', Rule::exists('stores', 'id')->where('tenant_id', $tenant->id)],
            'code' => ['required', 'string', 'max:30', Rule::unique('registers', 'code')->where('store_id', $request->input('store_id'))],
            'name' => ['required', 'string', 'max:255'],
            'paper_size' => ['required', 'in:58mm,80mm'],
        ]);

        $register = Register::create([
            'tenant_id' => $tenant->id,
            'store_id' => $validated['store_id'],
            'code' => strtoupper(trim($validated['code'])),
            'name' => $validated['name'],
            'printer_type' => $validated['paper_size'] === '58mm' ? 'thermal_58mm' : 'thermal_80mm',
            'paper_size' => $validated['paper_size'],
            'header_text' => 'Selamat Datang di Toko Kami',
            'footer_text' => 'Terima kasih atas kunjungan Anda!',
            'show_logo' => true,
            'show_cashier' => true,
            'show_customer' => true,
            'show_tax_details' => true,
            'show_barcode' => true,
            'auto_print' => false,
            'open_cash_drawer' => true,
            'auto_cut' => true,
            'connection_type' => 'browser',
            'is_active' => true,
        ]);

        return back()->with('success', "Register kasir {$register->name} berhasil ditambahkan.");
    }

    /**
     * Update register and receipt settings.
     */
    public function update(Request $request, Register $register): RedirectResponse
    {
        $tenantId = $request->user()->tenant_id;

        if ($register->tenant_id !== $tenantId) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'printer_type' => ['required', 'string', 'max:50'],
            'paper_size' => ['required', 'in:58mm,80mm'],
            'header_text' => ['nullable', 'string', 'max:1000'],
            'footer_text' => ['nullable', 'string', 'max:1000'],
            'show_logo' => ['boolean'],
            'show_cashier' => ['boolean'],
            'show_customer' => ['boolean'],
            'show_tax_details' => ['boolean'],
            'show_barcode' => ['boolean'],
            'auto_print' => ['boolean'],
            'open_cash_drawer' => ['boolean'],
            'auto_cut' => ['boolean'],
            'connection_type' => ['required', 'in:browser,network,bluetooth'],
            'printer_ip' => ['nullable', 'string', 'max:50'],
            'printer_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'is_active' => ['boolean'],
        ]);

        $register->update($validated);

        return back()->with('success', "Pengaturan mesin kasir {$register->name} berhasil disimpan.");
    }
}
