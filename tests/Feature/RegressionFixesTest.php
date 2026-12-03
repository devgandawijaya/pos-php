<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Promotion;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Register;
use App\Models\Role;
use App\Models\Shift;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\PromotionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegressionFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_http_checkout_applies_coupon_code_and_payment_reference(): void
    {
        $tenant = Tenant::create(['name' => 'Tenant POS', 'slug' => 'tenant-pos', 'status' => 'active']);
        $store = Store::create(['tenant_id' => $tenant->id, 'code' => 'ST-01', 'name' => 'Store 1', 'tax_percentage' => 11.00]);
        $register = Register::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'POS-01', 'name' => 'Kasir 1', 'is_active' => true]);
        $warehouse = Warehouse::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'WH-01', 'name' => 'Gudang 1', 'is_active' => true]);
        $unit = Unit::create(['tenant_id' => $tenant->id, 'code' => 'PCS', 'name' => 'Pcs']);
        $category = ProductCategory::create(['tenant_id' => $tenant->id, 'name' => 'Minuman', 'slug' => 'minuman']);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'sku' => 'KOPI-01',
            'name' => 'Kopi Susu',
            'purchase_cost' => 10000,
            'selling_price' => 20000,
            'track_inventory' => true,
            'status' => 'active',
        ]);

        StockBalance::create([
            'tenant_id' => $tenant->id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $product->id,
            'quantity' => 50,
            'reserved_quantity' => 0,
        ]);

        Promotion::create([
            'tenant_id' => $tenant->id,
            'name' => 'Diskon 5000',
            'code' => 'KOPI5K',
            'type' => 'fixed',
            'discount_value' => 5000,
            'target_type' => 'category',
            'target_id' => $category->id,
            'is_active' => true,
        ]);

        $cashierRole = Role::firstOrCreate(['slug' => 'cashier', 'tenant_id' => null], ['name' => 'Cashier', 'is_system' => true]);
        $cashier = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kasir Uji',
            'email' => 'kasir.uji@pos.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $cashier->assignRole($cashierRole);
        $cashier->stores()->sync([$store->id => ['tenant_id' => $tenant->id, 'is_default' => true]]);

        // Subtotal = 2 * 20,000 = 40,000; Coupon = 5,000 -> Taxable = 35,000; Tax 11% = 3,850 -> Total = 38,850
        $response = $this->actingAs($cashier)->postJson('/pos/checkout', [
            'store_id' => $store->id,
            'register_id' => $register->id,
            'coupon_code' => 'KOPI5K',
            'payment_method' => 'qris',
            'paid_amount' => 38850,
            'payment_reference' => 'QRIS-REF-9988',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonPath('order.coupon_code', 'KOPI5K');
        $response->assertJsonPath('order.discount_amount', '5000.00');
        $response->assertJsonPath('order.total_amount', '38850.00');
        $response->assertJsonPath('order.payments.0.reference_number', 'QRIS-REF-9988');
    }

    public function test_category_targeted_promotion_rejects_ineligible_cart(): void
    {
        $tenant = Tenant::create(['name' => 'Tenant Promo', 'slug' => 'tenant-promo']);
        $unit = Unit::create(['tenant_id' => $tenant->id, 'code' => 'PCS', 'name' => 'Pcs']);
        $catA = ProductCategory::create(['tenant_id' => $tenant->id, 'name' => 'Kat A', 'slug' => 'kat-a']);
        $catB = ProductCategory::create(['tenant_id' => $tenant->id, 'name' => 'Kat B', 'slug' => 'kat-b']);

        $productB = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $catB->id,
            'unit_id' => $unit->id,
            'sku' => 'PRDB-1',
            'name' => 'Produk B',
            'selling_price' => 30000,
        ]);

        Promotion::create([
            'tenant_id' => $tenant->id,
            'name' => 'Promo Khusus Kat A',
            'code' => 'KATA10',
            'type' => 'percentage',
            'discount_value' => 10,
            'target_type' => 'category',
            'target_id' => $catA->id,
            'is_active' => true,
        ]);

        $this->expectException(DomainException::class);
        app(PromotionService::class)->validateCoupon(
            code: 'KATA10',
            subtotal: 30000,
            cartItems: [['product_id' => $productB->id, 'quantity' => 1, 'unit_price' => 30000]],
            customer: null,
            tenantId: $tenant->id
        );
    }

    public function test_partial_po_receipt_with_zero_qty_item_stays_partially_received(): void
    {
        $tenant = Tenant::create(['name' => 'Tenant PO', 'slug' => 'tenant-po']);
        $store = Store::create(['tenant_id' => $tenant->id, 'code' => 'ST-1', 'name' => 'Store 1']);
        $warehouse = Warehouse::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'WH-1', 'name' => 'Gudang 1']);
        $unit = Unit::create(['tenant_id' => $tenant->id, 'code' => 'PCS', 'name' => 'Pcs']);
        $supplier = Supplier::create(['tenant_id' => $tenant->id, 'code' => 'SUP-1', 'name' => 'Supplier 1']);

        $p1 = Product::create(['tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'sku' => 'P1', 'name' => 'Item 1', 'purchase_cost' => 1000, 'selling_price' => 2000]);
        $p2 = Product::create(['tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'sku' => 'P2', 'name' => 'Item 2', 'purchase_cost' => 1000, 'selling_price' => 2000]);

        $po = PurchaseOrder::create([
            'tenant_id' => $tenant->id,
            'po_number' => 'PO-PARTIAL-01',
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'approved',
            'order_date' => now()->toDateString(),
            'subtotal' => 20000,
            'tax_amount' => 2200,
            'total_amount' => 22200,
        ]);

        $item1 = PurchaseOrderItem::create(['tenant_id' => $tenant->id, 'purchase_order_id' => $po->id, 'product_id' => $p1->id, 'quantity_ordered' => 10, 'quantity_received' => 0, 'unit_cost' => 1000, 'subtotal' => 10000]);
        $item2 = PurchaseOrderItem::create(['tenant_id' => $tenant->id, 'purchase_order_id' => $po->id, 'product_id' => $p2->id, 'quantity_ordered' => 10, 'quantity_received' => 0, 'unit_cost' => 1000, 'subtotal' => 10000]);

        app(InventoryService::class)->receiveGoods($po, [
            ['purchase_order_item_id' => $item1->id, 'quantity_received' => 10],
            ['purchase_order_item_id' => $item2->id, 'quantity_received' => 0],
        ]);

        $this->assertEquals('partially_received', $po->fresh()->status);
    }

    public function test_rbac_and_tenant_isolation_protections(): void
    {
        $tenantA = Tenant::create(['name' => 'Tenant A', 'slug' => 'ta', 'status' => 'active']);
        $tenantB = Tenant::create(['name' => 'Tenant B', 'slug' => 'tb', 'status' => 'active']);
        $storeA = Store::create(['tenant_id' => $tenantA->id, 'code' => 'SA', 'name' => 'Store A']);
        $storeB = Store::create(['tenant_id' => $tenantB->id, 'code' => 'SB', 'name' => 'Store B']);

        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $cashierRole = Role::firstOrCreate(['slug' => 'cashier', 'tenant_id' => null], ['name' => 'Cashier', 'is_system' => true]);
        $superRole = Role::firstOrCreate(['slug' => 'super-admin', 'tenant_id' => null], ['name' => 'Super Admin', 'is_system' => true]);

        $ownerA = User::create(['tenant_id' => $tenantA->id, 'name' => 'Owner A', 'email' => 'ownera@test.com', 'password' => bcrypt('password'), 'status' => 'active']);
        $ownerA->assignRole($ownerRole);

        $cashierA = User::create(['tenant_id' => $tenantA->id, 'name' => 'Cashier A', 'email' => 'cashiera@test.com', 'password' => bcrypt('password'), 'status' => 'active']);
        $cashierA->assignRole($cashierRole);

        // 1. Cashier cannot access admin/users/subscription/registers
        $this->actingAs($cashierA)->get('/users')->assertStatus(403);
        $this->actingAs($cashierA)->get('/subscription')->assertStatus(403);
        $this->actingAs($cashierA)->get('/settings/registers')->assertStatus(403);
        $this->actingAs($cashierA)->get('/admin/tenants')->assertStatus(403);

        // 2. Owner A cannot switch active store to Tenant B's store
        $this->actingAs($ownerA)->post('/stores/switch', ['store_id' => $storeB->id])->assertStatus(403);

        // 3. Owner A cannot assign super-admin role when creating user
        $this->actingAs($ownerA)->post('/users', [
            'name' => 'Escalated User',
            'email' => 'esc@test.com',
            'password' => 'password123',
            'role_id' => $superRole->id,
            'status' => 'active',
        ])->assertSessionHasErrors('role_id');

        // 4. API customer search does not leak Tenant B customers to Tenant A
        Customer::create(['tenant_id' => $tenantA->id, 'code' => 'CA1', 'name' => 'Andi Alpha', 'phone' => '0811111111']);
        Customer::create(['tenant_id' => $tenantB->id, 'code' => 'CB1', 'name' => 'Budi Beta', 'phone' => '0899999999']);

        $token = $ownerA->createToken('test')->plainTextToken;
        $apiResp = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/customers?search=0899999999');
        $apiResp->assertOk();
        $this->assertCount(0, $apiResp->json('data'));

        // 5. Payment webhook rejects unsigned request
        $this->postJson('/api/v1/payments/webhook', ['event_id' => 'EVT-UNSIGNED'])->assertStatus(401);

        // 6. API list endpoints return JSON, not Inertia HTML
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/shifts')->assertOk()->assertJsonPath('status', 'success');
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/promotions')->assertOk()->assertJsonPath('status', 'success');
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/refunds')->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_api_rbac_and_owner_only_subscription_upgrade(): void
    {
        $tenant = Tenant::create(['name' => 'RBAC Api Co', 'slug' => 'rbac-api-co', 'status' => 'active']);
        $store = Store::create(['tenant_id' => $tenant->id, 'code' => 'R1', 'name' => 'R1', 'timezone' => 'Asia/Jakarta']);
        $register = Register::create(['tenant_id' => $tenant->id, 'store_id' => $store->id, 'code' => 'REG1', 'name' => 'Reg 1']);

        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $adminRole = Role::firstOrCreate(['slug' => 'company-admin', 'tenant_id' => null], ['name' => 'Company Admin', 'is_system' => true]);
        $cashierRole = Role::firstOrCreate(['slug' => 'cashier', 'tenant_id' => null], ['name' => 'Cashier', 'is_system' => true]);

        $starter = SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 149000,
            'price_annual' => 1490000,
            'max_stores' => 1,
            'max_registers' => 2,
            'max_warehouses' => 1,
            'max_users' => 3,
            'features' => ['pos', 'inventory', 'basic_reports'],
            'is_active' => true,
        ]);
        $pro = SubscriptionPlan::create([
            'name' => 'Professional',
            'slug' => 'professional',
            'price_monthly' => 399000,
            'price_annual' => 3990000,
            'max_stores' => 5,
            'max_registers' => 10,
            'max_warehouses' => 5,
            'max_users' => 15,
            'features' => ['pos', 'multi_store', 'multi_warehouse', 'advanced_reports', 'crm', 'promotions'],
            'is_active' => true,
        ]);

        Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $pro->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Owner',
            'email' => 'owner-api@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $owner->assignRole($ownerRole);

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin',
            'email' => 'admin-api@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $admin->assignRole($adminRole);

        $cashier = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cashier',
            'email' => 'cashier-api@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $cashier->assignRole($cashierRole);

        foreach ([$owner, $admin, $cashier] as $u) {
            $u->stores()->attach($store->id, ['tenant_id' => $tenant->id, 'is_default' => true]);
        }

        $shift = Shift::create([
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'status' => 'closed',
            'opened_at' => now()->subHours(4),
            'closed_at' => now(),
            'opening_cash' => 100000,
            'expected_cash' => 100000,
            'actual_cash' => 100000,
        ]);

        // Cashier forbidden from restricted API routes
        $cashierToken = $cashier->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->postJson('/api/v1/inventory/adjust', [])->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->postJson('/api/v1/shifts/'.$shift->id.'/approve')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->getJson('/api/v1/promotions')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->getJson('/api/v1/refunds')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->getJson('/api/v1/analytics/summary')->assertStatus(403);
        $this->withHeader('Authorization', 'Bearer '.$cashierToken)->postJson('/api/v1/subscription/upgrade', ['plan_id' => $starter->id])->assertStatus(403);

        // Company Admin forbidden from upgrading subscription (both Web and API), Owner allowed
        $adminToken = $admin->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->postJson('/api/v1/subscription/upgrade', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(403);

        $this->actingAs($admin)
            ->withSession(['active_store_id' => $store->id])
            ->post('/subscription/upgrade', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->assertStatus(403);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->post('/subscription/upgrade', ['plan_id' => $pro->id, 'billing_cycle' => 'monthly'])
            ->assertRedirect();
    }

    public function test_plan_feature_gating_blocks_starter_and_allows_professional(): void
    {
        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $starter = SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 149000,
            'price_annual' => 1490000,
            'max_stores' => 1,
            'max_registers' => 2,
            'max_warehouses' => 1,
            'max_users' => 3,
            'features' => ['pos', 'inventory', 'basic_reports'],
            'is_active' => true,
        ]);
        $pro = SubscriptionPlan::create([
            'name' => 'Professional',
            'slug' => 'professional',
            'price_monthly' => 399000,
            'price_annual' => 3990000,
            'max_stores' => 5,
            'max_registers' => 10,
            'max_warehouses' => 5,
            'max_users' => 15,
            'features' => ['pos', 'multi_store', 'multi_warehouse', 'advanced_reports', 'crm', 'promotions'],
            'is_active' => true,
        ]);

        $starterTenant = Tenant::create(['name' => 'Starter Shop', 'slug' => 'starter-shop', 'status' => 'active']);
        $starterStore = Store::create(['tenant_id' => $starterTenant->id, 'code' => 'S1', 'name' => 'S1', 'timezone' => 'Asia/Jakarta']);
        Subscription::create([
            'tenant_id' => $starterTenant->id,
            'plan_id' => $starter->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);
        $starterOwner = User::create([
            'tenant_id' => $starterTenant->id,
            'name' => 'Starter Owner',
            'email' => 'starter-owner@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $starterOwner->assignRole($ownerRole);
        $starterOwner->stores()->attach($starterStore->id, ['tenant_id' => $starterTenant->id, 'is_default' => true]);

        // Starter blocked from Pro features
        $this->actingAs($starterOwner)->withSession(['active_store_id' => $starterStore->id])->get('/promotions')->assertStatus(403);
        $this->actingAs($starterOwner)->withSession(['active_store_id' => $starterStore->id])->get('/stock-transfers')->assertStatus(403);
        $this->actingAs($starterOwner)->withSession(['active_store_id' => $starterStore->id])->get('/analytics/export')->assertStatus(403);
        $this->actingAs($starterOwner)->withSession(['active_store_id' => $starterStore->id])->post('/customers', ['name' => 'Budi'])->assertStatus(403);

        // Professional allowed
        $proTenant = Tenant::create(['name' => 'Pro Shop', 'slug' => 'pro-shop', 'status' => 'active']);
        $proStore = Store::create(['tenant_id' => $proTenant->id, 'code' => 'P1', 'name' => 'P1', 'timezone' => 'Asia/Jakarta']);
        Subscription::create([
            'tenant_id' => $proTenant->id,
            'plan_id' => $pro->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);
        $proOwner = User::create([
            'tenant_id' => $proTenant->id,
            'name' => 'Pro Owner',
            'email' => 'pro-owner@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $proOwner->assignRole($ownerRole);
        $proOwner->stores()->attach($proStore->id, ['tenant_id' => $proTenant->id, 'is_default' => true]);

        $this->actingAs($proOwner)->withSession(['active_store_id' => $proStore->id])->get('/promotions')->assertOk();
        $this->actingAs($proOwner)->withSession(['active_store_id' => $proStore->id])->get('/stock-transfers')->assertOk();
        $this->actingAs($proOwner)->withSession(['active_store_id' => $proStore->id])->get('/analytics/export')->assertOk();
        $this->actingAs($proOwner)->withSession(['active_store_id' => $proStore->id])->post('/customers', ['code' => 'CUST-001', 'name' => 'Budi CRM'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['tenant_id' => $proTenant->id, 'name' => 'Budi CRM']);
    }

    public function test_expired_subscription_blocks_operational_routes_and_expires_via_command(): void
    {
        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $starter = SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 149000,
            'price_annual' => 1490000,
            'max_stores' => 1,
            'max_registers' => 2,
            'max_warehouses' => 1,
            'max_users' => 3,
            'features' => ['pos', 'inventory', 'basic_reports'],
            'is_active' => true,
        ]);

        $tenant = Tenant::create(['name' => 'Expired Shop', 'slug' => 'expired-shop', 'status' => 'active']);
        $store = Store::create(['tenant_id' => $tenant->id, 'code' => 'E1', 'name' => 'E1', 'timezone' => 'Asia/Jakarta']);
        $sub = Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $starter->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->subMinute(),
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Expired Owner',
            'email' => 'expired-owner@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $owner->assignRole($ownerRole);
        $owner->stores()->attach($store->id, ['tenant_id' => $tenant->id, 'is_default' => true]);

        // Artisan command transitions overdue active subscription to expired
        $this->artisan('subscriptions:expire-overdue')->assertSuccessful();
        $this->assertEquals('expired', $sub->fresh()->status);

        // Operational web routes redirect to /subscription
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->get('/dashboard')
            ->assertRedirect(route('subscription.index'));

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->get('/pos')
            ->assertRedirect(route('subscription.index'));

        // Subscription page itself remains accessible
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->get('/subscription')
            ->assertOk();

        // API returns HTTP 402 on operational routes, 200 on subscription usage
        $token = $owner->createToken('test')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/products')->assertStatus(402);
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/subscription/usage')->assertOk();
    }

    public function test_store_warehouse_register_creation_enforces_subscription_quotas(): void
    {
        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $starter = SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 149000,
            'price_annual' => 1490000,
            'max_stores' => 1,
            'max_registers' => 2,
            'max_warehouses' => 1,
            'max_users' => 3,
            'features' => ['pos', 'inventory', 'basic_reports'],
            'is_active' => true,
        ]);

        $tenant = Tenant::create(['name' => 'Quota Shop', 'slug' => 'quota-shop', 'status' => 'active']);
        $store = Store::create(['tenant_id' => $tenant->id, 'code' => 'Q1', 'name' => 'Q1', 'timezone' => 'Asia/Jakarta']);
        Subscription::create([
            'tenant_id' => $tenant->id,
            'plan_id' => $starter->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);

        $owner = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Quota Owner',
            'email' => 'quota-owner@test.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $owner->assignRole($ownerRole);
        $owner->stores()->attach($store->id, ['tenant_id' => $tenant->id, 'is_default' => true]);

        // 1. Store quota already 1/1 -> creating 2nd store fails with session error
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->post('/settings/stores', [
                'code' => 'Q2',
                'name' => 'Cabang Kedua',
                'tax_percentage' => 11,
            ])
            ->assertSessionHasErrors('error');
        $this->assertDatabaseMissing('stores', ['tenant_id' => $tenant->id, 'code' => 'Q2']);

        // 2. Warehouse quota 0/1 -> 1st succeeds, 2nd fails
        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->post('/settings/warehouses', [
                'store_id' => $store->id,
                'code' => 'WH-01',
                'name' => 'Gudang Utama',
            ])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('warehouses', ['tenant_id' => $tenant->id, 'code' => 'WH-01']);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->post('/settings/warehouses', [
                'store_id' => $store->id,
                'code' => 'WH-02',
                'name' => 'Gudang Kedua',
            ])
            ->assertSessionHasErrors('error');

        // 3. Register quota 0/2 -> 1st & 2nd succeed, 3rd fails
        foreach (['REG-01', 'REG-02'] as $code) {
            $this->actingAs($owner)
                ->withSession(['active_store_id' => $store->id])
                ->post('/settings/registers', [
                    'store_id' => $store->id,
                    'code' => $code,
                    'name' => 'Kasir '.$code,
                    'paper_size' => '80mm',
                ])
                ->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('registers', 2);

        $this->actingAs($owner)
            ->withSession(['active_store_id' => $store->id])
            ->post('/settings/registers', [
                'store_id' => $store->id,
                'code' => 'REG-03',
                'name' => 'Kasir 3',
                'paper_size' => '80mm',
            ])
            ->assertSessionHasErrors('error');
    }
}
