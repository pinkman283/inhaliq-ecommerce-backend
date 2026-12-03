<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Ensure 4040 Other Income & Bank Interest COA exists (safe idempotent upsert)
        if (Schema::hasTable('chart_of_accounts')) {
            $exists4040 = DB::table('chart_of_accounts')->where('account_code', '4040')->exists();
            if (!$exists4040) {
                DB::table('chart_of_accounts')->insert([
                    'account_code' => '4040',
                    'account_name' => 'Other Income & Bank Interest',
                    'account_type' => 'revenue',
                    'is_system' => true,
                    'is_active' => true,
                    'description' => 'Bank interest earned and non-operating miscellaneous income.',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // 2. Extend reconciliation_sessions safely for bank statement proof & locking
        if (Schema::hasTable('reconciliation_sessions')) {
            Schema::table('reconciliation_sessions', function (Blueprint $table) {
                if (!Schema::hasColumn('reconciliation_sessions', 'created_by_user_id')) {
                    $table->foreignId('created_by_user_id')
                        ->nullable()
                        ->after('reconciled_by_user_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'reconciled_balance')) {
                    $table->decimal('reconciled_balance', 14, 2)->default(0.00)->after('closing_balance');
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'difference_amount')) {
                    $table->decimal('difference_amount', 14, 2)->default(0.00)->after('reconciled_balance');
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'erp_ledger_balance')) {
                    $table->decimal('erp_ledger_balance', 14, 2)->default(0.00)->after('difference_amount');
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'import_hash')) {
                    $table->string('import_hash', 64)->nullable()->after('notes')->index();
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'reopened_at')) {
                    $table->timestamp('reopened_at')->nullable()->after('reconciled_at');
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'reopened_by_user_id')) {
                    $table->foreignId('reopened_by_user_id')
                        ->nullable()
                        ->after('reopened_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('reconciliation_sessions', 'reopen_reason')) {
                    $table->string('reopen_reason', 500)->nullable()->after('reopened_by_user_id');
                }
            });
        }

        // 3. Extend reconciliation_items safely for partial match tracking, duplicate import guard, & adjustment JE link
        if (Schema::hasTable('reconciliation_items')) {
            $hasHashIdx = Schema::hasIndex('reconciliation_items', 'recon_item_sess_hash_idx');

            Schema::table('reconciliation_items', function (Blueprint $table) use ($hasHashIdx) {
                if (!Schema::hasColumn('reconciliation_items', 'matched_amount')) {
                    $table->decimal('matched_amount', 14, 2)->default(0.00)->after('amount');
                }
                if (!Schema::hasColumn('reconciliation_items', 'external_line_hash')) {
                    $table->string('external_line_hash', 64)->nullable()->after('notes');
                }
                if (!Schema::hasColumn('reconciliation_items', 'adjustment_journal_entry_id')) {
                    $table->foreignId('adjustment_journal_entry_id')
                        ->nullable()
                        ->after('journal_entry_line_id')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!$hasHashIdx) {
                    $table->index(['reconciliation_session_id', 'external_line_hash'], 'recon_item_sess_hash_idx');
                }
            });
        }

        // 4. Normalized reconciliation_matches pivot for 1-to-1, 1-to-many, many-to-1, and partial matches
        if (!Schema::hasTable('reconciliation_matches')) {
            Schema::create('reconciliation_matches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('reconciliation_session_id')->constrained('reconciliation_sessions')->cascadeOnDelete();
                $table->foreignId('statement_item_id')->constrained('reconciliation_items')->cascadeOnDelete();
                $table->foreignId('ledger_item_id')->nullable()->constrained('reconciliation_items')->cascadeOnDelete();
                $table->foreignId('journal_entry_line_id')->nullable()->constrained('journal_entry_lines')->nullOnDelete();
                $table->decimal('matched_amount', 14, 2);
                $table->string('notes', 255)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['reconciliation_session_id', 'statement_item_id'], 'recon_match_sess_stmt_idx');
                $table->index(['reconciliation_session_id', 'ledger_item_id'], 'recon_match_sess_led_idx');
                $table->index('journal_entry_line_id', 'recon_match_je_line_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_matches');

        if (Schema::hasTable('reconciliation_items')) {
            $hasHashIdx = Schema::hasIndex('reconciliation_items', 'recon_item_sess_hash_idx');
            Schema::table('reconciliation_items', function (Blueprint $table) use ($hasHashIdx) {
                if ($hasHashIdx) {
                    $table->dropIndex('recon_item_sess_hash_idx');
                }
                if (Schema::hasColumn('reconciliation_items', 'adjustment_journal_entry_id')) {
                    $table->dropForeign(['adjustment_journal_entry_id']);
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('reconciliation_items', 'matched_amount') ? 'matched_amount' : null,
                    Schema::hasColumn('reconciliation_items', 'external_line_hash') ? 'external_line_hash' : null,
                    Schema::hasColumn('reconciliation_items', 'adjustment_journal_entry_id') ? 'adjustment_journal_entry_id' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('reconciliation_sessions')) {
            Schema::table('reconciliation_sessions', function (Blueprint $table) {
                foreach (['created_by_user_id', 'reopened_by_user_id'] as $fkCol) {
                    if (Schema::hasColumn('reconciliation_sessions', $fkCol)) {
                        $table->dropForeign([$fkCol]);
                    }
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('reconciliation_sessions', 'created_by_user_id') ? 'created_by_user_id' : null,
                    Schema::hasColumn('reconciliation_sessions', 'reconciled_balance') ? 'reconciled_balance' : null,
                    Schema::hasColumn('reconciliation_sessions', 'difference_amount') ? 'difference_amount' : null,
                    Schema::hasColumn('reconciliation_sessions', 'erp_ledger_balance') ? 'erp_ledger_balance' : null,
                    Schema::hasColumn('reconciliation_sessions', 'import_hash') ? 'import_hash' : null,
                    Schema::hasColumn('reconciliation_sessions', 'reopened_at') ? 'reopened_at' : null,
                    Schema::hasColumn('reconciliation_sessions', 'reopened_by_user_id') ? 'reopened_by_user_id' : null,
                    Schema::hasColumn('reconciliation_sessions', 'reopen_reason') ? 'reopen_reason' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
