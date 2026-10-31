<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $newAccounts = [
            [
                'account_code' => '1120',
                'account_name' => 'Courier COD Clearing / In-Transit Cash',
                'account_type' => 'asset',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'Cash collected by courier delivery riders awaiting bank settlement remittance',
            ],
            [
                'account_code' => '1130',
                'account_name' => 'Input VAT Receivable',
                'account_type' => 'asset',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'VAT paid on inventory purchases and business inputs, eligible for NBR Mushak-9.1 rebate',
            ],
            [
                'account_code' => '1140',
                'account_name' => 'Payment Gateway Receivables',
                'account_type' => 'asset',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'Funds settled by customers via SSLCommerz/gateways awaiting merchant payout',
            ],
            [
                'account_code' => '3000',
                'account_name' => 'Opening Balance Equity',
                'account_type' => 'equity',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'Balancing equity account for opening balance migration, capitalization, and historical conversion',
            ],
            [
                'account_code' => '3030',
                'account_name' => "Owner's Drawings",
                'account_type' => 'equity',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'Capital withdrawals and personal draws by store owners/partners',
            ],
            [
                'account_code' => '6080',
                'account_name' => 'Cash Over / Short',
                'account_type' => 'expense',
                'parent_id' => null,
                'is_system' => true,
                'is_active' => true,
                'description' => 'Unreconciled cash variances discovered during cash drawer, bank, or courier settlement audits',
            ],
        ];

        foreach ($newAccounts as $acc) {
            $exists = DB::table('chart_of_accounts')->where('account_code', $acc['account_code'])->exists();
            if (!$exists) {
                DB::table('chart_of_accounts')->insert(array_merge($acc, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('chart_of_accounts')->whereIn('account_code', ['1120', '1130', '1140', '3000', '3030', '6080'])->delete();
    }
};

