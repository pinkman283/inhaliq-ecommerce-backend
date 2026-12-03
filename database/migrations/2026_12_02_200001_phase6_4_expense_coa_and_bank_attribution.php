<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('expense_categories')) {
            Schema::table('expense_categories', function (Blueprint $table) {
                if (!Schema::hasColumn('expense_categories', 'chart_of_account_id')) {
                    $table->foreignId('chart_of_account_id')
                        ->nullable()
                        ->after('code')
                        ->constrained('chart_of_accounts')
                        ->nullOnDelete();
                }
            });

            // Verified mapping of existing standard expense category codes to Class 6000 COAs
            // Only fills NULL rows cleanly; preserves any explicit admin mapping.
            $verifiedCodeMap = [
                'MKT' => '6030', // Marketing & Advertising
                'SAL' => '6020', // Salaries & Staff Compensation
                'RNT' => '6010', // Rent & Facility Expense
                'UTL' => '6050', // Utilities, Electric & Internet
                'SFT' => '6060', // Software & Technology Services
                'PKG' => '6040', // Courier & Logistics Expense
                'BNK' => '6070', // Payment Gateway & Banking Fees
                'MNT' => '6090', // General & Miscellaneous Expenses
                'OFC' => '6090', // General & Miscellaneous Expenses (Office & General Supplies)
            ];

            if (Schema::hasTable('chart_of_accounts')) {
                $coaByCode = DB::table('chart_of_accounts')
                    ->where('account_type', 'expense')
                    ->pluck('id', 'account_code');

                foreach ($verifiedCodeMap as $catCode => $coaCode) {
                    if (isset($coaByCode[$coaCode])) {
                        DB::table('expense_categories')
                            ->where('code', $catCode)
                            ->whereNull('chart_of_account_id')
                            ->update(['chart_of_account_id' => $coaByCode[$coaCode]]);
                    }
                }
            }
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                if (!Schema::hasColumn('expenses', 'bank_account_id')) {
                    $table->foreignId('bank_account_id')
                        ->nullable()
                        ->after('payment_method')
                        ->constrained('bank_accounts')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('expenses', 'journal_entry_id')) {
                    $table->foreignId('journal_entry_id')
                        ->nullable()
                        ->after('status')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('expenses', 'reversal_journal_entry_id')) {
                    $table->foreignId('reversal_journal_entry_id')
                        ->nullable()
                        ->after('journal_entry_id')
                        ->constrained('journal_entries')
                        ->nullOnDelete();
                }
            });

            if (DB::getDriverName() === 'mysql') {
                $col = DB::selectOne("SHOW COLUMNS FROM expenses LIKE 'status'");
                if ($col && isset($col->Type) && !str_contains((string) $col->Type, "'draft'")) {
                    DB::statement("ALTER TABLE expenses MODIFY COLUMN status ENUM('draft', 'recorded', 'approved', 'cancelled') NOT NULL DEFAULT 'recorded'");
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table) {
                foreach (['reversal_journal_entry_id', 'journal_entry_id', 'bank_account_id'] as $fkCol) {
                    if (Schema::hasColumn('expenses', $fkCol)) {
                        $table->dropForeign([$fkCol]);
                    }
                }
                $cols = array_values(array_filter([
                    Schema::hasColumn('expenses', 'bank_account_id') ? 'bank_account_id' : null,
                    Schema::hasColumn('expenses', 'journal_entry_id') ? 'journal_entry_id' : null,
                    Schema::hasColumn('expenses', 'reversal_journal_entry_id') ? 'reversal_journal_entry_id' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('expense_categories')) {
            Schema::table('expense_categories', function (Blueprint $table) {
                if (Schema::hasColumn('expense_categories', 'chart_of_account_id')) {
                    $table->dropForeign(['chart_of_account_id']);
                    $table->dropColumn('chart_of_account_id');
                }
            });
        }
    }
};
