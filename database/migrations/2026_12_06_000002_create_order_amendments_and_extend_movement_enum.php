<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_amendments')) {
            Schema::create('order_amendments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->string('amendment_number', 40)->unique();
                $table->string('idempotency_key', 120)->nullable()->unique();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('order_number_snapshot', 64)->index();
                $table->string('reason', 500);
                $table->text('internal_notes')->nullable();
                $table->string('repricing_mode', 32)->default('preserve_discount');
                $table->string('shipping_mode', 32)->default('preserve');

                $table->decimal('subtotal_delta', 12, 2)->default(0.00);
                $table->decimal('discount_delta', 12, 2)->default(0.00);
                $table->decimal('shipping_delta', 12, 2)->default(0.00);
                $table->decimal('tax_delta', 12, 2)->default(0.00);
                $table->decimal('store_credit_delta', 12, 2)->default(0.00);
                $table->decimal('total_delta', 12, 2)->default(0.00);
                $table->decimal('cogs_delta', 12, 2)->default(0.00);

                $table->json('before_snapshot');
                $table->json('after_snapshot');
                $table->json('item_diffs');

                $table->foreignId('previous_invoice_id')->nullable()->constrained('sales_invoices')->nullOnDelete();
                $table->foreignId('new_invoice_id')->nullable()->constrained('sales_invoices')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['order_id', 'created_at'], 'order_amendments_order_created_idx');
                $table->foreign('order_id', 'order_amendments_order_id_foreign')
                    ->references('id')
                    ->on('orders')
                    ->restrictOnDelete();
            });
        }

        if (Schema::hasTable('inventory_movements') && DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE `inventory_movements`
                MODIFY COLUMN `movement_type` ENUM(
                    'purchase_received',
                    'pos_sale',
                    'online_sale',
                    'customer_return',
                    'refund_restock',
                    'damage_writeoff',
                    'manual_adjustment',
                    'opening_balance',
                    'purchase_return',
                    'grn_reversal',
                    'stocktake_gain',
                    'stocktake_loss',
                    'stocktake_reversal',
                    'amendment_consume',
                    'amendment_release'
                ) NOT NULL
            SQL);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_movements') && DB::getDriverName() === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE `inventory_movements`
                MODIFY COLUMN `movement_type` ENUM(
                    'purchase_received',
                    'pos_sale',
                    'online_sale',
                    'customer_return',
                    'refund_restock',
                    'damage_writeoff',
                    'manual_adjustment',
                    'opening_balance',
                    'purchase_return',
                    'grn_reversal',
                    'stocktake_gain',
                    'stocktake_loss',
                    'stocktake_reversal'
                ) NOT NULL
            SQL);
        }

        Schema::dropIfExists('order_amendments');
    }
};
