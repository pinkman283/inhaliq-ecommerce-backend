<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'non_cash_credited_amount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('non_cash_credited_amount', 12, 2)->default(0.00)->after('amount_refunded');
            });
        }

        if (!Schema::hasTable('refund_adjustments')) {
            Schema::create('refund_adjustments', function (Blueprint $table) {
                $table->id();
                $table->string('adjustment_number', 32)->unique();
                $table->enum('status', ['draft', 'pending_approval', 'issued', 'reversed', 'cancelled'])
                    ->default('draft')
                    ->index();
                $table->enum('category', [
                    'return_refund',
                    'direct_refund',
                    'price_adjustment',
                    'shipping_adjustment',
                    'store_credit_conversion',
                    'receivable_adjustment',
                ])->index();
                $table->enum('settlement_channel', [
                    'cash',
                    'bank_transfer',
                    'bkash',
                    'nagad',
                    'rocket',
                    'store_credit',
                    'receivable_credit',
                ]);

                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->nullOnDelete();
                $table->foreignId('order_return_id')->nullable()->constrained('order_returns')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('users')->nullOnDelete();

                $table->foreignId('order_payment_id')->nullable()->unique()->constrained('order_payments')->nullOnDelete();
                $table->foreignId('store_credit_transaction_id')->nullable()->unique()->constrained('store_credit_transactions')->nullOnDelete();
                $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->nullOnDelete();

                $table->string('order_number_snapshot', 64);
                $table->string('invoice_number_snapshot', 64)->nullable();
                $table->decimal('order_total_snapshot', 12, 2)->default(0.00);
                $table->decimal('eligible_balance_snapshot', 12, 2)->default(0.00);
                $table->decimal('adjustment_amount', 12, 2);
                $table->string('currency', 10)->default('BDT');
                $table->boolean('inventory_restocked')->default(false);

                $table->string('reason', 255);
                $table->text('internal_notes')->nullable();

                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at')->nullable()->index();

                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 500)->nullable();

                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 500)->nullable();

                $table->timestamps();

                $table->index(['order_id', 'status'], 'refund_adj_order_status_idx');
            });
        }

        if (!Schema::hasTable('refund_adjustment_items')) {
            Schema::create('refund_adjustment_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('refund_adjustment_id')->constrained('refund_adjustments')->cascadeOnDelete();
                $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
                $table->foreignId('order_return_item_id')->nullable()->constrained('order_return_items')->nullOnDelete();
                $table->string('product_name_snapshot', 255);
                $table->unsignedInteger('quantity')->default(0);
                $table->decimal('amount', 12, 2);
                $table->string('memo', 255)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_adjustment_items');
        Schema::dropIfExists('refund_adjustments');

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'non_cash_credited_amount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('non_cash_credited_amount');
            });
        }
    }
};
