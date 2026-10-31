<?php

namespace Tests\Feature\Accounting;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

class DoubleEntryLedgerTest extends TestCase
{
    use DatabaseTransactions;

    protected AccountingService $accountingService;
    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountingService = app(AccountingService::class);
        $this->adminUser = User::where('role', 'admin')->first() ?: User::factory()->create(['role' => 'admin']);
    }

    /**
     * Test 1: Strict Zero-Tolerance Imbalance Rejection
     */
    public function test_rejects_unbalanced_journal_entry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/out of balance/');

        $this->accountingService->postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Test Unbalanced Entry',
        ], [
            [
                'account_code' => '1010',
                'debit' => 100.00,
                'credit' => 0.00,
            ],
            [
                'account_code' => '4010',
                'debit' => 0.00,
                'credit' => 90.00, // Imbalance of 10.00
            ],
        ]);
    }

    /**
     * Test 2: Balanced Double-Entry Posting Success
     */
    public function test_posts_balanced_journal_entry_successfully(): void
    {
        $uniqueKey = 'TEST-BAL-' . uniqid();

        $entry = $this->accountingService->postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Test Balanced Entry',
            'idempotency_key' => $uniqueKey,
            'source_module' => 'TEST',
        ], [
            [
                'account_code' => '1010',
                'debit' => 500.00,
                'credit' => 0.00,
            ],
            [
                'account_code' => '4010',
                'debit' => 0.00,
                'credit' => 500.00,
            ],
        ]);

        $this->assertNotNull($entry->id);
        $this->assertEquals($uniqueKey, $entry->idempotency_key);
        $this->assertEquals(500.00, (float) $entry->lines()->sum('debit'));
        $this->assertEquals(500.00, (float) $entry->lines()->sum('credit'));
    }

    /**
     * Test 3: Idempotency Protection Prevents Duplicate Postings
     */
    public function test_idempotency_key_prevents_duplicate_posting(): void
    {
        $uniqueKey = 'TEST-IDEMP-' . uniqid();

        $entry1 = $this->accountingService->postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Original Entry',
            'idempotency_key' => $uniqueKey,
        ], [
            ['account_code' => '1010', 'debit' => 250.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 250.00],
        ]);

        $entry2 = $this->accountingService->postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Duplicate Attempt',
            'idempotency_key' => $uniqueKey,
        ], [
            ['account_code' => '1010', 'debit' => 250.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 250.00],
        ]);

        $this->assertEquals($entry1->id, $entry2->id);
        $this->assertEquals(1, JournalEntry::where('idempotency_key', $uniqueKey)->count());
    }

    /**
     * Test 4: Immutable Journal Entry Reversal
     */
    public function test_reversal_creates_exact_counter_entry(): void
    {
        $original = $this->accountingService->postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Entry to Reverse',
        ], [
            ['account_code' => '1010', 'debit' => 750.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 750.00],
        ]);

        $reversal = $this->accountingService->reverseJournalEntry($original, 'Customer check bounced', $this->adminUser->id);

        $original->refresh();
        $this->assertTrue((bool) $original->is_reversed);
        $this->assertEquals($reversal->id, $original->reversal_entry_id);

        $this->assertEquals(750.00, (float) $reversal->lines()->sum('debit'));
        $this->assertEquals(750.00, (float) $reversal->lines()->sum('credit'));

        // Check line inversion
        $cashLine = $reversal->lines()->whereHas('account', fn($q) => $q->where('account_code', '1010'))->first();
        $this->assertEquals(750.00, (float) $cashLine->credit);
        $this->assertEquals(0.00, (float) $cashLine->debit);
    }

    /**
     * Test 5: Period Lock Guard Blocks Backdating to Closed Periods
     */
    public function test_period_lock_guard_blocks_closed_period(): void
    {
        $fy = FiscalYear::firstOrCreate(
            ['name' => 'FY 2024-2025'],
            ['start_date' => '2024-07-01', 'end_date' => '2025-06-30', 'is_closed' => true]
        );

        AccountingPeriod::firstOrCreate(
            ['fiscal_year_id' => $fy->id, 'period_number' => 1],
            ['period_name' => 'July 2024', 'start_date' => '2024-07-01', 'end_date' => '2024-07-31', 'status' => 'closed', 'is_locked' => true]
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/LOCKED and CLOSED/');

        $this->accountingService->postJournalEntry([
            'entry_date' => '2024-07-15',
            'narration' => 'Backdated Attempt to Closed Period',
        ], [
            ['account_code' => '1010', 'debit' => 100.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 100.00],
        ]);
    }
}
