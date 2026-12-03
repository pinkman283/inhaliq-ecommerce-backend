<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('goods_receipt_items')) {
            Schema::table('goods_receipt_items', function (Blueprint $table) {
                if (!Schema::hasColumn('goods_receipt_items', 'quantity_returned_billed')) {
                    $table->unsignedInteger('quantity_returned_billed')->default(0)->after('quantity_returned');
                }
            });
        }

        if (Schema::hasTable('supplier_invoices')) {
            Schema::table('supplier_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('supplier_invoices', 'debit_adjustment_amount')) {
                    $table->decimal('debit_adjustment_amount', 14, 2)->default(0.00)->after('credited_amount');
                }
            });
        }

        if (!Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $table) {
                $table->id();
                $table->string('return_number', 50)->unique();
                $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
                $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
                $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices')->restrictOnDelete();
                $table->enum('status', ['draft', 'approved', 'dispatched', 'settled', 'reversed', 'cancelled'])->default('draft')->index();
                $table->date('return_date')->index();
                $table->enum('reason_category', ['damaged', 'rejected', 'wrong_item', 'warranty', 'overstock', 'other'])->default('damaged');
                $table->string('reason', 500);
                $table->string('external_reference', 100)->nullable();
                $table->string('active_reference_key', 160)->nullable()->unique();
                $table->boolean('allow_fungible_fifo_fallback')->default(false);
                $table->decimal('total_inventory_cost', 14, 2)->default(0.00);
                $table->decimal('total_vendor_credit', 14, 2)->default(0.00);
                $table->decimal('variance_amount', 14, 2)->default(0.00);
                $table->enum('settlement_target', ['grni_reduction', 'ap_reduction', 'vendor_claim'])->nullable();
                $table->decimal('credited_ap_amount', 14, 2)->default(0.00);
                $table->decimal('unsettled_claim_amount', 14, 2)->default(0.00);
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('dispatched_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('dispatched_at')->nullable();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 500)->nullable();
                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 500)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['vendor_id', 'status'], 'pr_vendor_status_idx');
                $table->index(['goods_receipt_id', 'status'], 'pr_grn_status_idx');
                $table->index(['supplier_invoice_id', 'status'], 'pr_bill_status_idx');
            });
        }

        if (!Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
                $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items')->restrictOnDelete();
                $table->foreignId('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->restrictOnDelete();
                $table->foreignId('inventory_cost_layer_id')->nullable()->constrained('inventory_cost_layers')->restrictOnDelete();
                $table->json('layer_consumptions')->nullable();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
                $table->unsignedInteger('quantity');
                $table->decimal('layer_unit_cost', 12, 2)->default(0.00);
                $table->decimal('credit_unit_cost', 12, 2);
                $table->decimal('inventory_cost_total', 14, 2)->default(0.00);
                $table->decimal('line_total', 14, 2);
                $table->decimal('variance_amount', 14, 2)->default(0.00);
                $table->timestamps();

                $table->index(['goods_receipt_item_id'], 'pri_grn_item_idx');
            });
        }

        if (!Schema::hasTable('supplier_adjustments')) {
            Schema::create('supplier_adjustments', function (Blueprint $table) {
                $table->id();
                $table->string('adjustment_number', 50)->unique();
                $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
                $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices')->restrictOnDelete();
                $table->foreignId('purchase_return_id')->nullable()->constrained('purchase_returns')->restrictOnDelete();
                $table->foreignId('related_supplier_payment_id')->nullable()->constrained('supplier_payments')->restrictOnDelete();
                $table->foreignId('related_adjustment_id')->nullable()->constrained('supplier_adjustments')->restrictOnDelete();
                $table->enum('adjustment_type', ['debit_note', 'credit_note', 'refund_receipt', 'claim_offset'])->index();
                $table->enum('category', [
                    'short_shipment',
                    'damaged_claim',
                    'rejected_goods_claim',
                    'price_allowance',
                    'post_receipt_discount',
                    'invoice_correction_down',
                    'invoice_correction_up',
                    'freight_surcharge',
                    'return_settlement',
                    'advance_refund',
                    'claim_settlement',
                ]);
                $table->enum('status', ['draft', 'pending_approval', 'posted', 'reversed', 'cancelled'])->default('draft')->index();
                $table->date('adjustment_date')->index();
                $table->decimal('amount', 14, 2);
                $table->decimal('credited_ap_amount', 14, 2)->default(0.00);
                $table->decimal('unsettled_claim_amount', 14, 2)->default(0.00);
                $table->string('settlement_account_code', 20)->nullable();
                $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->string('payment_method', 50)->nullable();
                $table->string('reference_number', 100)->nullable();
                $table->string('active_reference_key', 160)->nullable()->unique();
                $table->string('reason', 500);
                $table->text('notes')->nullable();
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 500)->nullable();
                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 500)->nullable();
                $table->timestamps();

                $table->index(['vendor_id', 'status'], 'sa_vendor_status_idx');
                $table->index(['adjustment_type', 'status', 'adjustment_date'], 'sa_type_status_date_idx');
                $table->index(['supplier_invoice_id', 'status'], 'sa_bill_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_adjustments');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');

        if (Schema::hasTable('supplier_invoices') && Schema::hasColumn('supplier_invoices', 'debit_adjustment_amount')) {
            Schema::table('supplier_invoices', function (Blueprint $table) {
                $table->dropColumn('debit_adjustment_amount');
            });
        }

        if (Schema::hasTable('goods_receipt_items') && Schema::hasColumn('goods_receipt_items', 'quantity_returned_billed')) {
            Schema::table('goods_receipt_items', function (Blueprint $table) {
                $table->dropColumn('quantity_returned_billed');
            });
        }
    }
};
