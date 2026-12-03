<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Ensure core inventory & shrinkage COAs exist idempotently
        if (Schema::hasTable('chart_of_accounts')) {
            foreach ([
                '1200' => [
                    'account_name' => 'Merchandise Inventory',
                    'account_type' => 'asset',
                    'is_system' => true,
                    'description' => 'FIFO Inventory Asset balance.',
                ],
                '5030' => [
                    'account_name' => 'Inventory Shrinkage & Loss',
                    'account_type' => 'cogs',
                    'is_system' => true,
                    'description' => 'Physical count variances, shrinkage, spoilage, and inventory write-offs.',
                ],
            ] as $code => $meta) {
                if (!DB::table('chart_of_accounts')->where('account_code', $code)->exists()) {
                    DB::table('chart_of_accounts')->insert([
                        'account_code' => $code,
                        'account_name' => $meta['account_name'],
                        'account_type' => $meta['account_type'],
                        'is_system' => $meta['is_system'],
                        'is_active' => true,
                        'description' => $meta['description'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        // 2. Add journal_entry_id audit link & stocktake movement_type enum values cleanly
        if (Schema::hasTable('inventory_movements')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE inventory_movements MODIFY COLUMN movement_type ENUM('purchase_received','pos_sale','online_sale','customer_return','refund_restock','damage_writeoff','manual_adjustment','opening_balance','purchase_return','grn_reversal','stocktake_gain','stocktake_loss','stocktake_reversal') NOT NULL");
            }

            $hasIdx = Schema::hasIndex('inventory_movements', 'inv_mov_je_idx');
            Schema::table('inventory_movements', function (Blueprint $table) use ($hasIdx) {
                if (!Schema::hasColumn('inventory_movements', 'journal_entry_id')) {
                    $table->foreignId('journal_entry_id')
                        ->nullable()
                        ->after('reference_id')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!$hasIdx) {
                    $table->index('journal_entry_id', 'inv_mov_je_idx');
                }
            });
        }

        // 3. Controlled Stocktake Header table
        if (!Schema::hasTable('stocktakes')) {
            Schema::create('stocktakes', function (Blueprint $table) {
                $table->id();
                $table->string('stocktake_number', 60)->unique();
                $table->string('title', 150);
                $table->string('scope_type', 30)->default('all'); // all, category, selected
                $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
                $table->string('status', 30)->default('draft'); // draft, counting, in_review, approved, posted, reversed, cancelled
                $table->date('count_date');
                $table->date('posting_date')->nullable();
                $table->timestamp('snapshot_at')->nullable();
                $table->string('snapshot_version_hash', 64)->nullable();
                $table->foreignId('variance_coa_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();

                $table->integer('total_skus_counted')->default(0);
                $table->integer('total_system_qty')->default(0);
                $table->integer('total_counted_qty')->default(0);
                $table->integer('total_gain_qty')->default(0);
                $table->integer('total_loss_qty')->default(0);
                $table->decimal('total_gain_value', 14, 2)->default(0.00);
                $table->decimal('total_loss_value', 14, 2)->default(0.00);
                $table->decimal('net_variance_value', 14, 2)->default(0.00);
                $table->boolean('stale_detected')->default(false);

                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();

                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reverse_reason', 500)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['status', 'count_date'], 'stocktakes_status_date_idx');
            });
        }

        // 4. Stocktake Lines table
        if (!Schema::hasTable('stocktake_items')) {
            Schema::create('stocktake_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stocktake_id')->constrained('stocktakes')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();

                $table->integer('system_qty')->default(0);
                $table->integer('counted_qty')->nullable();
                $table->integer('variance_qty')->default(0);
                $table->decimal('unit_cost', 14, 4)->nullable();
                $table->decimal('variance_value', 14, 2)->default(0.00);

                $table->unsignedBigInteger('last_movement_id_snapshot')->nullable();
                $table->timestamp('product_updated_at_snapshot')->nullable();
                $table->boolean('is_stale')->default(false);
                $table->string('stale_reason', 255)->nullable();

                $table->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
                $table->foreignId('reversal_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->index(['stocktake_id', 'product_id', 'variant_id'], 'stocktake_items_sku_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_items');
        Schema::dropIfExists('stocktakes');

        if (Schema::hasTable('inventory_movements')) {
            $hasIdx = Schema::hasIndex('inventory_movements', 'inv_mov_je_idx');
            Schema::table('inventory_movements', function (Blueprint $table) use ($hasIdx) {
                if (Schema::hasColumn('inventory_movements', 'journal_entry_id')) {
                    $table->dropForeign(['journal_entry_id']);
                }
                if ($hasIdx) {
                    $table->dropIndex('inv_mov_je_idx');
                }
                if (Schema::hasColumn('inventory_movements', 'journal_entry_id')) {
                    $table->dropColumn('journal_entry_id');
                }
            });

            if (DB::getDriverName() === 'mysql') {
                DB::table('inventory_movements')
                    ->whereIn('movement_type', ['stocktake_gain', 'stocktake_loss', 'stocktake_reversal'])
                    ->update(['movement_type' => 'manual_adjustment']);
                DB::statement("ALTER TABLE inventory_movements MODIFY COLUMN movement_type ENUM('purchase_received','pos_sale','online_sale','customer_return','refund_restock','damage_writeoff','manual_adjustment','opening_balance','purchase_return','grn_reversal') NOT NULL");
            }
        }
    }
};
