<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function dropForeignIfExists(string $table, string $column): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $dbName = DB::getDatabaseName();
        $fk = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $dbName)
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->value('CONSTRAINT_NAME');

        if ($fk) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$fk}`");
        }
    }

    public function up(): void
    {
        // 1. Seed Phase 5 P2P System Chart of Accounts idempotently
        if (Schema::hasTable('chart_of_accounts')) {
            $now = now();
            $p2pAccounts = [
                [
                    'account_code' => '1150',
                    'account_name' => 'Supplier Advances / Prepayments',
                    'account_type' => 'asset',
                    'parent_id' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Cash deposits and prepayments made to vendors prior to Goods Receipt / Supplier Invoice billing.',
                ],
                [
                    'account_code' => '1155',
                    'account_name' => 'Vendor Receivables & Debit Claims',
                    'account_type' => 'asset',
                    'parent_id' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Supplier debit notes, post-payment return credits, and damage claims receivable from vendors.',
                ],
                [
                    'account_code' => '2015',
                    'account_name' => 'Goods Received Not Invoiced (GRNI)',
                    'account_type' => 'liability',
                    'parent_id' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Accrued procurement liability for received GRN inventory awaiting Supplier Invoice matching.',
                ],
                [
                    'account_code' => '5040',
                    'account_name' => 'Purchase Price & Procurement Variance',
                    'account_type' => 'cogs',
                    'parent_id' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Price variance between GRN PO cost and Supplier Invoice, post-receipt vendor allowances, and FIFO return cost deltas.',
                ],
                [
                    'account_code' => '5045',
                    'account_name' => 'Freight-In & Procurement Landed Cost',
                    'account_type' => 'cogs',
                    'parent_id' => null,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Inbound supplier shipping, freight, and procurement landed charges recognized on vendor bills.',
                ],
            ];

            foreach ($p2pAccounts as $acc) {
                $exists = DB::table('chart_of_accounts')->where('account_code', $acc['account_code'])->exists();
                if (!$exists) {
                    DB::table('chart_of_accounts')->insert(array_merge($acc, [
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                }
            }
        }

        // 2. Harden Vendors: SoftDeletes + created_by_user_id
        if (Schema::hasTable('vendors')) {
            Schema::table('vendors', function (Blueprint $table) {
                if (!Schema::hasColumn('vendors', 'created_by_user_id')) {
                    $table->foreignId('created_by_user_id')
                        ->nullable()
                        ->after('status')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('vendors', 'deleted_at')) {
                    $table->softDeletes();
                    $table->index('deleted_at');
                }
            });
        }

        // 3. Default VendorProduct currency to BDT
        if (Schema::hasTable('vendor_products') && DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE vendor_products MODIFY COLUMN currency VARCHAR(10) NOT NULL DEFAULT 'BDT'");
        }

        // 4. Harden Purchase Orders: restrictive deletion + short_closed status
        if (Schema::hasTable('purchase_orders')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE purchase_orders MODIFY COLUMN status ENUM('draft', 'submitted', 'approved', 'partially_received', 'received', 'short_closed', 'cancelled') NOT NULL DEFAULT 'draft'");
            }

            Schema::table('purchase_orders', function (Blueprint $table) {
                if (!Schema::hasColumn('purchase_orders', 'short_closed_at')) {
                    $table->timestamp('short_closed_at')->nullable()->after('cancelled_at');
                }
                if (!Schema::hasColumn('purchase_orders', 'short_closed_by_user_id')) {
                    $table->foreignId('short_closed_by_user_id')
                        ->nullable()
                        ->after('short_closed_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('purchase_orders', 'short_close_reason')) {
                    $table->string('short_close_reason', 500)->nullable()->after('short_closed_by_user_id');
                }
            });

            $this->dropForeignIfExists('purchase_orders', 'vendor_id');
            $this->dropForeignIfExists('purchase_orders', 'created_by_user_id');
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->foreign('vendor_id')->references('id')->on('vendors')->restrictOnDelete();
                $table->foreign('created_by_user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }

        // 5. Harden Goods Receipts: restrictive deletion + lifecycle status & reversal columns
        if (Schema::hasTable('goods_receipts')) {
            Schema::table('goods_receipts', function (Blueprint $table) {
                if (!Schema::hasColumn('goods_receipts', 'status')) {
                    $table->enum('status', ['posted', 'reversed'])->default('posted')->after('received_date')->index();
                }
                if (!Schema::hasColumn('goods_receipts', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable()->after('notes');
                }
                if (!Schema::hasColumn('goods_receipts', 'reversed_by_user_id')) {
                    $table->foreignId('reversed_by_user_id')
                        ->nullable()
                        ->after('reversed_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('goods_receipts', 'reversal_reason')) {
                    $table->string('reversal_reason', 500)->nullable()->after('reversed_by_user_id');
                }
                if (!Schema::hasColumn('goods_receipts', 'reversal_journal_entry_id')) {
                    $table->foreignId('reversal_journal_entry_id')
                        ->nullable()
                        ->after('reversal_reason')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
            });

            $this->dropForeignIfExists('goods_receipts', 'purchase_order_id');
            $this->dropForeignIfExists('goods_receipts', 'vendor_id');
            $this->dropForeignIfExists('goods_receipts', 'received_by_user_id');
            Schema::table('goods_receipts', function (Blueprint $table) {
                $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->restrictOnDelete();
                $table->foreign('vendor_id')->references('id')->on('vendors')->restrictOnDelete();
                $table->foreign('received_by_user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }

        // 6. Harden Goods Receipt Items: restrictive deletion + quantity_returned / quantity_billed
        if (Schema::hasTable('goods_receipt_items')) {
            Schema::table('goods_receipt_items', function (Blueprint $table) {
                if (!Schema::hasColumn('goods_receipt_items', 'quantity_returned')) {
                    $table->unsignedInteger('quantity_returned')->default(0)->after('quantity_rejected');
                }
                if (!Schema::hasColumn('goods_receipt_items', 'quantity_billed')) {
                    $table->unsignedInteger('quantity_billed')->default(0)->after('quantity_returned');
                }
            });

            $this->dropForeignIfExists('goods_receipt_items', 'purchase_order_item_id');
            $this->dropForeignIfExists('goods_receipt_items', 'product_id');
            Schema::table('goods_receipt_items', function (Blueprint $table) {
                $table->foreign('purchase_order_item_id')->references('id')->on('purchase_order_items')->restrictOnDelete();
                $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            });
        }

        // 7. Harden Supplier Payments: restrictive deletion instead of vendor cascade
        if (Schema::hasTable('supplier_payments')) {
            $this->dropForeignIfExists('supplier_payments', 'vendor_id');
            $this->dropForeignIfExists('supplier_payments', 'purchase_order_id');
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->foreign('vendor_id')->references('id')->on('vendors')->restrictOnDelete();
                $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->restrictOnDelete();
            });
        }

        // 8. Extend Inventory Movements enum safely for Phase 5 GRN Reversals & Purchase Returns
        if (Schema::hasTable('inventory_movements') && DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE inventory_movements MODIFY COLUMN movement_type ENUM(
                    'purchase_received',
                    'pos_sale',
                    'online_sale',
                    'customer_return',
                    'refund_restock',
                    'damage_writeoff',
                    'manual_adjustment',
                    'opening_balance',
                    'purchase_return',
                    'grn_reversal'
                ) NOT NULL"
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_movements') && DB::getDriverName() === 'mysql') {
            $hasPhase5Types = DB::table('inventory_movements')
                ->whereIn('movement_type', ['purchase_return', 'grn_reversal'])
                ->exists();
            if (!$hasPhase5Types) {
                DB::statement(
                    "ALTER TABLE inventory_movements MODIFY COLUMN movement_type ENUM(
                        'purchase_received',
                        'pos_sale',
                        'online_sale',
                        'customer_return',
                        'refund_restock',
                        'damage_writeoff',
                        'manual_adjustment',
                        'opening_balance'
                    ) NOT NULL"
                );
            }
        }

        if (Schema::hasTable('supplier_payments')) {
            $this->dropForeignIfExists('supplier_payments', 'vendor_id');
            $this->dropForeignIfExists('supplier_payments', 'purchase_order_id');
            Schema::table('supplier_payments', function (Blueprint $table) {
                $table->foreign('vendor_id')->references('id')->on('vendors')->cascadeOnDelete();
                $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->nullOnDelete();
            });
        }

        if (Schema::hasTable('goods_receipt_items')) {
            $this->dropForeignIfExists('goods_receipt_items', 'purchase_order_item_id');
            $this->dropForeignIfExists('goods_receipt_items', 'product_id');
            Schema::table('goods_receipt_items', function (Blueprint $table) {
                $table->foreign('purchase_order_item_id')->references('id')->on('purchase_order_items')->cascadeOnDelete();
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
                $cols = array_values(array_filter([
                    Schema::hasColumn('goods_receipt_items', 'quantity_returned') ? 'quantity_returned' : null,
                    Schema::hasColumn('goods_receipt_items', 'quantity_billed') ? 'quantity_billed' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('goods_receipts')) {
            $this->dropForeignIfExists('goods_receipts', 'purchase_order_id');
            $this->dropForeignIfExists('goods_receipts', 'vendor_id');
            $this->dropForeignIfExists('goods_receipts', 'received_by_user_id');
            $this->dropForeignIfExists('goods_receipts', 'reversed_by_user_id');
            $this->dropForeignIfExists('goods_receipts', 'reversal_journal_entry_id');
            Schema::table('goods_receipts', function (Blueprint $table) {
                $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->cascadeOnDelete();
                $table->foreign('vendor_id')->references('id')->on('vendors')->cascadeOnDelete();
                $table->foreign('received_by_user_id')->references('id')->on('users')->cascadeOnDelete();
                $cols = array_values(array_filter([
                    Schema::hasColumn('goods_receipts', 'status') ? 'status' : null,
                    Schema::hasColumn('goods_receipts', 'reversed_at') ? 'reversed_at' : null,
                    Schema::hasColumn('goods_receipts', 'reversed_by_user_id') ? 'reversed_by_user_id' : null,
                    Schema::hasColumn('goods_receipts', 'reversal_reason') ? 'reversal_reason' : null,
                    Schema::hasColumn('goods_receipts', 'reversal_journal_entry_id') ? 'reversal_journal_entry_id' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            $this->dropForeignIfExists('purchase_orders', 'vendor_id');
            $this->dropForeignIfExists('purchase_orders', 'created_by_user_id');
            $this->dropForeignIfExists('purchase_orders', 'short_closed_by_user_id');
            Schema::table('purchase_orders', function (Blueprint $table) {
                $table->foreign('vendor_id')->references('id')->on('vendors')->cascadeOnDelete();
                $table->foreign('created_by_user_id')->references('id')->on('users')->cascadeOnDelete();
                $cols = array_values(array_filter([
                    Schema::hasColumn('purchase_orders', 'short_closed_at') ? 'short_closed_at' : null,
                    Schema::hasColumn('purchase_orders', 'short_closed_by_user_id') ? 'short_closed_by_user_id' : null,
                    Schema::hasColumn('purchase_orders', 'short_close_reason') ? 'short_close_reason' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });

            if (DB::getDriverName() === 'mysql' && !DB::table('purchase_orders')->where('status', 'short_closed')->exists()) {
                DB::statement("ALTER TABLE purchase_orders MODIFY COLUMN status ENUM('draft', 'submitted', 'approved', 'partially_received', 'received', 'cancelled') NOT NULL DEFAULT 'draft'");
            }
        }

        if (Schema::hasTable('vendor_products') && DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE vendor_products MODIFY COLUMN currency VARCHAR(10) NOT NULL DEFAULT 'USD'");
        }

        if (Schema::hasTable('vendors')) {
            $this->dropForeignIfExists('vendors', 'created_by_user_id');
            Schema::table('vendors', function (Blueprint $table) {
                if (Schema::hasColumn('vendors', 'created_by_user_id')) {
                    $table->dropColumn('created_by_user_id');
                }
                if (Schema::hasColumn('vendors', 'deleted_at')) {
                    $table->dropSoftDeletes();
                }
            });
        }

        if (Schema::hasTable('chart_of_accounts')) {
            DB::table('chart_of_accounts')
                ->whereIn('account_code', ['1150', '1155', '2015', '5040', '5045'])
                ->delete();
        }
    }
};
