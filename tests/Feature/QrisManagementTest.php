<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\QrisTransaction;
use App\Models\QrisWebhookLog;
use App\Models\Register;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\Store;
use App\Models\StoreQrisMerchant;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Qris\EmvQrisGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QrisManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Store $store;

    protected Warehouse $warehouse;

    protected Register $register;

    protected User $owner;

    protected User $cashier;

    protected User $superAdmin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Warung Maju Group',
            'slug' => 'warung-maju',
            'status' => 'active',
        ]);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'WMJ',
            'name' => 'Warung Maju Jaya',
            'timezone' => 'Asia/Jakarta',
            'tax_percentage' => 0,
            'is_active' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'WH-WMJ',
            'name' => 'Gudang WMJ',
            'is_active' => true,
        ]);

        $this->register = Register::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'POS-01',
            'name' => 'Kasir 01',
            'is_active' => true,
        ]);

        $ownerRole = Role::firstOrCreate(['slug' => 'owner', 'tenant_id' => null], ['name' => 'Owner', 'is_system' => true]);
        $cashierRole = Role::firstOrCreate(['slug' => 'cashier', 'tenant_id' => null], ['name' => 'Cashier', 'is_system' => true]);
        $superRole = Role::firstOrCreate(['slug' => 'super-admin', 'tenant_id' => null], ['name' => 'Super Admin', 'is_system' => true]);

        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Pemilik Warung',
            'email' => 'owner@wmj.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $this->owner->assignRole($ownerRole);
        $this->owner->stores()->attach($this->store->id, ['tenant_id' => $this->tenant->id, 'is_default' => true]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kasir Warung',
            'email' => 'kasir@wmj.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $this->cashier->assignRole($cashierRole);
        $this->cashier->stores()->attach($this->store->id, ['tenant_id' => $this->tenant->id, 'is_default' => true]);

        $this->superAdmin = User::create([
            'tenant_id' => null,
            'name' => 'Super Admin',
            'email' => 'superadmin@ripos.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
        $this->superAdmin->assignRole($superRole);

        $unit = Unit::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'PCS',
            'name' => 'Pieces',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'tenant_id' => $this->tenant->id,
            'unit_id' => $unit->id,
            'sku' => 'KOPI-01',
            'name' => 'Kopi Susu Aren',
            'purchase_cost' => 10000,
            'selling_price' => 20000,
            'track_inventory' => true,
            'status' => 'active',
        ]);

        StockBalance::create([
            'tenant_id' => $this->tenant->id,
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id,
            'quantity' => 50,
            'average_cost' => 10000,
        ]);
    }

    public function test_one_store_can_only_submit_one_qris_merchant_and_super_admin_verifies(): void
    {
        // Cashier is blocked from Manajemen QRIS
        $this->actingAs($this->cashier)
            ->withSession(['active_store_id' => $this->store->id])
            ->get('/qris')
            ->assertStatus(403);

        // Owner submits 1st QRIS merchant onboarding
        $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->post('/qris/onboarding', [
                'store_id' => $this->store->id,
                'merchant_name' => 'Warung Maju Jaya',
                'merchant_city' => 'Jakarta',
                'postal_code' => '12345',
                'owner_name' => 'Budi Santoso',
                'owner_nik' => '3174012345678901',
                'business_type' => 'usaha_kecil',
                'bank_code' => 'BCA',
                'bank_name' => 'Bank Central Asia',
                'bank_account_number' => '1234567890',
                'bank_account_holder' => 'BUDI SANTOSO',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $merchant = StoreQrisMerchant::where('store_id', $this->store->id)->firstOrFail();
        $this->assertEquals('WARUNG MAJU JAYA', $merchant->merchant_name);
        $this->assertEquals('pending_verification', $merchant->status);
        $this->assertNotEmpty($merchant->nmid);
        $this->assertStringStartsWith('000201010211', $merchant->static_qris_payload);

        // Verify EMVCo CRC16 checksum on static payload
        $generator = app(EmvQrisGenerator::class);
        $bodyWithoutCrc = substr($merchant->static_qris_payload, 0, -4);
        $this->assertEquals($generator->crc16($bodyWithoutCrc), substr($merchant->static_qris_payload, -4));

        // 2nd onboarding attempt for same store is rejected (1 Toko = 1 QRIS)
        $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->post('/qris/onboarding', [
                'store_id' => $this->store->id,
                'merchant_name' => 'Duplikat QRIS',
                'merchant_city' => 'Jakarta',
                'owner_name' => 'Budi Santoso',
                'owner_nik' => '3174012345678901',
                'business_type' => 'usaha_kecil',
            ])
            ->assertSessionHasErrors('error');
        $this->assertDatabaseCount('store_qris_merchants', 1);

        // Super Admin verifies & activates the merchant
        $this->actingAs($this->superAdmin)
            ->post("/admin/qris-merchants/{$merchant->id}/verify", ['status' => 'active'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertEquals('active', $merchant->fresh()->status);

        // Page renders cleanly + PNG & A5 PDF downloads work
        $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->get('/qris')
            ->assertOk();

        $pngResp = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->get('/qris/download/png');
        $pngResp->assertOk();
        $this->assertStringContainsString('image/png', (string) $pngResp->headers->get('Content-Type'));

        $pdfResp = $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->get('/qris/download/pdf');
        $pdfResp->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResp->headers->get('Content-Type'));
    }

    public function test_dynamic_qris_checkout_webhook_settlement_idempotency_and_stock_deduction(): void
    {
        $merchant = $this->createActiveMerchant();

        // Cashier generates Dynamic QRIS at POS Terminal for 2x Kopi Susu Aren = Rp 40.000
        $chargeResp = $this->actingAs($this->cashier)
            ->withSession(['active_store_id' => $this->store->id])
            ->postJson('/pos/qris/charge', [
                'store_id' => $this->store->id,
                'register_id' => $this->register->id,
                'payment_method' => 'qris',
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 2],
                ],
            ]);

        $chargeResp->assertOk()->assertJsonPath('status', 'success');

        $referenceId = $chargeResp->json('qris_transaction.reference_id');
        $orderId = $chargeResp->json('order.id');
        $qrSvgDataUri = $chargeResp->json('qr_svg_data_uri');

        $this->assertNotEmpty($referenceId);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qrSvgDataUri);
        $this->assertStringStartsWith('000201010212', $chargeResp->json('qris_transaction.qr_payload'));

        // Order is pending_payment and stock is NOT deducted yet
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'pending_payment']);
        $this->assertEquals(50, (float) StockBalance::where('product_id', $this->product->id)->value('quantity'));

        // Pending status poll reports pending
        $this->actingAs($this->cashier)
            ->withSession(['active_store_id' => $this->store->id])
            ->getJson("/pos/qris/status/{$referenceId}")
            ->assertOk()
            ->assertJsonPath('qris_status', 'pending');

        // Unsigned / invalid HMAC signature webhook is rejected with 401 and logged
        $payload = [
            'event_id' => 'EVT-QRIS-1001',
            'provider' => 'mock',
            'reference_id' => $referenceId,
            'amount' => 40000,
            'status' => 'paid',
            'issuer_name' => 'GoPay',
            'rrn' => '123456789012',
        ];

        $this->postJson('/api/v1/qris/webhook', $payload, ['X-Signature' => 'invalid-sig'])
            ->assertStatus(401);

        $this->assertDatabaseHas('qris_webhook_logs', [
            'status' => 'rejected_signature',
            'reference_id' => $referenceId,
        ]);

        // Valid signed webhook settles order to PAID, deducts stock, and credits MDR-netted balance
        $secret = config('services.qris.webhook_secret', 'pos_default_secret_token_123');
        $rawBody = json_encode($payload);
        $validSignature = hash_hmac('sha256', $rawBody, $secret);

        $this->postJson('/api/v1/qris/webhook', $payload, ['X-Signature' => $validSignature])
            ->assertOk()
            ->assertJsonPath('result.status', 'processed')
            ->assertJsonPath('result.qris_status', 'paid');

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'paid']);
        $this->assertDatabaseHas('order_payments', ['order_id' => $orderId, 'status' => 'success', 'payment_channel' => 'GoPay']);
        $this->assertEquals(48, (float) StockBalance::where('product_id', $this->product->id)->value('quantity'));

        // MDR 0.7% on 40,000 = 280; net = 39,720
        $tx = QrisTransaction::where('reference_id', $referenceId)->firstOrFail();
        $this->assertEquals('paid', $tx->status);
        $this->assertEquals(280.00, (float) $tx->mdr_fee);
        $this->assertEquals(39720.00, (float) $tx->net_amount);
        $this->assertEquals(39720.00, (float) $merchant->fresh()->available_balance);

        // Polling status returns paid + order status paid for receipt printing
        $this->actingAs($this->cashier)
            ->withSession(['active_store_id' => $this->store->id])
            ->getJson("/pos/qris/status/{$referenceId}")
            ->assertOk()
            ->assertJsonPath('qris_status', 'paid')
            ->assertJsonPath('order.status', 'paid');

        // Idempotency: Duplicate webhook with same event_id does NOT double-credit balance
        $this->postJson('/api/v1/qris/webhook', $payload, ['X-Signature' => $validSignature])
            ->assertOk()
            ->assertJsonPath('result.status', 'already_processed');

        $this->assertEquals(39720.00, (float) $merchant->fresh()->available_balance);
        $this->assertCount(1, QrisWebhookLog::where('provider', 'mock')->where('event_id', 'EVT-QRIS-1001')->get());
    }

    public function test_static_qris_payment_and_bank_settlement_withdrawal(): void
    {
        $merchant = $this->createActiveMerchant();

        // Incoming Static QRIS payment via signed webhook (scan meja tanpa Order POS)
        $payload = [
            'event_id' => 'EVT-STATIC-2001',
            'provider' => 'mock',
            'nmid' => $merchant->nmid,
            'amount' => 100000,
            'status' => 'paid',
            'issuer_name' => 'DANA',
        ];
        $secret = config('services.qris.webhook_secret', 'pos_default_secret_token_123');
        $sig = hash_hmac('sha256', json_encode($payload), $secret);

        $this->postJson('/api/v1/qris/webhook', $payload, ['X-Signature' => $sig])
            ->assertOk()
            ->assertJsonPath('result.qris_status', 'paid');

        // 100,000 - 0.7% (700) = 99,300 available_balance
        $merchant->refresh();
        $this->assertEquals(99300.00, (float) $merchant->available_balance);
        $this->assertDatabaseHas('qris_transactions', [
            'store_qris_merchant_id' => $merchant->id,
            'qris_type' => 'static',
            'order_id' => null,
            'issuer_name' => 'DANA',
            'net_amount' => 99300.00,
        ]);

        // Attempt over-withdrawal fails
        $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->post('/qris/settlements', [
                'store_id' => $this->store->id,
                'amount' => 150000,
            ])
            ->assertSessionHasErrors('error');

        // Valid withdrawal settles and updates ledger balances atomically
        $this->actingAs($this->owner)
            ->withSession(['active_store_id' => $this->store->id])
            ->post('/qris/settlements', [
                'store_id' => $this->store->id,
                'amount' => 50000,
                'notes' => 'Tarik harian',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $merchant->refresh();
        $this->assertEquals(49300.00, (float) $merchant->available_balance);
        $this->assertEquals(0.00, (float) $merchant->pending_balance);
        $this->assertEquals(50000.00, (float) $merchant->total_settled);
        $this->assertDatabaseHas('store_settlements', [
            'store_qris_merchant_id' => $merchant->id,
            'amount' => 50000.00,
            'status' => 'completed',
        ]);
    }

    private function createActiveMerchant(): StoreQrisMerchant
    {
        $generator = app(EmvQrisGenerator::class);
        $nmid = 'ID1026999888777';
        $subId = 'SUB-WMJ-01';

        return StoreQrisMerchant::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'merchant_name' => 'WARUNG MAJU JAYA',
            'merchant_city' => 'JAKARTA',
            'postal_code' => '12345',
            'nmid' => $nmid,
            'sub_merchant_id' => $subId,
            'gateway_provider' => 'mock',
            'static_qris_payload' => $generator->generate('WARUNG MAJU JAYA', 'JAKARTA', $nmid, $subId),
            'mdr_rate' => 0.70,
            'owner_name' => 'Budi Santoso',
            'owner_nik' => '3174012345678901',
            'business_type' => 'usaha_kecil',
            'bank_code' => 'BCA',
            'bank_name' => 'Bank Central Asia',
            'bank_account_number' => '1234567890',
            'bank_account_holder' => 'BUDI SANTOSO',
            'available_balance' => 0,
            'pending_balance' => 0,
            'total_settled' => 0,
            'status' => 'active',
            'submitted_by' => $this->owner->id,
            'verified_by' => $this->superAdmin->id,
            'submitted_at' => now(),
            'verified_at' => now(),
        ]);
    }
}
