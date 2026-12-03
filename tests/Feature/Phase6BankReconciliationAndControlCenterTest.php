<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationMatch;
use App\Models\ReconciliationSession;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6BankReconciliationAndControlCenterTest extends TestCase
{
    use DatabaseTransactions;

    private User $accountant;
    private User $viewOnlyUser;
    private User $noAcctUser;
    private ChartOfAccount $testBankCoa;
    private BankAccount $testBankAccount;
    private ChartOfAccount $equityCoa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());

        $this->accountant = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'accounting.view',
                'accounting.manage',
                'finance.reports_view',
            ],
        ]);

        $this->viewOnlyUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view'],
        ]);

        $this->noAcctUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);

        AccountingService::resolveChartOfAccount('4040');
        AccountingService::resolveChartOfAccount('6070');
        $this->equityCoa = AccountingService::resolveChartOfAccount('3010');

        $uniqueCode = '109' . rand(1, 9);
        $this->testBankCoa = ChartOfAccount::firstOrCreate(
            ['account_code' => $uniqueCode],
            [
                'account_name' => 'Phase 6.2 Test Bank ' . Str::random(4),
                'account_type' => 'asset',
                'is_active' => true,
            ]
        );

        $this->testBankAccount = BankAccount::create([
            'account_name' => 'Test Checking ' . Str::random(4),
            'account_number' => 'CHK-' . rand(100000, 999999),
            'bank_name' => 'City Bank Test',
            'account_type' => 'bank',
            'chart_of_account_id' => $this->testBankCoa->id,
            'opening_balance' => 1000.00,
            'current_balance' => 1000.00,
            'is_active' => true,
        ]);
    }

    private function postManualBankEntry(string $date, string $direction, float $amount, string $memo): JournalEntryLine
    {
        $je = JournalEntry::create([
            'entry_number' => 'JE-T62-' . strtoupper(Str::random(8)),
            'entry_date' => $date,
            'reference_type' => 'TestBankTx',
            'reference_number' => 'REF-' . strtoupper(Str::random(5)),
            'narration' => $memo,
            'total_debit' => $amount,
            'total_credit' => $amount,
            'status' => 'posted',
            'created_by_user_id' => $this->accountant->id,
        ]);

        $bankLine = JournalEntryLine::create([
            'journal_entry_id' => $je->id,
            'chart_of_account_id' => $this->testBankCoa->id,
            'debit' => $direction === 'debit' ? $amount : 0.00,
            'credit' => $direction === 'credit' ? $amount : 0.00,
            'memo' => $memo,
        ]);

        JournalEntryLine::create([
            'journal_entry_id' => $je->id,
            'chart_of_account_id' => $this->equityCoa->id,
            'debit' => $direction === 'credit' ? $amount : 0.00,
            'credit' => $direction === 'debit' ? $amount : 0.00,
            'memo' => $memo,
        ]);

        AccountingService::syncBankBalances();

        return $bankLine;
    }

    public function test_phase6_2_schema_and_4040_coa_exist_on_ecommerce_test(): void
    {
        $schema = DB::getSchemaBuilder();

        $this->assertTrue($schema->hasTable('reconciliation_matches'));
        $this->assertTrue($schema->hasColumns('reconciliation_sessions', [
            'created_by_user_id',
            'reconciled_balance',
            'difference_amount',
            'erp_ledger_balance',
            'import_hash',
            'reopened_at',
            'reopened_by_user_id',
            'reopen_reason',
        ]));
        $this->assertTrue($schema->hasColumns('reconciliation_items', [
            'matched_amount',
            'external_line_hash',
            'adjustment_journal_entry_id',
        ]));

        $coa4040 = ChartOfAccount::where('account_code', '4040')->first();
        $this->assertNotNull($coa4040);
        $this->assertSame('revenue', $coa4040->account_type);
    }

    public function test_rbac_blocks_unauthorized_and_view_only_users_from_mutations(): void
    {
        Sanctum::actingAs($this->noAcctUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(403);
        $this->getJson('/api/admin/accounting/reconciliation/sessions')->assertStatus(403);

        Sanctum::actingAs($this->viewOnlyUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->getJson('/api/admin/accounting/reconciliation/sessions')->assertStatus(200);
        $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2031-05-01',
            'statement_end_date' => '2031-05-31',
            'opening_balance' => 1000,
            'closing_balance' => 1000,
        ])->assertStatus(403);
    }

    public function test_session_csv_import_duplicate_handling_and_strict_proof_verification(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $this->postManualBankEntry('2031-05-05', 'debit', 5000.00, 'Customer deposit #1');
        $this->postManualBankEntry('2031-05-10', 'credit', 1200.00, 'Supplier payment #1');

        // Expected ending balance = 1000 + 5000 - 1200 = 4800
        $res = $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2031-05-01',
            'statement_end_date' => '2031-05-31',
            'opening_balance' => 1000.00,
            'closing_balance' => 4800.00,
        ]);
        $res->assertStatus(200)->assertJsonPath('success', true);
        $sessionId = $res->json('session.id');
        $this->assertStringStartsWith('BREC-', $res->json('session.session_number'));
        $this->assertEquals(3800.00, (float) $res->json('session.difference_amount'));
        $this->assertEquals(4800.00, (float) $res->json('session.erp_ledger_balance'));

        // Import CSV with two legitimate identical same-day fees + the two main transactions
        $csv = implode("\n", [
            'Date,Description,Reference,Money In,Money Out',
            '2031-05-05,Customer Deposit,DEP-1,5000.00,0',
            '2031-05-10,Supplier Payout,PAY-1,0,1200.00',
            '2031-05-15,SMS Alert Fee,FEE,0,50.00',
            '2031-05-15,SMS Alert Fee,FEE,0,50.00',
        ]);

        $impRes = $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import-csv", [
            'csv_content' => $csv,
        ]);
        $impRes->assertStatus(200)
            ->assertJsonPath('imported', 4)
            ->assertJsonPath('skipped', 0);

        // Duplicate exact CSV upload must be rejected (422)
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import-csv", [
            'csv_content' => $csv,
        ])->assertStatus(422);

        // 100% duplicate manual re-import rejects cleanly (422), while mixed batch skips the 4 duplicates & adds the 1 new row
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import", [
            'lines' => [
                ['date' => '2031-05-05', 'description' => 'Customer Deposit', 'reference' => 'DEP-1', 'direction' => 'debit', 'amount' => 5000.00],
                ['date' => '2031-05-10', 'description' => 'Supplier Payout', 'reference' => 'PAY-1', 'direction' => 'credit', 'amount' => 1200.00],
                ['date' => '2031-05-15', 'description' => 'SMS Alert Fee', 'reference' => 'FEE', 'direction' => 'credit', 'amount' => 50.00],
                ['date' => '2031-05-15', 'description' => 'SMS Alert Fee', 'reference' => 'FEE', 'direction' => 'credit', 'amount' => 50.00],
            ],
        ])->assertStatus(422);

        $mixedDup = $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import", [
            'lines' => [
                ['date' => '2031-05-05', 'description' => 'Customer Deposit', 'reference' => 'DEP-1', 'direction' => 'debit', 'amount' => 5000.00],
                ['date' => '2031-05-15', 'description' => 'SMS Alert Fee', 'reference' => 'FEE', 'direction' => 'credit', 'amount' => 50.00],
                ['date' => '2031-05-18', 'description' => 'Card Refund Extra', 'reference' => 'EXT-1', 'direction' => 'credit', 'amount' => 10.00],
            ],
        ]);
        $mixedDup->assertStatus(200)->assertJsonPath('imported', 1)->assertJsonPath('skipped', 2);

        $session = ReconciliationSession::with('items')->findOrFail($sessionId);
        $stmtDeposit = $session->items->firstWhere('reference_number', 'DEP-1');
        $bookDeposit = $session->items->where('item_type', 'ledger_line')->firstWhere('direction', 'debit');

        // Partial completion check: match only deposit -> difference is -1200.00, must refuse completion!
        $this->postJson('/api/admin/accounting/reconciliation/bank-match', [
            'session_id' => $sessionId,
            'statement_item_id' => $stmtDeposit->id,
            'ledger_item_id' => $bookDeposit->id,
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 6000)
            ->assertJsonPath('session.difference_amount', -1200);

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")
            ->assertStatus(422);

        // Match payout too -> closing = 4800, reconciled = 4800, difference = 0 -> complete succeeds
        $stmtPayout = $session->items->firstWhere('reference_number', 'PAY-1');
        $bookPayout = $session->items->where('item_type', 'ledger_line')->firstWhere('direction', 'credit');

        $this->postJson('/api/admin/accounting/reconciliation/bank-match', [
            'session_id' => $sessionId,
            'statement_item_id' => $stmtPayout->id,
            'ledger_item_id' => $bookPayout->id,
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 4800)
            ->assertJsonPath('session.difference_amount', 0);

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")
            ->assertStatus(200)
            ->assertJsonPath('session.status', 'reconciled');
    }

    public function test_direction_mismatch_partial_split_unmatch_and_duplicate_clearing_guard(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $gl1 = $this->postManualBankEntry('2031-06-02', 'debit', 600.00, 'Deposit Part A');
        $this->postManualBankEntry('2031-06-03', 'debit', 400.00, 'Deposit Part B');
        $this->postManualBankEntry('2031-06-04', 'credit', 250.00, 'Vendor fee');

        $sessRes = $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2031-06-01',
            'statement_end_date' => '2031-06-30',
            'opening_balance' => 1000.00,
            'closing_balance' => 2000.00,
        ])->assertStatus(200);
        $sessionId = $sessRes->json('session.id');

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import", [
            'lines' => [
                ['date' => '2031-06-03', 'description' => 'Combined Batch Deposit', 'direction' => 'debit', 'amount' => 1000.00],
            ],
        ])->assertStatus(200);

        $session = ReconciliationSession::with('items')->findOrFail($sessionId);
        $stmtCombined = $session->items->firstWhere('item_type', 'statement_line');
        $bookCredit = $session->items->where('item_type', 'ledger_line')->firstWhere('direction', 'credit');
        $bookDepA = $session->items->firstWhere('journal_entry_line_id', $gl1->id);
        $bookDepB = $session->items->where('item_type', 'ledger_line')->where('direction', 'debit')->where('id', '!=', $bookDepA->id)->first();

        // 1. Direction mismatch must fail with 422
        $this->postJson('/api/admin/accounting/reconciliation/bank-match', [
            'session_id' => $sessionId,
            'statement_item_id' => $stmtCombined->id,
            'ledger_item_id' => $bookCredit->id,
        ])->assertStatus(422);

        // 2. Partial match 600 + 400 = 1000 against combined bank line
        $this->postJson('/api/admin/accounting/reconciliation/bank-match', [
            'session_id' => $sessionId,
            'statement_item_id' => $stmtCombined->id,
            'ledger_item_id' => $bookDepA->id,
            'amount' => 600.00,
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 1600);

        $matchBRes = $this->postJson('/api/admin/accounting/reconciliation/bank-match', [
            'session_id' => $sessionId,
            'statement_item_id' => $stmtCombined->id,
            'ledger_item_id' => $bookDepB->id,
            'amount' => 400.00,
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 2000)
            ->assertJsonPath('session.difference_amount', 0);

        $matchIdA = collect($matchBRes->json('session.matches'))->firstWhere('ledger_item_id', $bookDepA->id)['id'];

        // 3. Another session for the same bank must NOT pull already-cleared GL line $gl1
        $otherSess = $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2031-06-01',
            'statement_end_date' => '2031-07-05',
            'opening_balance' => 1000.00,
            'closing_balance' => 2000.00,
        ])->assertStatus(200);
        $otherLedgerIds = collect($otherSess->json('session.items'))
            ->where('item_type', 'ledger_line')
            ->pluck('journal_entry_line_id')
            ->all();
        $this->assertNotContains($gl1->id, $otherLedgerIds);

        // 4. Unmatch restores difference cleanly
        $this->postJson('/api/admin/accounting/reconciliation/bank-unmatch', [
            'session_id' => $sessionId,
            'match_id' => $matchIdA,
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 1400)
            ->assertJsonPath('session.difference_amount', 600);
    }

    public function test_dispute_adjustments_period_lock_idempotency_complete_reopen_and_reverse(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        // Create an open fiscal year & closed month in 2032 for period-lock test
        $fy = FiscalYear::create([
            'name' => 'FY 2032 Recon Test',
            'start_date' => '2032-01-01',
            'end_date' => '2032-12-31',
            'status' => 'open',
            'is_current' => false,
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $fy->id,
            'period_name' => 'January 2032',
            'period_number' => 1,
            'start_date' => '2032-01-01',
            'end_date' => '2032-01-31',
            'status' => 'closed',
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $fy->id,
            'period_name' => 'February 2032',
            'period_number' => 2,
            'start_date' => '2032-02-01',
            'end_date' => '2032-02-29',
            'status' => 'open',
        ]);

        // Opening 1000, -150 bank fee, +400 interest -> expected ending = 1250
        $sessRes = $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2032-02-01',
            'statement_end_date' => '2032-02-29',
            'opening_balance' => 1000.00,
            'closing_balance' => 1250.00,
        ])->assertStatus(200);
        $sessionId = $sessRes->json('session.id');

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import", [
            'lines' => [
                ['date' => '2032-02-10', 'description' => 'Monthly Account Charge', 'direction' => 'credit', 'amount' => 150.00],
                ['date' => '2032-02-28', 'description' => 'Savings Interest Paid', 'direction' => 'debit', 'amount' => 400.00],
            ],
        ])->assertStatus(200);

        $session = ReconciliationSession::with('items')->findOrFail($sessionId);
        $feeItem = $session->items->firstWhere('description', 'Monthly Account Charge');
        $intItem = $session->items->firstWhere('description', 'Savings Interest Paid');

        // Flag fee item -> must block posting & completion until cleared
        $this->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/dispute", [
            'session_id' => $sessionId,
            'disputed' => true,
            'notes' => 'Checking bank contract',
        ])->assertStatus(200);

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")
            ->assertStatus(422);

        $this->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/dispute", [
            'session_id' => $sessionId,
            'disputed' => false,
        ])->assertStatus(200);

        // Closed period rejection on January 2032
        $this->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/adjust", [
            'session_id' => $sessionId,
            'adjustment_type' => 'bank_fee',
            'entry_date' => '2032-01-15',
            'memo' => 'Closed month attempt',
        ])->assertStatus(422);

        // Idempotent Bank Fee adjustment in open Feb 2032 (6070 Dr 150 / Bank Cr 150)
        $idemFee = 'fee-idem-' . Str::random(8);
        $adjFee1 = $this->withHeaders(['X-Idempotency-Key' => $idemFee])
            ->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/adjust", [
                'session_id' => $sessionId,
                'adjustment_type' => 'bank_fee',
                'entry_date' => '2032-02-10',
                'memo' => 'Bank service fee',
            ])->assertStatus(200);

        $adjFee2 = $this->withHeaders(['X-Idempotency-Key' => $idemFee])
            ->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/adjust", [
                'session_id' => $sessionId,
                'adjustment_type' => 'bank_fee',
                'entry_date' => '2032-02-10',
                'memo' => 'Bank service fee',
            ])->assertStatus(200);
        $this->assertSame('true', $adjFee2->headers->get('X-Idempotency-Replayed'));

        $feeItem->refresh();
        $coa6070 = AccountingService::resolveChartOfAccount('6070');
        $feeJe = JournalEntry::with('lines')->findOrFail($feeItem->adjustment_journal_entry_id);
        $this->assertEquals(150.00, (float) $feeJe->lines->firstWhere('chart_of_account_id', $coa6070->id)->debit);
        $this->assertEquals(150.00, (float) $feeJe->lines->firstWhere('chart_of_account_id', $this->testBankCoa->id)->credit);

        // Post Interest Earned adjustment in open Feb 2032 (Bank Dr 400 / 4040 Cr 400)
        $this->postJson("/api/admin/accounting/reconciliation/items/{$intItem->id}/adjust", [
            'session_id' => $sessionId,
            'adjustment_type' => 'interest_income',
            'entry_date' => '2032-02-28',
            'memo' => 'Monthly interest',
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 1250)
            ->assertJsonPath('session.difference_amount', 0);

        // Bank balance updated cleanly: 1000 - 150 + 400 = 1250
        $this->testBankAccount->refresh();
        $this->assertEquals(1250.00, (float) $this->testBankAccount->current_balance);

        // Complete & lock
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")
            ->assertStatus(200)
            ->assertJsonPath('session.status', 'reconciled');

        // Locked session rejects modifications
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/import", [
            'lines' => [['date' => '2032-02-28', 'direction' => 'debit', 'amount' => 10]],
        ])->assertStatus(422);

        // Reopen requires reason (422), then works with valid reason & creates AuditLog
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/reopen", [
            'reason' => '',
        ])->assertStatus(422);

        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/reopen", [
            'reason' => 'Wrong bank charge line selected',
        ])->assertStatus(200)
            ->assertJsonPath('session.status', 'in_progress')
            ->assertJsonPath('session.reopen_reason', 'Wrong bank charge line selected');

        $this->assertTrue(AuditLog::where('action', 'bank_reconciliation.reopened')->where('entity_id', $sessionId)->exists());

        // Reverse bank fee adjustment -> clears adjustment_journal_entry_id & increases difference back to -150 (1400 vs 1250)
        $revRes = $this->postJson("/api/admin/accounting/reconciliation/items/{$feeItem->id}/reverse-adjustment", [
            'session_id' => $sessionId,
            'reason' => 'Fee belongs to next month',
            'reversal_date' => '2032-02-11',
        ]);
        $revRes->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 1400)
            ->assertJsonPath('session.difference_amount', -150);

        $feeItem->refresh();
        $this->assertNull($feeItem->adjustment_journal_entry_id);
        $this->assertSame('unmatched', $feeItem->status);
    }

    public function test_control_center_status_returns_all_channels_1120_cod_and_2020_advances(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $before = $this->getJson('/api/admin/accounting/reconciliation/status')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $channels = $before->json('channels');
        $this->assertArrayHasKey('accounts_receivable', $channels);
        $this->assertArrayHasKey('accounts_payable', $channels);
        $this->assertArrayHasKey('goods_received_not_invoiced', $channels);
        $this->assertArrayHasKey('supplier_advances', $channels);
        $this->assertArrayHasKey('vendor_receivables', $channels);
        $this->assertArrayHasKey('merchandise_inventory', $channels);
        $this->assertArrayHasKey('courier_cod_clearing', $channels);
        $this->assertArrayHasKey('customer_advances', $channels);

        $before1120Gl = (float) $channels['courier_cod_clearing']['gl_balance'];
        $before1120Sub = (float) $channels['courier_cod_clearing']['subledger_balance'];

        // Create an unpaid delivered COD order and post its Sale JE (debits GL 1120 COD Clearing)
        $order = Order::factory()->create([
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
            'payment_status' => 'pending',
            'subtotal' => 1500.00,
            'shipping_amount' => 0.00,
            'tax_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 1500.00,
            'cogs_amount' => 0.00,
        ]);
        AccountingService::postOrderSale($order);

        $after = $this->getJson('/api/admin/accounting/reconciliation/status')
            ->assertStatus(200);

        $after1120Gl = (float) $after->json('channels.courier_cod_clearing.gl_balance');
        $after1120Sub = (float) $after->json('channels.courier_cod_clearing.subledger_balance');

        $this->assertEqualsWithDelta(1500.00, $after1120Gl - $before1120Gl, 0.01);
        $this->assertEqualsWithDelta(1500.00, $after1120Sub - $before1120Sub, 0.01);
    }

    public function test_other_adjustment_multipart_csv_show_session_and_courier_cod_preservation(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $sessRes = $this->postJson('/api/admin/accounting/reconciliation/bank-session', [
            'bank_account_id' => $this->testBankAccount->id,
            'statement_start_date' => '2031-08-01',
            'statement_end_date' => '2031-08-31',
            'opening_balance' => 1000.00,
            'closing_balance' => 1175.00,
        ])->assertStatus(200);
        $sessionId = $sessRes->json('session.id');

        // Multipart CSV with UTF-8 BOM & space headers
        $csvBody = "\xEF\xBB\xBFDate,Description,Reference,Money In,Money Out\n"
            . "2031-08-05,Misc Bank Adjustment Out,ADJ-OUT,0,25.00\n"
            . "2031-08-10,Misc Bank Bonus In,ADJ-IN,200.00,0\n";
        $file = UploadedFile::fake()->createWithContent('statement.csv', $csvBody);

        $this->post('/api/admin/accounting/reconciliation/sessions/' . $sessionId . '/import-csv', [
            'file' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('imported', 2);

        $detail = $this->getJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}")
            ->assertStatus(200)
            ->assertJsonPath('session.id', $sessionId);

        $items = collect($detail->json('session.items'));
        $outItem = $items->firstWhere('reference_number', 'ADJ-OUT');
        $inItem = $items->firstWhere('reference_number', 'ADJ-IN');

        // Both other_adjustment branches (credit -> 6090 expense, debit -> 4040 income) must succeed cleanly
        $this->postJson("/api/admin/accounting/reconciliation/items/{$outItem['id']}/adjust", [
            'session_id' => $sessionId,
            'adjustment_type' => 'other_adjustment',
            'entry_date' => '2031-08-05',
        ])->assertStatus(200);

        $this->postJson("/api/admin/accounting/reconciliation/items/{$inItem['id']}/adjust", [
            'session_id' => $sessionId,
            'adjustment_type' => 'other_adjustment',
            'entry_date' => '2031-08-10',
        ])->assertStatus(200)
            ->assertJsonPath('session.reconciled_balance', 1175)
            ->assertJsonPath('session.difference_amount', 0);

        // Sessions list filters cleanly by type=bank
        $this->getJson('/api/admin/accounting/reconciliation/sessions?type=bank&bank_account_id=' . $this->testBankAccount->id)
            ->assertStatus(200)
            ->assertJsonFragment(['id' => $sessionId]);

        // View-only user cannot complete or reopen session
        Sanctum::actingAs($this->viewOnlyUser, ['admin:access']);
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")->assertStatus(403);
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/reopen", ['reason' => 'No permission'])->assertStatus(403);

        // Complete then confirm Courier COD settlement compatibility & no 1120 double-posting
        Sanctum::actingAs($this->accountant, ['admin:access']);
        $this->postJson("/api/admin/accounting/reconciliation/sessions/{$sessionId}/complete")->assertStatus(200);

        $beforeStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $before1120Gl = (float) $beforeStatus->json('channels.courier_cod_clearing.gl_balance');
        $before1120Sub = (float) $beforeStatus->json('channels.courier_cod_clearing.subledger_balance');

        $codOrder = Order::factory()->create([
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
            'payment_status' => 'pending',
            'subtotal' => 900.00,
            'shipping_amount' => 0.00,
            'tax_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 900.00,
            'cogs_amount' => 0.00,
        ]);
        AccountingService::postOrderSale($codOrder);

        $shipment = Shipment::create([
            'order_id' => $codOrder->id,
            'provider' => 'steadfast',
            'tracking_code' => 'TRK-' . strtoupper(Str::random(8)),
            'recipient_name' => $codOrder->customer_name ?? 'Test Recipient',
            'recipient_phone' => $codOrder->customer_phone ?? '01700000000',
            'recipient_address' => 'Dhaka, Bangladesh',
            'status' => 'delivered',
            'cod_amount' => 900.00,
            'courier_charge' => 60.00,
            'settlement_status' => 'unsettled',
        ]);

        // Settle via Courier COD endpoint (preserves type=courier_cod session & clears 1120 once)
        $settleRes = $this->postJson('/api/admin/accounting/reconciliation/courier-settlement', [
            'courier' => 'steadfast',
            'settlement_date' => '2031-08-20',
            'reference_number' => 'CSET-T62-' . Str::random(5),
            'bank_account_code' => $this->testBankCoa->account_code,
            'items' => [[
                'tracking_code' => $shipment->tracking_code,
                'order_number' => $codOrder->order_number,
                'cod_amount' => 900.00,
                'courier_charge' => 60.00,
                'net_remitted' => 840.00,
            ]],
        ]);
        $settleRes->assertStatus(201)->assertJsonPath('session.type', 'courier_cod');

        $afterStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEqualsWithDelta($before1120Gl, (float) $afterStatus->json('channels.courier_cod_clearing.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($before1120Sub, (float) $afterStatus->json('channels.courier_cod_clearing.subledger_balance'), 0.01);
    }

    public function test_customer_advances_2020_pre_delivery_order_payment_and_store_credit_parity(): void
    {
        Sanctum::actingAs($this->accountant, ['admin:access']);

        $before = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $before2020Gl = (float) $before->json('channels.customer_advances.gl_balance');
        $before2020Sub = (float) $before->json('channels.customer_advances.subledger_balance');

        // Pre-delivery online partial payment on processing order (credits GL 2020)
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        $advOrder = Order::factory()->create([
            'user_id' => $customer->id,
            'order_source' => 'website',
            'payment_method' => 'bkash',
            'order_status' => 'processing',
            'payment_status' => 'paid',
            'subtotal' => 750.00,
            'shipping_amount' => 0.00,
            'tax_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 750.00,
            'cogs_amount' => 0.00,
        ]);
        $op = $advOrder->recordPayment(750.00, 'bkash', 'full_payment', 'bkash', 'BK-' . Str::random(6), 'Online advance', $this->accountant->id);
        AccountingService::postOrderPayment($op);

        $mid = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEqualsWithDelta(750.00, (float) $mid->json('channels.customer_advances.gl_balance') - $before2020Gl, 0.01);
        $this->assertEqualsWithDelta(750.00, (float) $mid->json('channels.customer_advances.subledger_balance') - $before2020Sub, 0.01);

        // Once delivered, Sale JE debits 2020 & order drops out of unearned advances cleanly
        $advOrder->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        AccountingService::postOrderSale($advOrder->fresh());

        $after = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEqualsWithDelta($before2020Gl, (float) $after->json('channels.customer_advances.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($before2020Sub, (float) $after->json('channels.customer_advances.subledger_balance'), 0.01);
    }
}
