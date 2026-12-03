<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_payments')) {
            $hasTypeStatusDateIdx = Schema::hasIndex('supplier_payments', 'sp_type_status_date_idx');
            $hasVendorStatusIdx = Schema::hasIndex('supplier_payments', 'sp_vendor_status_idx');
            $hasRefNumIdx = Schema::hasIndex('supplier_payments', 'sp_ref_num_idx');

            Schema::table('supplier_payments', function (Blueprint $table) use (
                $hasTypeStatusDateIdx,
                $hasVendorStatusIdx,
                $hasRefNumIdx
            ) {
                if (!Schema::hasColumn('supplier_payments', 'payment_type')) {
                    $table->enum('payment_type', ['bill_settlement', 'advance'])
                        ->default('bill_settlement')
                        ->after('payment_number')
                        ->index();
                }
                if (!Schema::hasColumn('supplier_payments', 'status')) {
                    $table->enum('status', ['draft', 'pending_approval', 'posted', 'reversed', 'cancelled'])
                        ->default('posted')
                        ->after('payment_type')
                        ->index();
                }
                if (!Schema::hasColumn('supplier_payments', 'applied_amount')) {
                    $table->decimal('applied_amount', 14, 2)->default(0.00)->after('amount');
                }
                if (!Schema::hasColumn('supplier_payments', 'refunded_amount')) {
                    $table->decimal('refunded_amount', 14, 2)->default(0.00)->after('applied_amount');
                }
                if (!Schema::hasColumn('supplier_payments', 'active_reference_key')) {
                    $table->string('active_reference_key', 160)->nullable()->unique()->after('reference_number');
                }
                if (!Schema::hasColumn('supplier_payments', 'requires_approval')) {
                    $table->boolean('requires_approval')->default(false)->after('notes');
                }
                if (!Schema::hasColumn('supplier_payments', 'journal_entry_id')) {
                    $table->foreignId('journal_entry_id')
                        ->nullable()
                        ->after('requires_approval')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'reversal_journal_entry_id')) {
                    $table->foreignId('reversal_journal_entry_id')
                        ->nullable()
                        ->after('journal_entry_id')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'approved_by_user_id')) {
                    $table->foreignId('approved_by_user_id')
                        ->nullable()
                        ->after('created_by_user_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by_user_id');
                }
                if (!Schema::hasColumn('supplier_payments', 'posted_by_user_id')) {
                    $table->foreignId('posted_by_user_id')
                        ->nullable()
                        ->after('approved_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'posted_at')) {
                    $table->timestamp('posted_at')->nullable()->after('posted_by_user_id');
                }
                if (!Schema::hasColumn('supplier_payments', 'reversed_by_user_id')) {
                    $table->foreignId('reversed_by_user_id')
                        ->nullable()
                        ->after('posted_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable()->after('reversed_by_user_id');
                }
                if (!Schema::hasColumn('supplier_payments', 'reversal_reason')) {
                    $table->string('reversal_reason', 500)->nullable()->after('reversed_at');
                }
                if (!Schema::hasColumn('supplier_payments', 'cancelled_by_user_id')) {
                    $table->foreignId('cancelled_by_user_id')
                        ->nullable()
                        ->after('reversal_reason')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('supplier_payments', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('cancelled_by_user_id');
                }
                if (!Schema::hasColumn('supplier_payments', 'cancellation_reason')) {
                    $table->string('cancellation_reason', 500)->nullable()->after('cancelled_at');
                }

                if (!$hasTypeStatusDateIdx) {
                    $table->index(['payment_type', 'status', 'payment_date'], 'sp_type_status_date_idx');
                }
                if (!$hasVendorStatusIdx) {
                    $table->index(['vendor_id', 'status'], 'sp_vendor_status_idx');
                }
                if (!$hasRefNumIdx) {
                    $table->index(['reference_number'], 'sp_ref_num_idx');
                }
            });
        }

        if (!Schema::hasTable('supplier_payment_allocations')) {
            Schema::create('supplier_payment_allocations', function (Blueprint $table) {
                $table->id();
                $table->string('allocation_number', 50)->unique();
                $table->foreignId('supplier_payment_id')->constrained('supplier_payments')->restrictOnDelete();
                $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->restrictOnDelete();
                $table->foreignId('vendor_id')->constrained('vendors')->restrictOnDelete();
                $table->enum('allocation_type', ['cash_settlement', 'advance_settlement'])->default('cash_settlement');
                $table->date('allocation_date')->index();
                $table->decimal('amount', 14, 2);
                $table->enum('status', ['draft', 'posted', 'reversed', 'cancelled'])->default('posted')->index();
                $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 500)->nullable();
                $table->timestamps();

                $table->index(['supplier_invoice_id', 'status'], 'spa_invoice_status_idx');
                $table->index(['supplier_payment_id', 'status'], 'spa_payment_status_idx');
                $table->index(['vendor_id', 'allocation_date'], 'spa_vendor_date_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_allocations');

        if (Schema::hasTable('supplier_payments')) {
            $hasTypeStatusDateIdx = Schema::hasIndex('supplier_payments', 'sp_type_status_date_idx');
            $hasVendorStatusIdx = Schema::hasIndex('supplier_payments', 'sp_vendor_status_idx');
            $hasRefNumIdx = Schema::hasIndex('supplier_payments', 'sp_ref_num_idx');

            // Ensure a standalone index on vendor_id covers the vendor FK before dropping sp_vendor_status_idx
            if ($hasVendorStatusIdx && !Schema::hasIndex('supplier_payments', ['vendor_id'])) {
                Schema::table('supplier_payments', function (Blueprint $table) {
                    $table->index('vendor_id', 'supplier_payments_vendor_id_foreign');
                });
            }

            Schema::table('supplier_payments', function (Blueprint $table) use (
                $hasTypeStatusDateIdx,
                $hasVendorStatusIdx,
                $hasRefNumIdx
            ) {
                if ($hasTypeStatusDateIdx) {
                    $table->dropIndex('sp_type_status_date_idx');
                }
                if ($hasVendorStatusIdx) {
                    $table->dropIndex('sp_vendor_status_idx');
                }
                if ($hasRefNumIdx) {
                    $table->dropIndex('sp_ref_num_idx');
                }

                foreach (['journal_entry_id', 'reversal_journal_entry_id', 'approved_by_user_id', 'posted_by_user_id', 'reversed_by_user_id', 'cancelled_by_user_id'] as $fkCol) {
                    if (Schema::hasColumn('supplier_payments', $fkCol)) {
                        $table->dropForeign([$fkCol]);
                    }
                }

                $cols = array_values(array_filter([
                    Schema::hasColumn('supplier_payments', 'payment_type') ? 'payment_type' : null,
                    Schema::hasColumn('supplier_payments', 'status') ? 'status' : null,
                    Schema::hasColumn('supplier_payments', 'applied_amount') ? 'applied_amount' : null,
                    Schema::hasColumn('supplier_payments', 'refunded_amount') ? 'refunded_amount' : null,
                    Schema::hasColumn('supplier_payments', 'active_reference_key') ? 'active_reference_key' : null,
                    Schema::hasColumn('supplier_payments', 'requires_approval') ? 'requires_approval' : null,
                    Schema::hasColumn('supplier_payments', 'journal_entry_id') ? 'journal_entry_id' : null,
                    Schema::hasColumn('supplier_payments', 'reversal_journal_entry_id') ? 'reversal_journal_entry_id' : null,
                    Schema::hasColumn('supplier_payments', 'approved_by_user_id') ? 'approved_by_user_id' : null,
                    Schema::hasColumn('supplier_payments', 'approved_at') ? 'approved_at' : null,
                    Schema::hasColumn('supplier_payments', 'posted_by_user_id') ? 'posted_by_user_id' : null,
                    Schema::hasColumn('supplier_payments', 'posted_at') ? 'posted_at' : null,
                    Schema::hasColumn('supplier_payments', 'reversed_by_user_id') ? 'reversed_by_user_id' : null,
                    Schema::hasColumn('supplier_payments', 'reversed_at') ? 'reversed_at' : null,
                    Schema::hasColumn('supplier_payments', 'reversal_reason') ? 'reversal_reason' : null,
                    Schema::hasColumn('supplier_payments', 'cancelled_by_user_id') ? 'cancelled_by_user_id' : null,
                    Schema::hasColumn('supplier_payments', 'cancelled_at') ? 'cancelled_at' : null,
                    Schema::hasColumn('supplier_payments', 'cancellation_reason') ? 'cancellation_reason' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
