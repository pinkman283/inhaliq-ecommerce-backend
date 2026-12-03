<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6FiscalPeriodAndReversalTest extends TestCase
{
    use DatabaseTransactions;

    private User $accountant;
    private User $fiscalAdmin;
    private User $superAdmin;
    private User $noAcctUser;
    private BankAccount $bankAccount;
    private ChartOfAccount $cashCoa;
    private ChartOfAccount $bankCoa;
    private ChartOfAccount $revCoa;
    private ChartOfAccount $cogsCoa;
    private ChartOfAccount $expCoa;
    private ChartOfAccount $equityCoa;

    protected function setUp(): void
    {
        parent::setUp();

        // Mandatory safety verification: strictly isolated ecommerce_test
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());

        $this->accountant = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'accounting.view',
                'accounting.manage',
                'expenses.view',
                'expenses.manage',
                'goods_receipts.view',
                'goods_receipts.manage',
                'finance.reports_view',
            ],
        ]);

        $this->fiscalAdmin = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'accounting.view',
                'accounting.manage',
                'accounting.fiscal_close',
                'finance.reports_view',
            ],
        ]);

        $this->superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->noAcctUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);

        $this->cashCoa = AccountingService::resolveChartOfAccount('1010');
        $this->bankCoa = AccountingService::resolveChartOfAccount('1020');
        $this->revCoa = AccountingService::resolveChartOfAccount('4010');
        $this->cogsCoa = AccountingService::resolveChartOfAccount('5010');
        $this->expCoa = AccountingService::resolveChartOfAccount('6010');
        $this->equityCoa = AccountingService::resolveChartOfAccount('3010');
        AccountingService::resolveChartOfAccount('3020');

        $this->bankAccount = BankAccount::create([
            'account_name' => 'DBBL Phase6 ' . Str::random(4),
            'account_number' => 'AC-' . rand(100000, 999999),
            'bank_name' => 'Dutch-Bangla Bank',
            'account_type' => 'bank',
            'chart_of_account_id' => $this->bankCoa->id,
            'opening_balance' => 100000.00,
            'current_balance' => 100000.00,
            'is_active' => true,
        ]);
    }

    public function test_authorization_enforces_accounting_fiscal_close_for_reopen_and_year_end_close(): void
    {
        // Use a dedicated isolated FY in 2030 so we never collide with seeded FY
        Sanctum::actingAs($this->noAcctUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/periods')->assertStatus(403);

        Sanctum::actingAs($this->accountant, ['admin:access']);
        $createRes = $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2030-2031',
            'start_date' => '2030-07-01',
            'end_date' => '2031-06-30',
        ]);
        $createRes->assertStatus(201);
        $fyId = $createRes->json('fiscal_year.id');
        $periods = $createRes->json('fiscal_year.periods');
        $this->assertCount(12, $periods);

        // Staff with accounting.manage can soft-lock and close a month
        $firstPeriodId = $periods[0]['id'];
        $this->postJson("/api/admin/accounting/periods/{$firstPeriodId}/soft-lock")
            ->assertStatus(200)
            ->assertJsonPath('period.status', 'closing');

        $this->postJson("/api/admin/accounting/periods/{$firstPeriodId}/close")
            ->assertStatus(200)
            ->assertJsonPath('period.status', 'closed');

        // Staff with ONLY accounting.manage CANNOT reopen a closed period or execute year-end close
        $this->postJson("/api/admin/accounting/periods/{$firstPeriodId}/reopen", [
            'reason' => 'Unauthorized attempt',
        ])->assertStatus(403);

        $this->postJson("/api/admin/accounting/fiscal-years/{$fyId}/year-end-close")
            ->assertStatus(403);

        // Staff with explicit accounting.fiscal_close CAN reopen period
        Sanctum::actingAs($this->fiscalAdmin, ['admin:access']);
        $this->postJson("/api/admin/accounting/periods/{$firstPeriodId}/reopen", [
            'reason' => 'Need to post late vendor adjustment',
        ])
            ->assertStatus(200)
            ->assertJsonPath('period.status', 'open')
            ->assertJsonPath('period.reopen_reason', 'Need to post late vendor adjustment');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'accounting_period.reopened',
            'entity_type' => 'AccountingPeriod',
            'entity_id' => $firstPeriodId,
        ]);
    }

    public function test_fiscal_year_creation_rejects_overlapping_dates(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2032-2033',
            'start_date' => '2032-07-01',
            'end_date' => '2033-06-30',
        ])->assertStatus(201);

        // Overlapping dates rejected
        $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2032-Overlap',
            'start_date' => '2033-01-01',
            'end_date' => '2033-12-31',
        ])->assertStatus(422);
    }

    public function test_closed_and_soft_locked_periods_block_all_postings_without_partial_mutations(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $fyRes = $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2034-2035',
            'start_date' => '2034-07-01',
            'end_date' => '2035-06-30',
        ])->assertStatus(201);

        $julyPeriodId = $fyRes->json('fiscal_year.periods.0.id');
        $augPeriodId = $fyRes->json('fiscal_year.periods.1.id');

        // Draft JE in July prevents closing July
        $draftJe = JournalEntry::create([
            'entry_number' => 'JE-DRAFT-' . Str::random(5),
            'entry_date' => '2034-07-15',
            'reference_type' => 'Manual',
            'narration' => 'Unfinished draft',
            'status' => 'draft',
            'created_by_user_id' => $this->accountant->id,
        ]);

        $this->postJson("/api/admin/accounting/periods/{$julyPeriodId}/close")
            ->assertStatus(422);

        $draftJe->delete();

        // Soft-lock August and Close July
        $this->postJson("/api/admin/accounting/periods/{$augPeriodId}/soft-lock")->assertStatus(200);
        $this->postJson("/api/admin/accounting/periods/{$julyPeriodId}/close")->assertStatus(200);

        // 1. Manual JE blocked in both closed July & soft-locked August
        foreach (['2034-07-10', '2034-08-10'] as $blockedDate) {
            $this->postJson('/api/admin/accounting/ledger/journal-entry', [
                'entry_date' => $blockedDate,
                'narration' => 'Should be blocked',
                'lines' => [
                    ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 100, 'credit' => 0],
                    ['chart_of_account_id' => $this->revCoa->id, 'debit' => 0, 'credit' => 100],
                ],
            ])->assertStatus(422);
        }

        // 2. Expense blocked in closed July with ZERO partial Expense DB row created
        $expCat = ExpenseCategory::firstOrCreate(
            ['code' => 'P6TST'],
            ['name' => 'Utilities & Net', 'is_active' => true]
        );
        $expCountBefore = Expense::count();
        $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $expCat->id,
            'title' => 'Blocked Rent',
            'amount' => 5000,
            'expense_date' => '2034-07-15',
            'payment_method' => 'bank_transfer',
            'status' => 'recorded',
        ])->assertStatus(422);
        $this->assertSame($expCountBefore, Expense::count());

        // 3. Customer payment blocked in closed July
        $order = Order::create([
            'order_number' => 'ORD-P6-' . strtoupper(Str::random(5)),
            'customer_name' => 'Phase6 Customer',
            'customer_email' => 'phase6@example.com',
            'customer_phone' => '01711112222',
            'shipping_address' => 'Dhaka',
            'shipping_city' => 'Dhaka',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'unpaid',
            'order_status' => 'confirmed',
            'order_source' => 'online',
            'subtotal' => 500,
            'total_amount' => 500,
        ]);
        $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $order->id,
            'amount' => 500,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => '2034-07-20',
        ])->assertStatus(422);
        $this->assertSame(0, $order->fresh()->payments()->count());

        // 4. Goods Receipt blocked in closed July with ZERO partial stock / GRN rows created
        $cat = Category::firstOrCreate(['slug' => 'p6-lock-cat'], ['name' => 'P6 Lock Cat', 'is_active' => true]);
        $prod = Product::create([
            'category_id' => $cat->id,
            'name' => 'P6 Lock Prod ' . Str::random(4),
            'slug' => 'p6-lock-' . strtolower(Str::random(6)),
            'sku' => 'P6L-' . strtoupper(Str::random(5)),
            'price' => 500,
            'cost_price' => 200,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $vendor = Vendor::create([
            'vendor_code' => 'VP6-' . strtoupper(Str::random(5)),
            'name' => 'P6 Vendor',
            'company_name' => 'P6 Vendor Ltd',
            'phone' => '01722223333',
            'email' => 'vp6-' . strtolower(Str::random(5)) . '@example.com',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-P6-' . strtoupper(Str::random(5)),
            'vendor_id' => $vendor->id,
            'order_date' => '2034-07-01',
            'status' => 'approved',
            'subtotal' => 400,
            'total_amount' => 400,
            'created_by_user_id' => $this->accountant->id,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $prod->id,
            'product_name' => $prod->name,
            'sku' => $prod->sku,
            'quantity_ordered' => 2,
            'unit_cost' => 200,
            'subtotal' => 400,
        ]);
        $grnBefore = GoodsReceipt::count();

        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po->id,
            'received_date' => '2034-07-22',
            'items' => [
                ['purchase_order_item_id' => $poItem->id, 'quantity_received' => 2],
            ],
        ])->assertStatus(422);

        $this->assertSame($grnBefore, GoodsReceipt::count());
        $this->assertSame(5, $prod->fresh()->stock_quantity);
    }

    public function test_manual_je_reversal_safety_and_subledger_protection(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $fyRes = $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2036-2037',
            'start_date' => '2036-07-01',
            'end_date' => '2037-06-30',
        ])->assertStatus(201);
        $julyId = $fyRes->json('fiscal_year.periods.0.id');

        // Create Manual JE in July 2036
        $jeRes = $this->postJson('/api/admin/accounting/ledger/journal-entry', [
            'entry_date' => '2036-07-10',
            'narration' => 'Office petty cash adjustment',
            'reference_number' => 'MAN-P6-01',
            'lines' => [
                ['chart_of_account_id' => $this->expCoa->id, 'debit' => 1250, 'credit' => 0, 'memo' => 'Exp debit'],
                ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 0, 'credit' => 1250, 'memo' => 'Cash credit'],
            ],
        ])->assertStatus(201);
        $manualJeId = $jeRes->json('entry.id');

        // Close July 2036
        $this->postJson("/api/admin/accounting/periods/{$julyId}/close")->assertStatus(200);

        // Reversal dated INSIDE closed July MUST be blocked (422)
        $this->postJson("/api/admin/accounting/ledger/{$manualJeId}/reverse", [
            'reason' => 'Fix mistake',
            'reversal_date' => '2036-07-25',
        ])->assertStatus(422);

        // Reversal dated in OPEN August 2036 succeeds idempotently
        $idemKey = 'rev-manual-' . Str::random(8);
        $revRes = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/accounting/ledger/{$manualJeId}/reverse", [
                'reason' => 'Wrong expense amount entered',
                'reversal_date' => '2036-08-02',
            ])
            ->assertStatus(201);

        $revId = $revRes->json('reversal_entry.id');
        $this->assertNotNull($revId);

        // Original preserves history & links cleanly
        $orig = JournalEntry::with('lines')->findOrFail($manualJeId);
        $rev = JournalEntry::with('lines')->findOrFail($revId);
        $this->assertTrue($orig->is_reversed);
        $this->assertSame($rev->id, $orig->reversal_entry_id);
        $this->assertSame($orig->id, $rev->reversal_entry_id);
        $this->assertSame('2036-08-02', $rev->entry_date->toDateString());
        $this->assertSame(1250.0, round((float) $rev->lines->sum('debit'), 2));
        $this->assertSame(1250.0, round((float) $rev->lines->sum('credit'), 2));

        // Repeated idempotent request returns identical cached response without duplicating
        $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/accounting/ledger/{$manualJeId}/reverse", [
                'reason' => 'Wrong expense amount entered',
                'reversal_date' => '2036-08-02',
            ])
            ->assertStatus(201)
            ->assertJsonPath('reversal_entry.id', $revId);

        // New key on already-reversed JE is rejected (422)
        $this->withHeaders(['X-Idempotency-Key' => 'rev-manual-new-' . Str::random(8)])
            ->postJson("/api/admin/accounting/ledger/{$manualJeId}/reverse", [
                'reason' => 'Double reverse',
                'reversal_date' => '2036-08-03',
            ])->assertStatus(422);

        // Subledger-backed JE CANNOT be reversed via manual JE endpoint
        $subJe = AccountingService::postJournalEntry([
            'entry_date' => '2036-08-05',
            'reference_type' => 'Order',
            'reference_id' => 999999,
            'reference_number' => 'ORD-SUB-1',
            'narration' => 'Order sale test',
            'source_module' => 'SALES_ORDER',
            'status' => 'posted',
        ], [
            ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 500, 'credit' => 0],
            ['chart_of_account_id' => $this->revCoa->id, 'debit' => 0, 'credit' => 500],
        ]);

        $this->withHeaders(['X-Idempotency-Key' => 'rev-sub-' . Str::random(8)])
            ->postJson("/api/admin/accounting/ledger/{$subJe->id}/reverse", [
                'reason' => 'Try subledger manual reversal',
                'reversal_date' => '2036-08-06',
            ])->assertStatus(422);
    }

    public function test_year_end_close_moves_profit_to_3020_idempotently_without_distorting_reports(): void
    {
        Sanctum::actingAs($this->fiscalAdmin, ['admin:access']);

        // Create two sequential future fiscal years: FY1 (2038-2039) & FY2 (2039-2040)
        $fy1Res = $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2038-2039',
            'start_date' => '2038-07-01',
            'end_date' => '2039-06-30',
        ])->assertStatus(201);
        $fy1Id = $fy1Res->json('fiscal_year.id');
        $fy1Periods = $fy1Res->json('fiscal_year.periods');

        $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2039-2040',
            'start_date' => '2039-07-01',
            'end_date' => '2040-06-30',
        ])->assertStatus(201);

        // Post FY1 operational transactions:
        // Initial Equity: Dr Bank 50,000 / Cr 3010 Owner Capital 50,000
        AccountingService::postJournalEntry([
            'entry_date' => '2038-07-05',
            'reference_type' => 'Manual',
            'narration' => 'Owner capital',
            'source_module' => 'MANUAL',
        ], [
            ['chart_of_account_id' => $this->bankCoa->id, 'debit' => 50000, 'credit' => 0],
            ['chart_of_account_id' => $this->equityCoa->id, 'debit' => 0, 'credit' => 50000],
        ]);

        // Revenue: Dr Cash 10,000 / Cr 4010 Sales 10,000
        AccountingService::postJournalEntry([
            'entry_date' => '2038-11-15',
            'reference_type' => 'Manual',
            'narration' => 'FY1 Sales',
            'source_module' => 'MANUAL',
        ], [
            ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 10000, 'credit' => 0],
            ['chart_of_account_id' => $this->revCoa->id, 'debit' => 0, 'credit' => 10000],
        ]);

        // COGS + OPEX: Dr 5010 3,000 + Dr 6010 1,500 / Cr Cash 4,500 -> FY1 Net Income = 5,500
        AccountingService::postJournalEntry([
            'entry_date' => '2039-02-20',
            'reference_type' => 'Manual',
            'narration' => 'FY1 Costs & Rent',
            'source_module' => 'MANUAL',
        ], [
            ['chart_of_account_id' => $this->cogsCoa->id, 'debit' => 3000, 'credit' => 0],
            ['chart_of_account_id' => $this->expCoa->id, 'debit' => 1500, 'credit' => 0],
            ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 0, 'credit' => 4500],
        ]);

        // Cannot run year-end close while months remain open
        $this->postJson("/api/admin/accounting/fiscal-years/{$fy1Id}/year-end-close")
            ->assertStatus(422);

        // Close first 11 months and soft-lock month 12 (June 2039)
        for ($i = 0; $i < 11; $i++) {
            $this->postJson("/api/admin/accounting/periods/{$fy1Periods[$i]['id']}/close")->assertStatus(200);
        }
        $this->postJson("/api/admin/accounting/periods/{$fy1Periods[11]['id']}/soft-lock")->assertStatus(200);

        // Execute Year-End Close
        $closeRes = $this->postJson("/api/admin/accounting/fiscal-years/{$fy1Id}/year-end-close")
            ->assertStatus(200)
            ->assertJsonPath('already_closed', false)
            ->assertJsonPath('fiscal_year.is_closed', true);

        $closingJeId = $closeRes->json('journal_entry.id');
        $this->assertNotNull($closingJeId);

        // Month 12 should auto-finalize to 'closed'
        $this->assertSame('closed', AccountingPeriod::findOrFail($fy1Periods[11]['id'])->status);

        // Verify 3020 Retained Earnings line equals FY1 delta (cr 10000 - deb 3000 - deb 1500 = +5500 + any seeded baseline)
        $closingLines = JournalEntry::findOrFail($closingJeId)->lines()->with('account')->get();
        $reCoa = ChartOfAccount::where('account_code', '3020')->firstOrFail();
        $reLine = $closingLines->firstWhere('chart_of_account_id', $reCoa->id);
        $this->assertNotNull($reLine);
        $this->assertGreaterThan(0, (float) $reLine->credit);

        // Repeated call to year-end-close MUST be strictly idempotent (0 duplicate JEs)
        $repeatRes = $this->postJson("/api/admin/accounting/fiscal-years/{$fy1Id}/year-end-close")
            ->assertStatus(200)
            ->assertJsonPath('already_closed', true);
        $this->assertSame($closingJeId, $repeatRes->json('fiscal_year.closing_journal_entry_id'));
        $this->assertSame(1, JournalEntry::where('reference_type', 'FiscalYearClose')->where('reference_id', $fy1Id)->count());

        // Reports for FY1 MUST NOT zero out revenue/cogs/expenses after Year-End Close, and Balance Sheet must balance!
        $reportsFy1 = $this->getJson('/api/admin/accounting/reports?period=custom&date_from=2038-07-01&date_to=2039-06-30')
            ->assertStatus(200)
            ->assertJsonPath('balance_sheet.is_balanced', true)
            ->assertJsonPath('trial_balance.is_balanced', true);

        $this->assertSame(10000.0, (float) $reportsFy1->json('income_statement.total_revenue'));
        $this->assertSame(3000.0, (float) $reportsFy1->json('income_statement.total_cogs'));
        $this->assertSame(1500.0, (float) $reportsFy1->json('income_statement.total_expenses'));
        $this->assertSame(5500.0, (float) $reportsFy1->json('income_statement.net_income'));

        // Verify Overview and Profit Report also exclude FISCAL_YEAR_CLOSE
        $overviewFy1 = $this->getJson('/api/admin/accounting/overview?period=custom&date_from=2038-07-01&date_to=2039-06-30')
            ->assertStatus(200);
        $this->assertSame(5500.0, (float) $overviewFy1->json('kpis.net_profit'));

        $profitRepFy1 = $this->getJson('/api/admin/reports/profit?start_date=2038-07-01&end_date=2039-06-30')
            ->assertStatus(200);
        $netRow = collect($profitRepFy1->json('rows'))->firstWhere('metric', 'Realized Net Operating Profit');
        $this->assertSame(5500.0, (float) ($netRow['amount'] ?? 0));

        // Verify Balance Sheet into FY2 keeps Assets == Liab + Equity without double-counting 3020
        AccountingService::postJournalEntry([
            'entry_date' => '2039-07-10',
            'reference_type' => 'Manual',
            'narration' => 'FY2 Revenue',
            'source_module' => 'MANUAL',
        ], [
            ['chart_of_account_id' => $this->cashCoa->id, 'debit' => 2000, 'credit' => 0],
            ['chart_of_account_id' => $this->revCoa->id, 'debit' => 0, 'credit' => 2000],
        ]);
        $reportsFy2 = $this->getJson('/api/admin/accounting/reports?period=custom&date_from=2039-07-01&date_to=2039-07-31')
            ->assertStatus(200)
            ->assertJsonPath('balance_sheet.is_balanced', true)
            ->assertJsonPath('trial_balance.is_balanced', true);
        $this->assertSame(2000.0, (float) $reportsFy2->json('income_statement.net_income'));

        // Reopening a month inside a closed fiscal year is blocked until the fiscal year itself is reopened
        $this->postJson("/api/admin/accounting/periods/{$fy1Periods[11]['id']}/reopen", [
            'reason' => 'Should fail while FY is closed',
        ])->assertStatus(422);

        // Reopen FY1 reverses the closing JE cleanly and preserves Balance Sheet equality
        $this->postJson("/api/admin/accounting/fiscal-years/{$fy1Id}/reopen", [
            'reason' => 'Audit adjustment needed for June',
        ])
            ->assertStatus(200)
            ->assertJsonPath('fiscal_year.is_closed', false);

        $this->assertTrue(JournalEntry::findOrFail($closingJeId)->is_reversed);
        $this->getJson('/api/admin/accounting/reports?period=custom&date_from=2038-07-01&date_to=2039-06-30')
            ->assertStatus(200)
            ->assertJsonPath('balance_sheet.is_balanced', true);

        // Re-closing FY1 creates Cycle 2 closing JE cleanly
        $recloseRes = $this->postJson("/api/admin/accounting/fiscal-years/{$fy1Id}/year-end-close")
            ->assertStatus(200)
            ->assertJsonPath('already_closed', false)
            ->assertJsonPath('fiscal_year.is_closed', true);
        $this->assertNotSame($closingJeId, $recloseRes->json('journal_entry.id'));
        $this->assertSame(2, JournalEntry::where('reference_type', 'FiscalYearClose')->where('reference_id', $fy1Id)->count());
    }
}
