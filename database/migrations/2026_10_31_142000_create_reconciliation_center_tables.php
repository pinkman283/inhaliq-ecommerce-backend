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
        // 1. Reconciliation Sessions Table
        if (!Schema::hasTable('reconciliation_sessions')) {
            Schema::create('reconciliation_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('session_number', 50)->unique();
                $table->enum('type', ['bank', 'courier_cod', 'gateway'])->index();
                $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
                $table->foreignId('chart_of_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
                $table->foreignId('accounting_period_id')->nullable()->constrained('accounting_periods')->nullOnDelete();
                $table->date('statement_start_date');
                $table->date('statement_end_date');
                $table->decimal('opening_balance', 14, 2)->default(0.00);
                $table->decimal('closing_balance', 14, 2)->default(0.00);
                $table->decimal('total_matched_credits', 14, 2)->default(0.00);
                $table->decimal('total_matched_debits', 14, 2)->default(0.00);
                $table->enum('status', ['draft', 'in_progress', 'reconciled'])->default('draft')->index();
                $table->timestamp('reconciled_at')->nullable();
                $table->foreignId('reconciled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['type', 'status']);
            });
        }

        // 2. Reconciliation Items Table
        if (!Schema::hasTable('reconciliation_items')) {
            Schema::create('reconciliation_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('reconciliation_session_id')->constrained('reconciliation_sessions')->cascadeOnDelete();
                $table->enum('item_type', ['statement_line', 'ledger_line'])->index();
                $table->date('transaction_date')->index();
                $table->string('reference_number', 100)->nullable()->index();
                $table->string('description', 255);
                $table->decimal('amount', 14, 2);
                $table->enum('direction', ['debit', 'credit'])->index();
                $table->unsignedBigInteger('matched_item_id')->nullable()->index();
                $table->foreignId('journal_entry_line_id')->nullable()->constrained('journal_entry_lines')->nullOnDelete();
                $table->enum('status', ['unmatched', 'matched', 'disputed', 'adjusted'])->default('unmatched')->index();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['reconciliation_session_id', 'status']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliation_sessions');
    }
};

