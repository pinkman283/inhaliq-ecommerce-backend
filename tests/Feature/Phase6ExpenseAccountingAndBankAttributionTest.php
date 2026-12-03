<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6ExpenseAccountingAndBankAttributionTest extends TestCase
{
    use DatabaseTransactions;

    private User $expenseManager;
    private User $expenseViewer;
    private User $noAccessUser;
    private BankAccount $cashAccount;
    private BankAccount $bankAccount;
    private BankAccount $mfsAccount;

    protected function setUp(): void
    {
        parent::setUp();

        // Safeguard: strictly isolated ecommerce_test
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());

        $this->expenseManager = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'expenses.view',
                'expenses.manage',
                'accounting.view',
                'accounting.manage',
                'finance.reports_view',
            ],
        ]);

        $this->expenseViewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['expenses.view'],
        ]);

        $this->noAccessUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);

        $coa1010 = AccountingService::resolveChartOfAccount('1010');
        $coa1020 = AccountingService::resolveChartOfAccount('1020');
        $coa1030 = AccountingService::resolveChartOfAccount('1030');
        AccountingService::resolveChartOfAccount('6010');
        AccountingService::resolveChartOfAccount('6030');
        AccountingService::resolveChartOfAccount('6050');
        AccountingService::resolveChartOfAccount('6060');
        AccountingService::resolveChartOfAccount('6070');
        AccountingService::resolveChartOfAccount('6090');

        $this->cashAccount = BankAccount::where('chart_of_account_id', $coa1010->id)->where('is_active', true)->first()
            ?: BankAccount::create([
                'account_name' => 'Petty Cash Drawer',
                'account_type' => 'cash',
                'chart_of_account_id' => $coa1010->id,
                'opening_balance' => 10000,
                'current_balance' => 10000,
                'is_active' => true,
            ]);

        $this->bankAccount = BankAccount::where('chart_of_account_id', $coa1020->id)->where('is_active', true)->first()
            ?: BankAccount::create([
                'account_name' => 'City Bank Main',
                'account_type' => 'bank',
                'chart_of_account_id' => $coa1020->id,
                'opening_balance' => 50000,
                'current_balance' => 50000,
                'is_active' => true,
            ]);

        $this->mfsAccount = BankAccount::where('chart_of_account_id', $coa1030->id)->where('is_active', true)->first()
            ?: BankAccount::create([
                'account_name' => 'bKash Wallet',
                'account_type' => 'mfs',
                'chart_of_account_id' => $coa1030->id,
                'opening_balance' => 15000,
                'current_balance' => 15000,
                'is_active' => true,
            ]);
    }

    public function test_category_coa_mapping_validation_audit_and_office_fix(): void
    {
        Sanctum::actingAs($this->noAccessUser, ['admin:access']);
        $this->getJson('/api/admin/expense-categories')->assertStatus(403);

        Sanctum::actingAs($this->expenseViewer, ['admin:access']);
        $this->getJson('/api/admin/expense-categories')->assertStatus(200);
        $this->postJson('/api/admin/expense-categories', ['name' => 'X', 'code' => 'XX'])->assertStatus(403);

        Sanctum::actingAs($this->expenseManager, ['admin:access']);

        // Verified OFC category points to 6090 (not 6010 Rent!)
        $catsRes = $this->getJson('/api/admin/expense-categories')->assertStatus(200);
        $ofcCat = collect($catsRes->json())->firstWhere('code', 'OFC');
        if ($ofcCat) {
            $this->assertSame('6090', $ofcCat['chart_of_account']['account_code']);
        }

        // Cannot map an expense category to Asset (1010) or Revenue (4010)
        $asset1010 = ChartOfAccount::where('account_code', '1010')->firstOrFail();
        $this->postJson('/api/admin/expense-categories', [
            'name' => 'Bad Category',
            'code' => 'BAD-' . Str::random(3),
            'chart_of_account_id' => $asset1010->id,
        ])->assertStatus(422);

        // Create custom category mapped to 6060 Software
        $coa6060 = ChartOfAccount::where('account_code', '6060')->firstOrFail();
        $coa6070 = ChartOfAccount::where('account_code', '6070')->firstOrFail();

        $createCat = $this->postJson('/api/admin/expense-categories', [
            'name' => 'Cloud Infra ' . Str::random(4),
            'code' => 'CLD' . strtoupper(Str::random(3)),
            'chart_of_account_id' => $coa6060->id,
        ])->assertStatus(201);

        $catId = (int) $createCat->json('category.id');
        $this->assertSame('6060', $createCat->json('category.chart_of_account.account_code'));

        // Record historical expense under 6060
        $exp1Res = $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $catId,
            'title' => 'AWS March',
            'amount' => 450.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'status' => 'recorded',
        ])->assertStatus(201);

        $je1 = JournalEntry::with('lines.account')->findOrFail($exp1Res->json('expense.journal_entry_id'));
        $deb1 = $je1->lines->firstWhere('debit', '>', 0);
        $this->assertSame('6060', $deb1->account->account_code);

        // Update category mapping to 6070 -> AuditLog recorded, historical JE untouched!
        $this->putJson("/api/admin/expense-categories/{$catId}", [
            'chart_of_account_id' => $coa6070->id,
        ])->assertStatus(200)->assertJsonPath('category.chart_of_account.account_code', '6070');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'expense_category.updated',
            'entity_type' => 'ExpenseCategory',
            'entity_id' => $catId,
        ]);

        // Historical JE 1 still points to 6060!
        $this->assertSame('6060', $je1->fresh('lines.account')->lines->firstWhere('debit', '>', 0)->account->account_code);

        // Future expense under updated category hits 6070
        $exp2Res = $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $catId,
            'title' => 'Gateway Fee',
            'amount' => 120.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'mobile_money',
            'bank_account_id' => $this->mfsAccount->id,
            'status' => 'recorded',
        ])->assertStatus(201);

        $je2 = JournalEntry::with('lines.account')->findOrFail($exp2Res->json('expense.journal_entry_id'));
        $this->assertSame('6070', $je2->lines->firstWhere('debit', '>', 0)->account->account_code);
        $this->assertSame('1030', $je2->lines->firstWhere('credit', '>', 0)->account->account_code);
    }

    public function test_bank_account_attribution_immutability_draft_stats_and_cancellation_reversal(): void
    {
        Sanctum::actingAs($this->expenseManager, ['admin:access']);

        $coa6050 = ChartOfAccount::where('account_code', '6050')->firstOrFail();
        $cat = ExpenseCategory::create([
            'name' => 'Power & Net ' . Str::random(4),
            'code' => 'PWR' . strtoupper(Str::random(3)),
            'chart_of_account_id' => $coa6050->id,
            'is_active' => true,
        ]);

        // Inactive bank account rejected cleanly (422)
        $inactiveBank = BankAccount::create([
            'account_name' => 'Closed Vault',
            'account_type' => 'bank',
            'chart_of_account_id' => AccountingService::resolveChartOfAccount('1020')->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => false,
        ]);
        $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $cat->id,
            'title' => 'Should fail',
            'amount' => 100,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $inactiveBank->id,
            'status' => 'recorded',
        ])->assertStatus(422);

        $baselineSummary = $this->getJson('/api/admin/finance/summary?period=this_month')->assertStatus(200);
        $baselineOpex = (float) $baselineSummary->json('metrics.operating_expenses');
        $baselineExpIndex = $this->getJson('/api/admin/expenses')->assertStatus(200);
        $baselineStatsTotal = (float) $baselineExpIndex->json('stats.total_expenses');

        // Create Draft expense -> ZERO JEs, excluded from OPEX stats!
        $draftRes = $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $cat->id,
            'title' => 'Draft Fiber Bill',
            'amount' => 750.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'mobile_money',
            'bank_account_id' => $this->mfsAccount->id,
            'status' => 'draft',
        ])->assertStatus(201);

        $draftId = (int) $draftRes->json('expense.id');
        $this->assertNull($draftRes->json('expense.journal_entry_id'));
        $this->assertSame($baselineOpex, (float) $this->getJson('/api/admin/finance/summary?period=this_month')->json('metrics.operating_expenses'));
        $this->assertSame($baselineStatsTotal, (float) $this->getJson('/api/admin/expenses')->json('stats.total_expenses'));

        // Promote Draft -> Recorded (with explicit MFS account 1030)
        AccountingService::syncBankBalances();
        $mfsBalanceBefore = (float) $this->mfsAccount->fresh()->current_balance;

        $postRes = $this->putJson("/api/admin/expenses/{$draftId}", [
            'status' => 'recorded',
        ])->assertStatus(200);

        $jeId = (int) $postRes->json('expense.journal_entry.id');
        $this->assertGreaterThan(0, $jeId);
        $je = JournalEntry::with('lines.account')->findOrFail($jeId);
        $this->assertSame('6050', $je->lines->firstWhere('debit', '>', 0)->account->account_code);
        $this->assertSame('1030', $je->lines->firstWhere('credit', '>', 0)->account->account_code);

        // Bank balance decreased by 750.00 and reports updated
        $this->assertEquals(round($mfsBalanceBefore - 750.00, 2), (float) $this->mfsAccount->fresh()->current_balance);
        $this->assertEquals(round($baselineOpex + 750.00, 2), (float) $this->getJson('/api/admin/finance/summary?period=this_month')->json('metrics.operating_expenses'));

        // Immutability: cannot alter bank_account_id or amount once posted
        $this->putJson("/api/admin/expenses/{$draftId}", [
            'bank_account_id' => $this->bankAccount->id,
        ])->assertStatus(422);
        $this->putJson("/api/admin/expenses/{$draftId}", [
            'amount' => 999.00,
        ])->assertStatus(422);

        // Cancel idempotently -> posts reversal JE and restores bank balance
        $cancelKey = 'exp-cancel-' . Str::random(8);
        $cancelRes = $this->withHeaders(['X-Idempotency-Key' => $cancelKey])
            ->postJson("/api/admin/expenses/{$draftId}/cancel", [
                'reason' => 'Duplicate entry',
            ])->assertStatus(200);

        $revJeId = (int) $cancelRes->json('expense.reversal_journal_entry.id');
        $this->assertGreaterThan(0, $revJeId);
        $this->assertEquals($mfsBalanceBefore, (float) $this->mfsAccount->fresh()->current_balance);

        // Repeated idempotent cancel returns identical result cleanly
        $this->withHeaders(['X-Idempotency-Key' => $cancelKey])
            ->postJson("/api/admin/expenses/{$draftId}/cancel", [
                'reason' => 'Duplicate entry',
            ])->assertStatus(200)
            ->assertJsonPath('expense.reversal_journal_entry.id', $revJeId);
    }

    public function test_expense_idempotency_and_closed_period_protection(): void
    {
        Sanctum::actingAs($this->expenseManager, ['admin:access']);

        $coa6010 = ChartOfAccount::where('account_code', '6010')->firstOrFail();
        $cat = ExpenseCategory::create([
            'name' => 'Showroom Rent ' . Str::random(4),
            'code' => 'SHW' . strtoupper(Str::random(3)),
            'chart_of_account_id' => $coa6010->id,
            'is_active' => true,
        ]);

        // 1. Idempotency check on POST /expenses
        $idemKey = 'exp-create-' . Str::random(8);
        $payload = [
            'expense_category_id' => $cat->id,
            'title' => 'Warehouse Rent',
            'amount' => 2500.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'status' => 'recorded',
        ];

        $r1 = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/expenses', $payload)->assertStatus(201);
        $r2 = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/expenses', $payload)->assertStatus(201);

        $this->assertSame($r1->json('expense.id'), $r2->json('expense.id'));
        $this->assertSame(1, JournalEntry::where('reference_type', 'Expense')->where('reference_id', $r1->json('expense.id'))->count());

        // Conflicting payload with same key returns 409
        $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/expenses', array_merge($payload, ['amount' => 9999.00]))
            ->assertStatus(409);

        // 2. Closed period blocks store AND cancel dated in closed period
        $fyRes = $this->postJson('/api/admin/accounting/fiscal-years', [
            'name' => 'FY 2041-2042',
            'start_date' => '2041-07-01',
            'end_date' => '2042-06-30',
        ])->assertStatus(201);

        $julyId = $fyRes->json('fiscal_year.periods.0.id');
        // Record in July while open
        $expInJuly = $this->withHeaders(['X-Idempotency-Key' => 'exp-jul-' . Str::random(8)])
            ->postJson('/api/admin/expenses', array_merge($payload, ['expense_date' => '2041-07-10']))
            ->assertStatus(201);

        // Close July 2041
        $this->postJson("/api/admin/accounting/periods/{$julyId}/close")->assertStatus(200);

        // New expense in closed July fails without creating Expense row
        $beforeCount = Expense::count();
        $this->withHeaders(['X-Idempotency-Key' => 'exp-jul-fail-' . Str::random(8)])
            ->postJson('/api/admin/expenses', array_merge($payload, ['expense_date' => '2041-07-15']))
            ->assertStatus(422);
        $this->assertSame($beforeCount, Expense::count());

        // Cancelling July expense with reversal_date inside closed July fails (422)
        $this->withHeaders(['X-Idempotency-Key' => 'exp-rev-fail-' . Str::random(8)])
            ->postJson("/api/admin/expenses/{$expInJuly->json('expense.id')}/cancel", [
                'reason' => 'Closed month attempt',
                'reversal_date' => '2041-07-20',
            ])->assertStatus(422);

        // Cancelling July expense on OPEN August 2041 succeeds cleanly
        $this->withHeaders(['X-Idempotency-Key' => 'exp-rev-ok-' . Str::random(8)])
            ->postJson("/api/admin/expenses/{$expInJuly->json('expense.id')}/cancel", [
                'reason' => 'Adjusted in next open month',
                'reversal_date' => '2041-08-05',
            ])->assertStatus(200)
            ->assertJsonPath('expense.status', 'cancelled');
    }
}
