<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supplier_invoices')) {
            Schema::create('supplier_invoices', function (Blueprint $table) {
                $table->id();
                $table->string('invoice_number', 64)->unique(); // BILL-YYYY-NNNNNN
                $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();

                $table->string('vendor_invoice_number', 100);
                // Normalized "{vendor_id}:{UPPER_TRIM_REF}" when active; null when cancelled/reversed
                $table->string('active_duplicate_key', 160)->nullable()->unique();

                $table->enum('bill_type', ['grn_matched', 'freight_only', 'direct_service'])
                    ->default('grn_matched');
                $table->enum('status', [
                    'draft',
                    'pending_approval',
                    'posted',
                    'partially_paid',
                    'paid',
                    'reversed',
                    'cancelled',
                ])->default('draft')->index();
                $table->enum('match_status', [
                    'unmatched',
                    'matched',
                    'matched_within_tolerance',
                    'variance_pending_approval',
                    'variance_approved',
                ])->default('matched');

                $table->date('invoice_date')->index();
                $table->date('due_date')->index();
                $table->date('received_date')->nullable();
                $table->string('payment_terms_snapshot', 50)->default('net_30');

                $table->decimal('subtotal', 14, 2)->default(0.00);
                $table->decimal('shipping_amount', 14, 2)->default(0.00);
                $table->decimal('other_charges', 14, 2)->default(0.00);
                $table->decimal('matched_grni_amount', 14, 2)->default(0.00);
                $table->decimal('variance_amount', 14, 2)->default(0.00);
                $table->decimal('total_amount', 14, 2)->default(0.00);

                // Populated by future Stage 5.3/5.4 lifecycles; stored cleanly from day one
                $table->decimal('paid_amount', 14, 2)->default(0.00);
                $table->decimal('credited_amount', 14, 2)->default(0.00);

                $table->boolean('variance_exceeds_tolerance')->default(false);
                $table->json('discrepancy_summary')->nullable();

                $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->nullOnDelete();

                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('posted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable()->index();

                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 500)->nullable();

                $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancellation_reason', 500)->nullable();

                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['vendor_id', 'status'], 'supplier_invoices_vendor_status_idx');
                $table->index(['due_date', 'status'], 'supplier_invoices_due_status_idx');
                $table->index('vendor_invoice_number', 'supplier_invoices_vendor_ref_idx');
            });
        }

        if (!Schema::hasTable('supplier_invoice_items')) {
            Schema::create('supplier_invoice_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
                $table->foreignId('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->restrictOnDelete();
                $table->foreignId('goods_receipt_id')->nullable()->constrained('goods_receipts')->restrictOnDelete();
                $table->foreignId('goods_receipt_item_id')->nullable()->constrained('goods_receipt_items')->restrictOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
                $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
                $table->foreignId('expense_coa_id')->nullable()->constrained('chart_of_accounts')->restrictOnDelete();

                $table->string('description', 255);
                $table->string('sku', 100)->nullable();
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_cost', 12, 2)->default(0.00);
                $table->decimal('po_unit_cost_snapshot', 12, 2)->nullable();
                $table->decimal('grn_unit_cost_snapshot', 12, 2)->nullable();
                $table->decimal('matched_grni_amount', 14, 2)->default(0.00);
                $table->decimal('variance_amount', 14, 2)->default(0.00);
                $table->decimal('line_total', 14, 2)->default(0.00);
                $table->timestamps();

                $table->index('goods_receipt_item_id', 'supplier_invoice_items_grn_item_idx');
                $table->index('purchase_order_item_id', 'supplier_invoice_items_po_item_idx');
                $table->index('goods_receipt_id', 'supplier_invoice_items_grn_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoices');
    }
};
