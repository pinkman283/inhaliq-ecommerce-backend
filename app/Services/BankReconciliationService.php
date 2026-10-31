<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\JournalEntryLine;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BankReconciliationService
{
    protected AccountingService $accountingService;

    public function __construct(AccountingService $accountingService)
    {
        $this->accountingService = $accountingService;
    }

    /**
     * Start or Retrieve a Bank Reconciliation Session
     */
    public function getOrCreateSession(int $bankAccountId, string $statementDate, float $statementEndingBalance, ?User $user = null): ReconciliationSession
    {
        $bankAccount = BankAccount::findOrFail($bankAccountId);

        $session = ReconciliationSession::firstOrCreate(
            [
                'bank_account_id' => $bankAccount->id,
                'period_end' => $statementDate,
                'reconciliation_type' => 'bank_statement',
                'status' => 'in_progress',
            ],
            [
                'session_number' => 'BREC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'period_start' => now()->startOfMonth()->toDateString(),
                'statement_ending_balance' => $statementEndingBalance,
                'ledger_ending_balance' => (float) $bankAccount->current_balance,
                'difference_amount' => round($statementEndingBalance - (float) $bankAccount->current_balance, 2),
                'notes' => "Reconciliation for {$bankAccount->account_name} ({$bankAccount->account_number}) as of {$statementDate}",
                'created_by_user_id' => $user?->id,
            ]
        );

        return $session;
    }

    /**
     * Match a Ledger Journal Entry Line with a Bank Statement Item
     */
    public function matchItem(int $sessionId, int $journalEntryLineId, float $statementAmount, ?string $notes = null): ReconciliationItem
    {
        $session = ReconciliationSession::findOrFail($sessionId);
        $line = JournalEntryLine::with('journalEntry')->findOrFail($journalEntryLineId);

        $ledgerAmount = (float) ($line->debit > 0 ? $line->debit : -$line->credit);
        $diff = round($statementAmount - $ledgerAmount, 2);

        $item = ReconciliationItem::create([
            'reconciliation_session_id' => $session->id,
            'journal_entry_line_id' => $line->id,
            'line_type' => 'general_ledger',
            'reference_type' => $line->journalEntry?->reference_type,
            'reference_id' => $line->journalEntry?->reference_id,
            'reference_number' => $line->journalEntry?->reference_number ?: $line->journalEntry?->entry_number,
            'transaction_date' => $line->journalEntry?->entry_date ?? now()->toDateString(),
            'statement_amount' => $statementAmount,
            'ledger_amount' => $ledgerAmount,
            'discrepancy_amount' => $diff,
            'match_status' => abs($diff) < 0.01 ? 'matched' : 'disputed',
            'notes' => $notes ?: "Matched with GL line #{$line->id}",
        ]);

        $this->recalculateSession($session);

        return $item;
    }

    /**
     * Recalculate session totals and status
     */
    public function recalculateSession(ReconciliationSession $session): void
    {
        $matchedSum = (float) $session->items()->where('match_status', 'matched')->sum('statement_amount');
        $stmtBalance = (float) $session->statement_ending_balance;
        $diff = round($stmtBalance - $matchedSum, 2);

        $isReconciled = abs($diff) < 0.01;

        $session->update([
            'reconciled_balance' => $matchedSum,
            'difference_amount' => $diff,
            'status' => $isReconciled ? 'reconciled' : 'in_progress',
            'completed_at' => $isReconciled ? now() : null,
        ]);
    }
}

