<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('chart_of_accounts')) {
            return;
        }

        $exists4035 = DB::table('chart_of_accounts')->where('account_code', '4035')->exists();
        if (!$exists4035) {
            DB::table('chart_of_accounts')->insert([
                'account_code' => '4035',
                'account_name' => 'Order Handling & Surcharge Income',
                'account_type' => 'revenue',
                'is_system' => true,
                'is_active' => true,
                'description' => 'Customer-billed order handling, gift wrapping, and operating order surcharges.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('chart_of_accounts')) {
            return;
        }

        $coaId = DB::table('chart_of_accounts')->where('account_code', '4035')->value('id');
        if (!$coaId) {
            return;
        }

        // Preserve historical accounting integrity: only delete 4035 on rollback when unreferenced.
        $hasLines = Schema::hasTable('journal_entry_lines')
            && DB::table('journal_entry_lines')->where('chart_of_account_id', $coaId)->exists();

        if (!$hasLines) {
            DB::table('chart_of_accounts')->where('id', $coaId)->delete();
        }
    }
};
