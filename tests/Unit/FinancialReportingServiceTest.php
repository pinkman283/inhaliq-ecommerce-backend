<?php

namespace Tests\Unit;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\FinancialReportingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialReportingServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());
    }

    private function postJe(string $date, string $refType, array $lines, string $source = 'TEST_7_1', string $status = 'posted'): JournalEntry
    {
        $je = JournalEntry::create([
            'entry_number' => 'JE-T71-' . uniqid(),
            'entry_date' => $date,
            'reference_type' => $refType,
            'reference_number' => $refType . '-001',
            'source_module' => $source,
            'narration' => "Task 7.1 {$refType}",
            'status' => $status,
            'posted_at' => $status === 'posted' ? now() : null,
        ]);

        foreach ($lines as [$code, $dr, $cr]) {
            $coa = ChartOfAccount::where('account_code', $code)->firstOrFail();
            JournalEntryLine::create([
                'journal_entry_id' => $je->id,
                'chart_of_account_id' => $coa->id,
                'debit' => $dr,
                'credit' => $cr,
                'memo' => $refType,
            ]);
        }

        return $je;
    }

    public function test_cash_flow_captures_all_cash_modules_and_ties_to_gl_cash_and_pnl_unclamped(): void
    {
        $service = app(FinancialReportingService::class);

        // Baseline prior to our isolated future window
        $start = Carbon::parse('2035-04-01');
        $end = Carbon::parse('2035-04-30');
        $baseline = $service->buildStatements($start, $end);
        $baseCash = (float) $baseline['cash_flow']['opening_cash_balance'];

        // Seed multi-module transactions cleanly inside 2035-04
        $this->postJe('2035-04-02', 'Manual', [['1020', 5000.00, 0], ['3010', 0, 5000.00]]); // Equity financing +5000
        $this->postJe('2035-04-05', 'OrderPayment', [['1030', 1200.00, 0], ['4010', 0, 1200.00]]); // Online sale +1200
        $this->postJe('2035-04-07', 'CourierSettlement', [['1020', 800.00, 0], ['1120', 0, 800.00]]); // COD payout +800
        $this->postJe('2035-04-09', 'OrderReturn', [['4095', 200.00, 0], ['1030', 0, 200.00]]); // Refund -200
        $this->postJe('2035-04-12', 'SupplierPayment', [['2010', 600.00, 0], ['1020', 0, 600.00]]); // Supplier -600
        $this->postJe('2035-04-14', 'PurchaseReturn', [['1020', 150.00, 0], ['1155', 0, 150.00]]); // Vendor refund +150
        $this->postJe('2035-04-16', 'Expense', [['6090', 300.00, 0], ['1010', 0, 300.00]]); // OPEX -300
        $this->postJe('2035-04-18', 'BankAdjustment', [['1020', 40.00, 0], ['4040', 0, 40.00]]); // Bank interest +40
        $this->postJe('2035-04-19', 'BankAdjustment', [['6070', 15.00, 0], ['1020', 0, 15.00]]); // Bank fee -15
        $this->postJe('2035-04-20', 'BankTransfer', [['1020', 400.00, 0], ['1010', 0, 400.00]]); // Internal transfer net 0
        $this->postJe('2035-04-22', 'Stocktake', [['1200', 250.00, 0], ['5030', 0, 250.00]]); // Stocktake gain Cr 5030 (negative net COGS!)
        $this->postJe('2035-04-25', 'Manual', [['1020', 999.00, 0], ['4010', 0, 999.00]], 'TEST_DRAFT', 'draft'); // Draft must be ignored

        $result = $service->buildStatements($start, $end);
        $cf = $result['cash_flow'];
        $pnl = $result['income_statement'];
        $bs = $result['balance_sheet'];
        $tb = $result['trial_balance'];

        $this->assertTrue($cf['is_cash_tied'], 'Closing Cash must tie strictly to cumulative GL cash balance.');
        $this->assertEqualsWithDelta(0.00, $cf['cash_tie_difference'], 0.01);
        $this->assertEqualsWithDelta(2000.00, $cf['cash_from_customers'], 0.01);
        $this->assertEqualsWithDelta(800.00, $cf['cash_from_courier_settlements'], 0.01);
        $this->assertEqualsWithDelta(200.00, $cf['cash_customer_refunds'], 0.01);
        $this->assertEqualsWithDelta(600.00, $cf['cash_paid_suppliers'], 0.01);
        $this->assertEqualsWithDelta(150.00, $cf['cash_supplier_refunds'], 0.01);
        $this->assertEqualsWithDelta(300.00, $cf['cash_paid_expenses'], 0.01);
        $this->assertEqualsWithDelta(25.00, $cf['cash_bank_adjustments_net'], 0.01);
        $this->assertEqualsWithDelta(5000.00, $cf['cash_financing_net'], 0.01);
        $this->assertEqualsWithDelta(0.00, $cf['cash_transfers_net'], 0.01);
        $this->assertEqualsWithDelta(1075.00, $cf['net_operating_cash_flow'], 0.01);
        $this->assertEqualsWithDelta($baseCash + 6075.00, $cf['closing_cash_balance'], 0.01);
        $this->assertEqualsWithDelta($cf['closing_cash_balance'], $cf['gl_cash_balance'], 0.01);

        // Unclamped COGS gain (-250) stays negative rather than clamped to 0
        $this->assertEqualsWithDelta(-250.00, $pnl['total_cogs'], 0.01);
        $this->assertEqualsWithDelta(1040.00, $pnl['total_revenue'], 0.01); // 1200 + 40 interest - 200 return
        $this->assertEqualsWithDelta(315.00, $pnl['total_expenses'], 0.01); // 300 + 15 bank fee
        $this->assertEqualsWithDelta(975.00, $pnl['net_income'], 0.01); // 1040 - (-250) - 315

        $this->assertTrue($bs['is_balanced']);
        $this->assertTrue($tb['is_balanced']);
    }

    public function test_comparative_statements_and_account_ledger_running_balances(): void
    {
        $service = app(FinancialReportingService::class);

        // Prior period: March 2036
        $this->postJe('2036-03-10', 'OrderPayment', [['1020', 1000.00, 0], ['4010', 0, 1000.00]]);
        $this->postJe('2036-03-15', 'Expense', [['6090', 400.00, 0], ['1020', 0, 400.00]]);

        // Current period: April 2036 (30 days vs March's 30 days check with custom 30-day window)
        $this->postJe('2036-04-05', 'OrderPayment', [['1020', 1500.00, 0], ['4010', 0, 1500.00]]);
        $this->postJe('2036-04-20', 'Expense', [['6090', 300.00, 0], ['1020', 0, 300.00]]);

        $comp = $service->buildStatements(
            Carbon::parse('2036-04-01'),
            Carbon::parse('2036-04-30'),
            'previous_period'
        );

        $this->assertArrayHasKey('comparison', $comp);
        $this->assertEqualsWithDelta(1500.00, $comp['comparison']['income_statement']['total_revenue']['current'], 0.01);
        // Previous 30 days covers 2036-03-02..2036-03-31 which includes 2036-03-10
        $this->assertEqualsWithDelta(1000.00, $comp['comparison']['income_statement']['total_revenue']['previous'], 0.01);
        $this->assertEqualsWithDelta(500.00, $comp['comparison']['income_statement']['total_revenue']['change'], 0.01);
        $this->assertEqualsWithDelta(50.00, $comp['comparison']['income_statement']['total_revenue']['change_percent'], 0.01);

        // GL Account Ledger activity for 1020 across April 2036
        $ledger1020 = $service->buildAccountLedgerActivity(
            '1020',
            Carbon::parse('2036-04-01'),
            Carbon::parse('2036-04-30')
        );
        $detail = $ledger1020['account_detail'];
        $this->assertSame('1020', $detail['account_code']);
        $this->assertCount(2, $detail['transactions']);
        $this->assertEqualsWithDelta(1500.00, $detail['period_debit'], 0.01);
        $this->assertEqualsWithDelta(300.00, $detail['period_credit'], 0.01);
        $this->assertEqualsWithDelta($detail['opening_balance'] + 1200.00, $detail['closing_balance'], 0.01);
        $this->assertEqualsWithDelta(
            $detail['opening_balance'] + 1500.00,
            $detail['transactions'][0]['running_balance'],
            0.01
        );
        $this->assertEqualsWithDelta(
            $detail['closing_balance'],
            $detail['transactions'][1]['running_balance'],
            0.01
        );
    }

    public function test_inventory_profitability_never_fabricates_50_percent_estimates_and_uses_fifo(): void
    {
        $service = app(FinancialReportingService::class);
        $user = \App\Models\User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['finance.reports_view', 'accounting.view'],
        ]);

        // Uncosted product sold in order with 0 cogs_total & 0 cost_price
        $uncosted = \App\Models\Product::create([
            'name' => 'Uncosted Unit T73',
            'slug' => 'uncosted-t73-' . uniqid(),
            'sku' => 'T73-UNCOST-' . uniqid(),
            'price' => 500.00,
            'cost_price' => 0.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        // Costed FIFO product
        $costed = \App\Models\Product::create([
            'name' => 'Costed FIFO Unit T73',
            'slug' => 'costed-t73-' . uniqid(),
            'sku' => 'T73-COST-' . uniqid(),
            'price' => 400.00,
            'cost_price' => 150.00,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        \App\Models\InventoryCostLayer::create([
            'product_id' => $costed->id,
            'unit_cost' => 150.00,
            'initial_quantity' => 6,
            'remaining_quantity' => 4,
            'is_depleted' => false,
        ]);

        $order = \App\Models\Order::factory()->create([
            'order_status' => 'delivered',
            'created_at' => Carbon::parse('2036-05-10 12:00:00'),
        ]);
        $order->items()->create([
            'product_id' => $uncosted->id,
            'product_name' => $uncosted->name,
            'product_sku' => $uncosted->sku,
            'unit_price' => 500.00,
            'quantity' => 1,
            'total_price' => 500.00,
            'cogs_total' => 0.00,
        ]);
        $order->items()->create([
            'product_id' => $costed->id,
            'product_name' => $costed->name,
            'product_sku' => $costed->sku,
            'unit_price' => 400.00,
            'quantity' => 2,
            'total_price' => 800.00,
            'cogs_total' => 300.00,
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($user, ['admin:access']);
        $rows = collect($this->getJson('/api/admin/finance/product-profitability?period=custom&date_from=2036-05-01&date_to=2036-05-31')
            ->assertStatus(200)
            ->json());

        $uncostedRow = $rows->firstWhere('product_id', $uncosted->id);
        $this->assertNotNull($uncostedRow);
        $this->assertEqualsWithDelta(0.00, $uncostedRow['cogs'], 0.01, 'Must never fabricate 50% COGS.');
        $this->assertEqualsWithDelta(0.00, $uncostedRow['inventory_value'], 0.01, 'Must never fabricate 50% retail inventory value.');
        $this->assertSame('cost_not_established', $uncostedRow['cost_status']);

        $costedRow = $rows->firstWhere('product_id', $costed->id);
        $this->assertEqualsWithDelta(300.00, $costedRow['cogs'], 0.01);
        $this->assertEqualsWithDelta(500.00, $costedRow['gross_profit'], 0.01);
        $this->assertEqualsWithDelta(600.00, $costedRow['inventory_value'], 0.01); // 4 * 150

        $report = $service->buildInventoryValuationAndProfitability(
            Carbon::parse('2036-05-01'),
            Carbon::parse('2036-05-31')
        );
        $skuCosted = collect($report['skus'])->firstWhere('product_id', $costed->id);
        $this->assertEqualsWithDelta(600.00, $skuCosted['fifo_valuation'], 0.01);
        $this->assertEqualsWithDelta(300.00, $skuCosted['fifo_cogs'], 0.01);
        $this->assertGreaterThanOrEqual(1, $report['summary']['uncosted_positive_skus']);
    }

    public function test_expense_analytics_and_supplier_ap_analytics_tie_out_cleanly(): void
    {
        $service = app(FinancialReportingService::class);
        $user = \App\Models\User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $coa6090 = ChartOfAccount::where('account_code', '6090')->firstOrFail();
        $bank = \App\Models\BankAccount::firstOrFail();
        $cat = \App\Models\ExpenseCategory::firstOrCreate(
            ['code' => 'T74-OPS'],
            ['name' => 'Task 7.4 Ops Category', 'chart_of_account_id' => $coa6090->id, 'is_active' => true]
        );
        if (!$cat->chart_of_account_id) {
            $cat->update(['chart_of_account_id' => $coa6090->id]);
        }

        \App\Models\Expense::create([
            'expense_number' => 'EXP-T74-1-' . uniqid(),
            'expense_category_id' => $cat->id,
            'title' => 'Posted Office Utility',
            'amount' => 450.00,
            'expense_date' => '2036-06-10',
            'payment_method' => 'bank',
            'bank_account_id' => $bank->id,
            'status' => 'recorded',
            'created_by_user_id' => $user->id,
        ]);
        \App\Models\Expense::create([
            'expense_number' => 'EXP-T74-2-' . uniqid(),
            'expense_category_id' => $cat->id,
            'title' => 'Cancelled Expense',
            'amount' => 999.00,
            'expense_date' => '2036-06-11',
            'payment_method' => 'bank',
            'bank_account_id' => $bank->id,
            'status' => 'cancelled',
            'created_by_user_id' => $user->id,
        ]);

        $expReport = $service->buildExpenseAnalytics(Carbon::parse('2036-06-01'), Carbon::parse('2036-06-30'));
        $this->assertEqualsWithDelta(450.00, $expReport['summary']['posted_total'], 0.01);
        $this->assertEquals(1, $expReport['summary']['excluded_count']);
        $catRow = collect($expReport['by_category_coa'])->firstWhere('expense_category_id', $cat->id);
        $this->assertSame('6090', $catRow['coa_code']);
        $this->assertEqualsWithDelta(450.00, $catRow['total_amount'], 0.01);

        // Supplier bill + partial payment in 2036-06
        $vendor = \App\Models\Vendor::create([
            'vendor_code' => 'V-T74-' . uniqid(),
            'name' => 'Task 7.4 Vendor',
            'company_name' => 'Task 7.4 Vendor Ltd',
            'phone' => '01700000000',
            'status' => 'active',
        ]);
        $bill = \App\Models\SupplierInvoice::create([
            'invoice_number' => 'BILL-T74-' . uniqid(),
            'vendor_id' => $vendor->id,
            'vendor_invoice_number' => 'VINV-' . uniqid(),
            'bill_type' => 'grn_matched',
            'status' => 'partially_paid',
            'match_status' => 'matched',
            'invoice_date' => '2036-06-05',
            'due_date' => '2036-07-05',
            'subtotal' => 2000.00,
            'total_amount' => 2000.00,
            'paid_amount' => 500.00,
            'created_by_user_id' => $user->id,
        ]);
        \App\Models\SupplierPayment::create([
            'payment_number' => 'SPAY-T74-' . uniqid(),
            'payment_type' => 'bill_settlement',
            'status' => 'posted',
            'vendor_id' => $vendor->id,
            'amount' => 500.00,
            'applied_amount' => 500.00,
            'payment_method' => 'bank',
            'bank_account_id' => $bank->id,
            'payment_date' => '2036-06-12',
            'created_by_user_id' => $user->id,
        ]);

        $supReport = $service->buildSupplierAnalytics(Carbon::parse('2036-06-01'), Carbon::parse('2036-06-30'));
        $vRow = collect($supReport['vendors'])->firstWhere('vendor_id', $vendor->id);
        $this->assertNotNull($vRow);
        $this->assertEqualsWithDelta(2000.00, $vRow['period_billed'], 0.01);
        $this->assertEqualsWithDelta(500.00, $vRow['period_paid'], 0.01);
        $this->assertEqualsWithDelta(1500.00, $vRow['open_ap_balance'], 0.01);
    }

    public function test_phase7_reporting_endpoints_enforce_rbac_and_return_contracts(): void
    {
        $accountingUser = \App\Models\User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'finance.reports_view'],
        ]);
        $unprivileged = \App\Models\User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($unprivileged, ['admin:access']);
        $this->getJson('/api/admin/accounting/reports/executive')->assertStatus(403);
        $this->getJson('/api/admin/accounting/reports/account-ledger')->assertStatus(403);
        $this->getJson('/api/admin/accounting/reports/inventory-profitability')->assertStatus(403);
        $this->getJson('/api/admin/accounting/reports/expenses')->assertStatus(403);
        $this->getJson('/api/admin/accounting/reports/suppliers')->assertStatus(403);

        \Laravel\Sanctum\Sanctum::actingAs($accountingUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/reports?compare=previous_period')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['income_statement', 'balance_sheet', 'cash_flow' => ['is_cash_tied'], 'trial_balance', 'comparison']);
        $this->getJson('/api/admin/accounting/reports/account-ledger?account_code=1020')
            ->assertStatus(200)
            ->assertJsonPath('account_detail.account_code', '1020');
        $this->getJson('/api/admin/accounting/reports/inventory-profitability')
            ->assertStatus(200)
            ->assertJsonStructure(['summary', 'layer_aging', 'skus']);
        $this->getJson('/api/admin/accounting/reports/expenses')
            ->assertStatus(200)
            ->assertJsonStructure(['summary', 'by_category_coa', 'by_bank_account', 'monthly_trend']);
        $this->getJson('/api/admin/accounting/reports/suppliers')
            ->assertStatus(200)
            ->assertJsonStructure(['summary', 'ap_aging', 'vendors']);
        $this->getJson('/api/admin/accounting/reports/executive')
            ->assertStatus(200)
            ->assertJsonStructure(['kpis', 'top_expense_categories', 'ap_aging', 'inventory_aging']);
        $this->get('/api/admin/accounting/export?type=account_ledger&account_code=1020')
            ->assertStatus(200);
    }
}
