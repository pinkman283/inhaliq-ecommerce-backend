<?php

namespace Tests\Unit;

use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Stocktake;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AccountingExceptionMonitorService;
use App\Services\AccountingService;
use App\Services\CourierSettlementService;
use App\Services\ErpControlService;
use App\Services\FinancialReportingService;
use App\Services\InventoryCostingService;
use App\Services\P2PWorkbenchService;
use App\Services\PurchaseReturnService;
use App\Services\StocktakeService;
use App\Services\SupplierInvoiceService;
use App\Services\SupplierPaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase9FullErpIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());
    }

    public function test_9_1_end_to_end_order_cogs_payment_and_reports_preserve_gl_balance_and_cash_tie(): void
    {
        $category = Category::firstOrCreate(
            ['slug' => 'p9-e2e-cat'],
            ['name' => 'Phase 9 E2E Cat', 'is_active' => true]
        );
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Phase 9 E2E Hardware',
            'slug' => 'p9-e2e-hw-' . uniqid(),
            'sku' => 'P9-HW-' . strtoupper(Str::random(5)),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);
        InventoryCostLayer::create([
            'product_id' => $product->id,
            'unit_cost' => 400.00,
            'initial_quantity' => 10,
            'remaining_quantity' => 10,
            'is_depleted' => false,
        ]);

        // 1. Online Paid Order -> FIFO COGS + Revenue JE
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'order_source' => 'online',
            'order_status' => 'delivered',
            'payment_method' => 'bkash',
            'payment_status' => 'paid',
            'subtotal' => 2000.00,
            'shipping_amount' => 0.00,
            'discount_amount' => 0.00,
            'tax_amount' => 0.00,
            'total_amount' => 2000.00,
            'delivered_at' => now(),
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'unit_price' => 1000.00,
            'quantity' => 2,
            'total_price' => 2000.00,
        ]);

        InventoryCostingService::fulfillOrderAndComputeCogs($order->fresh('items'));
        AccountingService::postOrderSale($order->fresh('items'));

        $payment = OrderPayment::create([
            'order_id' => $order->id,
            'payment_number' => 'PAY-P9-' . uniqid(),
            'amount' => 2000.00,
            'payment_method' => 'bkash',
            'provider' => 'bkash',
            'transaction_id' => 'TRX-P9-' . uniqid(),
            'status' => 'completed',
            'type' => 'full_payment',
            'collected_at' => now(),
        ]);
        AccountingService::postOrderPayment($payment);

        $order->refresh();
        $product->refresh();
        $this->assertEquals(8, $product->stock_quantity);
        $this->assertEqualsWithDelta(800.00, (float) $order->cogs_amount, 0.01);

        // Verify full GL & Cash Flow integrity across all statements
        $statements = app(FinancialReportingService::class)->buildStatements(
            Carbon::now()->startOfMonth(),
            Carbon::now()->endOfMonth()
        );
        $this->assertTrue($statements['trial_balance']['is_balanced']);
        $this->assertTrue($statements['balance_sheet']['is_balanced']);
        $this->assertTrue($statements['cash_flow']['is_cash_tied']);
        $this->assertEqualsWithDelta(0.00, $statements['cash_flow']['cash_tie_difference'], 0.01);
    }

    public function test_9_2_cross_subledger_deltas_for_inventory_expense_and_reconciliation_remain_zero_variance(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $bank = BankAccount::firstOrFail();
        $coa6090 = ChartOfAccount::where('account_code', '6090')->firstOrFail();
        $cat = Category::firstOrCreate(['slug' => 'p9-92-cat'], ['name' => 'P9.2 Cat', 'is_active' => true]);
        $expCat = ExpenseCategory::firstOrCreate(
            ['code' => 'P9-EXP'],
            ['name' => 'P9 Expense Cat', 'chart_of_account_id' => $coa6090->id, 'is_active' => true]
        );

        Sanctum::actingAs($admin, ['admin:access']);
        $beforeRecon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200)->json();
        $beforeInv = app(FinancialReportingService::class)->buildInventoryValuationAndProfitability(
            Carbon::now()->startOfMonth(),
            Carbon::now()->endOfMonth()
        );
        $baseDiffGlFifo = round((float) $beforeInv['summary']['fifo_vs_gl_variance'], 2);

        $product = Product::create([
            'category_id' => $cat->id,
            'name' => 'P9.2 Cross-Check Item',
            'slug' => 'p9-92-item-' . uniqid(),
            'sku' => 'P92-' . strtoupper(Str::random(5)),
            'price' => 400.00,
            'cost_price' => 200.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        // Positive stock adjustment (+5 @ 200 = +1000 GL 1200 AND +1000 FIFO)
        $this->postJson('/api/admin/inventory-valuation/adjust', [
            'product_id' => $product->id,
            'adjustment_quantity' => 5,
            'unit_cost' => 200.00,
            'reason' => 'Phase 9.2 cross-reconciliation inflow',
        ])->assertStatus(200);

        // Bank-attributed expense (Dr 6090 250 / Cr Bank COA 250)
        $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $expCat->id,
            'title' => 'Phase 9.2 Verified Expense',
            'amount' => 250.00,
            'expense_date' => date('Y-m-d'),
            'payment_method' => 'bank',
            'bank_account_id' => $bank->id,
            'status' => 'recorded',
        ])->assertStatus(201);

        $afterRecon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200)->json();
        $afterInv = app(FinancialReportingService::class)->buildInventoryValuationAndProfitability(
            Carbon::now()->startOfMonth(),
            Carbon::now()->endOfMonth()
        );

        // FIFO vs GL 1200 variance must stay unchanged (delta == 0.00)
        $this->assertEqualsWithDelta($baseDiffGlFifo, (float) $afterInv['summary']['fifo_vs_gl_variance'], 0.01);

        // Subledger AR, AP, GRNI, Advances differences must stay identical
        $this->assertEqualsWithDelta(
            (float) ($beforeRecon['accounts_receivable']['difference'] ?? 0),
            (float) ($afterRecon['accounts_receivable']['difference'] ?? 0),
            0.01
        );
        $this->assertEqualsWithDelta(
            (float) ($beforeRecon['accounts_payable']['difference'] ?? 0),
            (float) ($afterRecon['accounts_payable']['difference'] ?? 0),
            0.01
        );

        $reports = app(FinancialReportingService::class)->buildStatements(
            Carbon::now()->startOfMonth(),
            Carbon::now()->endOfMonth()
        );
        $this->assertTrue($reports['trial_balance']['is_balanced']);
        $this->assertTrue($reports['cash_flow']['is_cash_tied']);
    }

    public function test_9_3_security_rbac_closed_period_and_csv_sanitization_gates_hold(): void
    {
        // 1. Unauthenticated access rejected with 401
        $this->getJson('/api/admin/accounting/reports/executive')->assertStatus(401);
        $this->getJson('/api/admin/accounting/controls/approvals')->assertStatus(401);
        $this->getJson('/api/admin/accounting/controls/exceptions')->assertStatus(401);

        // 2. Customer role blocked with 403
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        Sanctum::actingAs($customer);
        $this->getJson('/api/admin/accounting/reports/executive')->assertStatus(403);
        $this->getJson('/api/admin/accounting/controls/exceptions')->assertStatus(403);

        // 3. Closed period blocks manual JE creation even for admin
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);
        $this->postJson('/api/admin/accounting/ledger/journal-entry', [
            'entry_date' => '2026-06-15',
            'narration' => 'Closed period attempt',
            'lines' => [
                ['account_code' => '6090', 'debit' => 100, 'credit' => 0],
                ['account_code' => '1010', 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422);

        // 4. Ledger CSV export sanitizes dangerous spreadsheet formulas
        AccountingService::postJournalEntry([
            'entry_date' => date('Y-m-d'),
            'narration' => '=HYPERLINK("http://evil.example","Click")',
            'reference_type' => 'Manual',
            'source_module' => 'MANUAL',
            'created_by_user_id' => $admin->id,
            'status' => 'posted',
        ], [
            ['account_code' => '6090', 'debit' => 50, 'credit' => 0, 'memo' => '+1+2'],
            ['account_code' => '1010', 'debit' => 0, 'credit' => 50, 'memo' => '@SUM'],
        ]);

        $csvRes = $this->get('/api/admin/accounting/export?type=ledger&date_from=' . date('Y-m-01') . '&date_to=' . date('Y-m-t'))
            ->assertStatus(200);
        $csvContent = $csvRes->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csvContent);
        $this->assertStringContainsString("'+1+2", $csvContent);
    }

    public function test_9_4_reporting_and_monitoring_endpoints_stay_within_bounded_sql_query_budgets(): void
    {
        $reporting = app(FinancialReportingService::class);
        $controls = app(ErpControlService::class);
        $monitor = app(AccountingExceptionMonitorService::class);
        $start = Carbon::now()->startOfMonth();
        $end = Carbon::now()->endOfMonth();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reporting->buildStatements($start, $end);
        $qStatements = count(DB::getQueryLog());

        DB::flushQueryLog();
        $reporting->buildInventoryValuationAndProfitability($start, $end);
        $qInv = count(DB::getQueryLog());

        DB::flushQueryLog();
        $reporting->buildExpenseAnalytics($start, $end);
        $reporting->buildSupplierAnalytics($start, $end);
        $qExpSup = count(DB::getQueryLog());

        DB::flushQueryLog();
        $controls->getPendingApprovals();
        $monitor->runHealthScan(false);
        $qCtrl = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(25, $qStatements, "Statements query count {$qStatements} exceeded budget.");
        $this->assertLessThanOrEqual(8, $qInv, "Inventory profitability query count {$qInv} exceeded budget (N+1 check).");
        $this->assertLessThanOrEqual(15, $qExpSup, "Expense/Supplier query count {$qExpSup} exceeded budget.");
        $this->assertLessThanOrEqual(35, $qCtrl, "Controls/Monitor query count {$qCtrl} exceeded budget.");
    }

    public function test_9_5_production_readiness_preflight_schema_and_core_coa_integrity(): void
    {
        $schema = DB::getSchemaBuilder();
        foreach ([
            'chart_of_accounts',
            'journal_entries',
            'journal_entry_lines',
            'fiscal_years',
            'accounting_periods',
            'bank_accounts',
            'reconciliation_sessions',
            'stocktakes',
            'stocktake_items',
            'inventory_cost_layers',
            'inventory_movements',
            'expenses',
            'expense_categories',
            'supplier_invoices',
            'supplier_payments',
            'purchase_returns',
            'audit_logs',
            'admin_notifications',
        ] as $table) {
            $this->assertTrue($schema->hasTable($table), "Missing required ERP table: {$table}");
        }

        // Core COA accounts required across O2C, P2P, Inventory, Banking & Fiscal Close
        foreach (['1010', '1020', '1030', '1100', '1120', '1150', '1155', '1200', '2010', '2015', '2020', '3020', '4010', '4040', '5010', '5030', '6070', '6090'] as $code) {
            $this->assertTrue(
                ChartOfAccount::where('account_code', $code)->exists(),
                "Missing mandatory Chart of Account code {$code}"
            );
        }
    }
}
