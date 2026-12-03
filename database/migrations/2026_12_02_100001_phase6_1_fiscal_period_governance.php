<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fiscal_years')) {
            Schema::table('fiscal_years', function (Blueprint $table) {
                if (!Schema::hasColumn('fiscal_years', 'closing_journal_entry_id')) {
                    $table->foreignId('closing_journal_entry_id')
                        ->nullable()
                        ->after('closed_by_user_id')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('fiscal_years', 'reopened_at')) {
                    $table->timestamp('reopened_at')->nullable()->after('closing_journal_entry_id');
                }
                if (!Schema::hasColumn('fiscal_years', 'reopened_by_user_id')) {
                    $table->foreignId('reopened_by_user_id')
                        ->nullable()
                        ->after('reopened_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('fiscal_years', 'reopen_reason')) {
                    $table->string('reopen_reason', 500)->nullable()->after('reopened_by_user_id');
                }
                if (!Schema::hasColumn('fiscal_years', 'closing_summary')) {
                    $table->json('closing_summary')->nullable()->after('reopen_reason');
                }
            });
        }

        if (Schema::hasTable('accounting_periods')) {
            Schema::table('accounting_periods', function (Blueprint $table) {
                if (!Schema::hasColumn('accounting_periods', 'reopened_at')) {
                    $table->timestamp('reopened_at')->nullable()->after('closed_by_user_id');
                }
                if (!Schema::hasColumn('accounting_periods', 'reopened_by_user_id')) {
                    $table->foreignId('reopened_by_user_id')
                        ->nullable()
                        ->after('reopened_at')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('accounting_periods', 'reopen_reason')) {
                    $table->string('reopen_reason', 500)->nullable()->after('reopened_by_user_id');
                }
                if (!Schema::hasColumn('accounting_periods', 'notes')) {
                    $table->string('notes', 500)->nullable()->after('reopen_reason');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('accounting_periods')) {
            Schema::table('accounting_periods', function (Blueprint $table) {
                if (Schema::hasColumn('accounting_periods', 'reopened_by_user_id')) {
                    $table->dropForeign(['reopened_by_user_id']);
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('accounting_periods', 'reopened_at') ? 'reopened_at' : null,
                    Schema::hasColumn('accounting_periods', 'reopened_by_user_id') ? 'reopened_by_user_id' : null,
                    Schema::hasColumn('accounting_periods', 'reopen_reason') ? 'reopen_reason' : null,
                    Schema::hasColumn('accounting_periods', 'notes') ? 'notes' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('fiscal_years')) {
            Schema::table('fiscal_years', function (Blueprint $table) {
                foreach (['closing_journal_entry_id', 'reopened_by_user_id'] as $fkCol) {
                    if (Schema::hasColumn('fiscal_years', $fkCol)) {
                        $table->dropForeign([$fkCol]);
                    }
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('fiscal_years', 'closing_journal_entry_id') ? 'closing_journal_entry_id' : null,
                    Schema::hasColumn('fiscal_years', 'reopened_at') ? 'reopened_at' : null,
                    Schema::hasColumn('fiscal_years', 'reopened_by_user_id') ? 'reopened_by_user_id' : null,
                    Schema::hasColumn('fiscal_years', 'reopen_reason') ? 'reopen_reason' : null,
                    Schema::hasColumn('fiscal_years', 'closing_summary') ? 'closing_summary' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
