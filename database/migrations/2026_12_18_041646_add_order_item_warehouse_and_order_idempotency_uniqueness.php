<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $hasDuplicateIdempotencyKeys = DB::table('orders')
            ->whereNotNull('idempotency_key')
            ->selectRaw('1')
            ->groupBy('tenant_id', 'idempotency_key')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateIdempotencyKeys) {
            throw new RuntimeException(
                'Cannot enforce unique order idempotency keys while duplicate tenant/key pairs exist. Resolve them before migrating.'
            );
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignUuid('warehouse_id')
                ->nullable()
                ->after('order_id')
                ->constrained('warehouses')
                ->nullOnDelete();
            $table->decimal('stock_reserved_quantity', 12, 2)
                ->default(0)
                ->after('warehouse_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_tenant_id_idempotency_key_index');
            $table->unique(
                ['tenant_id', 'idempotency_key'],
                'orders_tenant_id_idempotency_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_tenant_id_idempotency_unique');
            $table->index(['tenant_id', 'idempotency_key']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('stock_reserved_quantity');
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
