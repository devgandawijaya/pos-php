<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Store QRIS Merchants (1 Store = 1 QRIS Merchant enforced by unique store_id)
        Schema::create('store_qris_merchants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->cascadeOnDelete()->unique();
            $table->string('merchant_name', 25);
            $table->string('merchant_city', 15)->default('JAKARTA');
            $table->string('postal_code', 10)->nullable();
            $table->string('nmid', 50)->nullable()->unique();
            $table->string('sub_merchant_id', 100)->nullable();
            $table->string('gateway_provider', 30)->default('mock');
            $table->text('static_qris_payload')->nullable();
            $table->decimal('mdr_rate', 5, 2)->default(0.70);

            // KYC Data
            $table->string('owner_name', 150);
            $table->string('owner_nik', 20);
            $table->string('business_type', 50)->default('usaha_kecil');
            $table->string('ktp_image_path', 255)->nullable();
            $table->string('store_photo_path', 255)->nullable();

            // Settlement Bank Account
            $table->string('bank_code', 30)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('bank_account_number', 50)->nullable();
            $table->string('bank_account_holder', 150)->nullable();

            // Financial Ledger Balances
            $table->decimal('available_balance', 15, 2)->default(0);
            $table->decimal('pending_balance', 15, 2)->default(0);
            $table->decimal('total_settled', 15, 2)->default(0);

            // Verification Status
            $table->string('status', 30)->default('pending_verification'); // pending_verification, active, rejected, suspended
            $table->text('rejection_reason')->nullable();
            $table->foreignUuid('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        // 2. QRIS Transactions (Dynamic POS & Static Table/Counter QR)
        Schema::create('qris_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUuid('store_qris_merchant_id')->constrained('store_qris_merchants')->cascadeOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('reference_id', 100)->unique();
            $table->string('gateway_transaction_id', 100)->nullable()->index();
            $table->string('qris_type', 20)->default('dynamic'); // dynamic, static
            $table->text('qr_payload')->nullable();
            $table->decimal('gross_amount', 15, 2);
            $table->decimal('mdr_rate', 5, 2)->default(0.70);
            $table->decimal('mdr_fee', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2);
            $table->string('issuer_name', 60)->nullable();
            $table->string('customer_pan', 50)->nullable();
            $table->string('rrn', 50)->nullable();
            $table->string('status', 30)->default('pending'); // pending, paid, expired, failed, refunded
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'store_id', 'status']);
            $table->index(['tenant_id', 'store_id', 'created_at']);
        });

        // 3. Store Settlements (Withdrawals to Merchant Bank Account)
        Schema::create('store_settlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUuid('store_qris_merchant_id')->constrained('store_qris_merchants')->cascadeOnDelete();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('settlement_number', 60)->unique();
            $table->decimal('amount', 15, 2);
            $table->decimal('transfer_fee', 15, 2)->default(0);
            $table->decimal('net_disbursed', 15, 2);
            $table->string('bank_code', 30);
            $table->string('bank_name', 100);
            $table->string('bank_account_number', 50);
            $table->string('bank_account_holder', 150);
            $table->string('status', 30)->default('pending'); // pending, processing, completed, failed
            $table->string('external_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'store_id', 'status']);
        });

        // 4. QRIS Webhook Logs (Audit Trail & Idempotency Guard)
        Schema::create('qris_webhook_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignUuid('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->foreignUuid('qris_transaction_id')->nullable()->constrained('qris_transactions')->nullOnDelete();
            $table->string('provider', 40)->default('mock');
            $table->string('event_id', 120);
            $table->string('reference_id', 100)->nullable()->index();
            $table->string('event_type', 60)->default('qris.payment');
            $table->string('signature', 255)->nullable();
            $table->jsonb('payload');
            $table->string('status', 30)->default('processed'); // processed, ignored_duplicate, rejected_signature, failed
            $table->text('error_message')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
            $table->index(['tenant_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('qris_webhook_logs');
        Schema::dropIfExists('store_settlements');
        Schema::dropIfExists('qris_transactions');
        Schema::dropIfExists('store_qris_merchants');
    }
};
