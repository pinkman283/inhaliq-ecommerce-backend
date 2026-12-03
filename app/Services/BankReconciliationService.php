<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationMatch;
use App\Models\ReconciliationSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BankReconciliationService
{
    /**
     * Create or resume an open Bank Reconciliation Session for a BankAccount and statement window.
     */
    public function createOrLoadSession(
        int $bankAccountId,
        string $statementStartDate,
        string $statementEndDate,
        float $openingBalance,
        float $closingBalance,
        ?User $user = null,
        ?string $notes = null
    ): ReconciliationSession {
        $startStr = Carbon::parse($statementStartDate)->toDateString();
        $endStr = Carbon::parse($statementEndDate)->toDateString();

        if ($endStr < $startStr) {
            throw new InvalidArgumentException("Statement end date must be on or after the start date.");
        }

        return DB::transaction(function () use ($bankAccountId, $startStr, $endStr, $openingBalance, $closingBalance, $user, $notes) {
            $bankAccount = BankAccount::where('id', $bankAccountId)->lockForUpdate()->with('chartOfAccount')->firstOrFail();

            if (!$bankAccount->is_active) {
                throw new InvalidArgumentException("Bank account '{$bankAccount->account_name}' is inactive.");
            }
            if (!$bankAccount->chart_of_account_id) {
                throw new InvalidArgumentException("Bank account '{$bankAccount->account_name}' is not linked to an accounting COA.");
            }

            // Block creating a duplicate session when an identical window is already reconciled
            $alreadyReconciled = ReconciliationSession::where('type', 'bank')
                ->where('bank_account_id', $bankAccount->id)
                ->where('statement_start_date', $startStr)
                ->where('statement_end_date', $endStr)
                ->where('status', 'reconciled')
                ->first();

            if ($alreadyReconciled) {
                return $alreadyReconciled->load([
                    'items.adjustmentJournalEntry',
                    'items.journalEntryLine.journalEntry',
                    'matches',
                    'bankAccount.chartOfAccount',
                ]);
            }

            // Resume existing open draft/in_progress session for the same bank + window
            $session = ReconciliationSession::where('type', 'bank')
                ->where('bank_account_id', $bankAccount->id)
                ->where('statement_start_date', $startStr)
                ->where('statement_end_date', $endStr)
                ->whereIn('status', ['draft', 'in_progress'])
                ->lockForUpdate()
                ->first();

            if ($session) {
                $session->update([
                    'opening_balance' => round($openingBalance, 2),
                    'closing_balance' => round($closingBalance, 2),
                    'notes' => $notes !== null ? trim($notes) : $session->notes,
                ]);
            } else {
                $sessionNumber = DocumentSequenceService::nextBankReconciliationNumber(Carbon::parse($endStr));
                $erpBalance = $this->computeErpLedgerBalanceAsOf($bankAccount, $endStr);

                $session = ReconciliationSession::create([
                    'session_number' => $sessionNumber,
                    'type' => 'bank',
                    'bank_account_id' => $bankAccount->id,
                    'chart_of_account_id' => $bankAccount->chart_of_account_id,
                    'statement_start_date' => $startStr,
                    'statement_end_date' => $endStr,
                    'opening_balance' => round($openingBalance, 2),
                    'closing_balance' => round($closingBalance, 2),
                    'reconciled_balance' => round($openingBalance, 2),
                    'difference_amount' => round($closingBalance - $openingBalance, 2),
                    'erp_ledger_balance' => $erpBalance,
                    'total_matched_debits' => 0.00,
                    'total_matched_credits' => 0.00,
                    'status' => 'draft',
                    'created_by_user_id' => $user?->id,
                    'notes' => $notes ?: "Bank statement check for {$bankAccount->account_name} ({$startStr} to {$endStr})",
                ]);

                AuditLog::log(
                    $user,
                    'bank_reconciliation.created',
                    'ReconciliationSession',
                    $session->id,
                    "Started bank reconciliation {$session->session_number} for {$bankAccount->account_name} ({$startStr} to {$endStr})."
                );
            }

            $this->syncLedgerLinesForSession($session);
            $this->recalculateSession($session);

            return $session->fresh([
                'items.adjustmentJournalEntry',
                'items.journalEntryLine.journalEntry',
                'matches',
                'bankAccount.chartOfAccount',
            ]);
        });
    }

    /**
     * Load/refresh eligible posted ERP journal entry lines for the session's bank COA
     * up to statement_end_date, excluding lines already fully matched in other sessions.
     */
    public function syncLedgerLinesForSession(ReconciliationSession $session): void
    {
        if (!$session->chart_of_account_id || $session->status === 'reconciled') {
            return;
        }

        $endStr = $session->statement_end_date->toDateString();

        $glLines = JournalEntryLine::with('journalEntry')
            ->where('chart_of_account_id', $session->chart_of_account_id)
            ->whereHas('journalEntry', function ($q) use ($endStr) {
                $q->where('status', 'posted')
                    ->whereDate('entry_date', '<=', $endStr);
            })
            ->orderBy('id')
            ->get();

        // Determine amounts already matched in OTHER active/reconciled sessions to prevent duplicate clearing
        $usedElsewhere = ReconciliationMatch::query()
            ->where('reconciliation_session_id', '!=', $session->id)
            ->whereNotNull('journal_entry_line_id')
            ->whereHas('session', fn ($q) => $q->whereIn('status', ['draft', 'in_progress', 'reconciled']))
            ->selectRaw('journal_entry_line_id, SUM(matched_amount) as total_used')
            ->groupBy('journal_entry_line_id')
            ->pluck('total_used', 'journal_entry_line_id');

        $existingByLineId = ReconciliationItem::where('reconciliation_session_id', $session->id)
            ->where('item_type', 'ledger_line')
            ->whereNotNull('journal_entry_line_id')
            ->pluck('id', 'journal_entry_line_id');

        foreach ($glLines as $glLine) {
            if (isset($existingByLineId[$glLine->id])) {
                continue;
            }

            $isDebit = (float) $glLine->debit > 0;
            $lineAmount = round($isDebit ? (float) $glLine->debit : (float) $glLine->credit, 2);
            if ($lineAmount <= 0) {
                continue;
            }

            $usedAmt = round((float) ($usedElsewhere[$glLine->id] ?? 0), 2);
            if ($usedAmt >= $lineAmount - 0.009) {
                // Already fully cleared in another reconciliation session
                continue;
            }

            ReconciliationItem::create([
                'reconciliation_session_id' => $session->id,
                'item_type' => 'ledger_line',
                'transaction_date' => $glLine->journalEntry?->entry_date?->toDateString() ?? $endStr,
                'reference_number' => $glLine->journalEntry?->reference_number ?: $glLine->journalEntry?->entry_number,
                'description' => $glLine->memo ?: $glLine->journalEntry?->narration ?: "Entry {$glLine->journalEntry?->entry_number}",
                'amount' => $lineAmount,
                'matched_amount' => 0.00,
                'direction' => $isDebit ? 'debit' : 'credit',
                'journal_entry_line_id' => $glLine->id,
                'status' => 'unmatched',
            ]);
        }
    }

    /**
     * Import bank statement lines (from normalized CSV or manual entries) with duplicate detection.
     *
     * @param  array<int, array{date: string, description: string, reference?: ?string, direction?: string, amount?: float, money_in?: float, money_out?: float}>  $rows
     */
    public function importStatementLines(int $sessionId, array $rows, User $actor, ?string $batchHash = null): array
    {
        if (empty($rows)) {
            throw new InvalidArgumentException("Please provide at least one bank statement line to import.");
        }

        return DB::transaction(function () use ($sessionId, $rows, $actor, $batchHash) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it before importing lines.");
            }

            if ($batchHash !== null && $session->import_hash && hash_equals($session->import_hash, $batchHash)) {
                throw new InvalidArgumentException("This statement file has already been imported into {$session->session_number}.");
            }

            $existingHashes = ReconciliationItem::where('reconciliation_session_id', $session->id)
                ->where('item_type', 'statement_line')
                ->whereNotNull('external_line_hash')
                ->pluck('external_line_hash')
                ->flip()
                ->all();

            $imported = 0;
            $skipped = 0;
            $occurrenceCounter = [];

            foreach ($rows as $index => $row) {
                $txDate = Carbon::parse($row['date'] ?? $session->statement_end_date)->toDateString();
                $desc = trim((string) ($row['description'] ?? ''));
                $ref = trim((string) ($row['reference'] ?? ($row['reference_number'] ?? '')));

                $moneyIn = round((float) ($row['money_in'] ?? 0), 2);
                $moneyOut = round((float) ($row['money_out'] ?? 0), 2);
                $dir = strtolower(trim((string) ($row['direction'] ?? '')));
                $amt = round((float) ($row['amount'] ?? 0), 2);

                if ($moneyIn > 0 && $moneyOut <= 0) {
                    $dir = 'debit';
                    $amt = $moneyIn;
                } elseif ($moneyOut > 0 && $moneyIn <= 0) {
                    $dir = 'credit';
                    $amt = $moneyOut;
                } elseif (in_array($dir, ['in', 'deposit', 'debit'], true) && $amt > 0) {
                    $dir = 'debit';
                } elseif (in_array($dir, ['out', 'withdrawal', 'credit'], true) && $amt > 0) {
                    $dir = 'credit';
                } else {
                    throw new InvalidArgumentException("Row #" . ($index + 1) . " must have either Money In > 0 or Money Out > 0.");
                }

                if ($desc === '') {
                    $desc = $dir === 'debit' ? 'Bank Deposit' : 'Bank Withdrawal';
                }

                // Track per-batch occurrence count so two legitimate identical fees in the SAME statement
                // get #1/#2 hashes, while re-importing the same CSV matches existing #1/#2 hashes cleanly.
                $baseKey = implode('|', [$txDate, strtolower($ref), strtolower($desc), $dir, number_format($amt, 2, '.', '')]);
                $occurrenceCounter[$baseKey] = ($occurrenceCounter[$baseKey] ?? 0) + 1;
                $lineHash = hash('sha256', $baseKey . '|#' . $occurrenceCounter[$baseKey]);

                if (isset($existingHashes[$lineHash])) {
                    $skipped++;
                    continue;
                }

                ReconciliationItem::create([
                    'reconciliation_session_id' => $session->id,
                    'item_type' => 'statement_line',
                    'transaction_date' => $txDate,
                    'reference_number' => $ref !== '' ? $ref : null,
                    'description' => substr($desc, 0, 255),
                    'amount' => $amt,
                    'matched_amount' => 0.00,
                    'direction' => $dir,
                    'status' => 'unmatched',
                    'external_line_hash' => $lineHash,
                ]);

                $existingHashes[$lineHash] = true;
                $imported++;
            }

            if ($imported === 0 && $skipped > 0) {
                throw new InvalidArgumentException("All {$skipped} line(s) in this statement are duplicates of already imported rows.");
            }

            if ($batchHash !== null) {
                $session->update(['import_hash' => $batchHash]);
            }
            if ($session->status === 'draft') {
                $session->update(['status' => 'in_progress']);
            }

            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.statement_imported',
                'ReconciliationSession',
                $session->id,
                "Imported {$imported} bank statement line(s) (skipped {$skipped} duplicates) into {$session->session_number}."
            );

            return [
                'imported_count' => $imported,
                'skipped_duplicate_count' => $skipped,
                'session' => $this->getSessionDetail($session->id),
            ];
        });
    }

    /**
     * Parse raw uploaded CSV text into normalized rows for importStatementLines().
     * Expected flexible headers: Date, Reference/Ref, Description/Narration, Money In/Deposit/Credit, Money Out/Withdrawal/Debit.
     */
    public function parseStatementCsv(string $csvContent): array
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
        $lines = preg_split("/\r\n|\n|\r/", trim((string) $clean));
        if (!$lines || count($lines) < 2) {
            throw new InvalidArgumentException("CSV file must include a header row and at least one transaction row.");
        }

        $header = array_map(
            fn ($h) => (string) preg_replace('/[\s\-]+/', '_', strtolower(trim((string) $h))),
            str_getcsv(array_shift($lines))
        );

        $findIdx = function (array $candidates) use ($header): ?int {
            foreach ($candidates as $c) {
                $idx = array_search($c, $header, true);
                if ($idx !== false) {
                    return (int) $idx;
                }
            }
            return null;
        };

        $dateIdx = $findIdx(['date', 'transaction_date', 'tx_date', 'posting_date']);
        $descIdx = $findIdx(['description', 'narration', 'particulars', 'details', 'memo']);
        $refIdx = $findIdx(['reference', 'reference_number', 'ref', 'trx_id', 'cheque_no']);
        $inIdx = $findIdx(['money_in', 'deposit', 'inflow', 'credit']);
        $outIdx = $findIdx(['money_out', 'withdrawal', 'outflow', 'debit']);
        $amtIdx = $findIdx(['amount']);
        $dirIdx = $findIdx(['direction', 'type']);

        if ($dateIdx === null || ($inIdx === null && $outIdx === null && $amtIdx === null)) {
            throw new InvalidArgumentException(
                "CSV header must include 'date' and either 'money_in'/'money_out' (or 'deposit'/'withdrawal', or 'amount'+'direction')."
            );
        }

        $rows = [];
        foreach ($lines as $rawLine) {
            if (trim($rawLine) === '') {
                continue;
            }
            $cols = str_getcsv($rawLine);
            $row = [
                'date' => trim((string) ($cols[$dateIdx] ?? '')),
                'description' => $descIdx !== null ? trim((string) ($cols[$descIdx] ?? '')) : 'Bank Line',
                'reference' => $refIdx !== null ? trim((string) ($cols[$refIdx] ?? '')) : null,
            ];

            $parseNum = fn ($v) => (float) preg_replace('/[^0-9.\-]/', '', (string) ($v ?? '0'));

            if ($inIdx !== null || $outIdx !== null) {
                $row['money_in'] = $inIdx !== null ? max(0, $parseNum($cols[$inIdx] ?? 0)) : 0;
                $row['money_out'] = $outIdx !== null ? max(0, $parseNum($cols[$outIdx] ?? 0)) : 0;
            } else {
                $rawAmt = $parseNum($cols[$amtIdx] ?? 0);
                $rawDir = $dirIdx !== null ? strtolower(trim((string) ($cols[$dirIdx] ?? ''))) : '';
                if ($rawDir !== '') {
                    $row['direction'] = $rawDir;
                    $row['amount'] = abs($rawAmt);
                } elseif ($rawAmt >= 0) {
                    $row['money_in'] = $rawAmt;
                    $row['money_out'] = 0;
                } else {
                    $row['money_in'] = 0;
                    $row['money_out'] = abs($rawAmt);
                }
            }

            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'hash' => hash('sha256', (string) $clean),
        ];
    }

    /**
     * Match a bank statement item to an ERP ledger item (supports exact, split 1-to-many / many-to-1, and partial matching).
     */
    public function matchItems(
        int $sessionId,
        int $statementItemId,
        int $ledgerItemId,
        ?float $amount = null,
        ?User $actor = null,
        ?string $notes = null
    ): ReconciliationSession {
        return DB::transaction(function () use ($sessionId, $statementItemId, $ledgerItemId, $amount, $actor, $notes) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it before matching items.");
            }

            // Lock items in deterministic ID order to avoid deadlocks
            $ids = [$statementItemId, $ledgerItemId];
            sort($ids);
            $lockedItems = ReconciliationItem::whereIn('id', $ids)
                ->where('reconciliation_session_id', $session->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $stmtItem = $lockedItems->get($statementItemId);
            $ledgerItem = $lockedItems->get($ledgerItemId);

            if (!$stmtItem || $stmtItem->item_type !== 'statement_line') {
                throw new InvalidArgumentException("Selected bank statement line does not belong to this session.");
            }
            if (!$ledgerItem || $ledgerItem->item_type !== 'ledger_line') {
                throw new InvalidArgumentException("Selected book entry line does not belong to this session.");
            }
            if ($stmtItem->status === 'adjusted' || $ledgerItem->status === 'adjusted') {
                throw new InvalidArgumentException("Adjusted items cannot be manually rematched unless the adjustment is reversed first.");
            }
            if ($stmtItem->status === 'disputed') {
                throw new InvalidArgumentException("Clear the dispute flag on this bank line before matching.");
            }
            if ($stmtItem->direction !== $ledgerItem->direction) {
                throw new InvalidArgumentException("Direction mismatch: Money In lines can only match deposits, and Money Out lines can only match payouts.");
            }

            $stmtRemaining = round((float) $stmtItem->amount - (float) $stmtItem->matched_amount, 2);
            if ($stmtRemaining <= 0.009) {
                throw new InvalidArgumentException("Bank statement line is already fully matched.");
            }

            // Duplicate clearing check across all active/reconciled sessions for this journal entry line
            $usedElsewhere = 0.00;
            if ($ledgerItem->journal_entry_line_id) {
                $usedElsewhere = (float) ReconciliationMatch::where('journal_entry_line_id', $ledgerItem->journal_entry_line_id)
                    ->where('reconciliation_session_id', '!=', $session->id)
                    ->whereHas('session', fn ($q) => $q->whereIn('status', ['draft', 'in_progress', 'reconciled']))
                    ->lockForUpdate()
                    ->sum('matched_amount');
            }

            $ledgerRemaining = round(max(0.00, (float) $ledgerItem->amount - (float) $ledgerItem->matched_amount - $usedElsewhere), 2);
            if ($ledgerRemaining <= 0.009) {
                throw new InvalidArgumentException("Selected ledger entry is already fully matched or cleared in another reconciliation session.");
            }

            $matchAmt = $amount !== null ? round($amount, 2) : round(min($stmtRemaining, $ledgerRemaining), 2);
            if ($matchAmt <= 0) {
                throw new InvalidArgumentException("Match amount must be greater than zero.");
            }
            if ($matchAmt > $stmtRemaining + 0.009) {
                throw new InvalidArgumentException("Match amount (৳{$matchAmt}) exceeds remaining unmatched bank line amount (৳{$stmtRemaining}).");
            }
            if ($matchAmt > $ledgerRemaining + 0.009) {
                throw new InvalidArgumentException("Match amount (৳{$matchAmt}) exceeds remaining unmatched book entry amount (৳{$ledgerRemaining}).");
            }

            ReconciliationMatch::create([
                'reconciliation_session_id' => $session->id,
                'statement_item_id' => $stmtItem->id,
                'ledger_item_id' => $ledgerItem->id,
                'journal_entry_line_id' => $ledgerItem->journal_entry_line_id,
                'matched_amount' => $matchAmt,
                'notes' => $notes ?: "Matched ৳{$matchAmt}",
                'created_by_user_id' => $actor?->id,
            ]);

            $newStmtMatched = round((float) $stmtItem->matched_amount + $matchAmt, 2);
            $newLedgerMatched = round((float) $ledgerItem->matched_amount + $matchAmt, 2);

            $stmtItem->update([
                'matched_amount' => $newStmtMatched,
                'matched_item_id' => $ledgerItem->id,
                'status' => ($stmtItem->amount - $newStmtMatched) < 0.01 ? 'matched' : 'unmatched',
            ]);

            $ledgerItem->update([
                'matched_amount' => $newLedgerMatched,
                'matched_item_id' => $stmtItem->id,
                'status' => round((float) $ledgerItem->amount - ($newLedgerMatched + $usedElsewhere), 2) < 0.01 ? 'matched' : 'unmatched',
            ]);

            if ($session->status === 'draft') {
                $session->update(['status' => 'in_progress']);
            }

            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.matched',
                'ReconciliationSession',
                $session->id,
                "Matched ৳{$matchAmt} between bank line #{$stmtItem->id} and book line #{$ledgerItem->id} in {$session->session_number}."
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Remove a match between a bank statement line and book ledger line (only while session is open).
     */
    public function unmatch(int $sessionId, int $matchId, ?User $actor = null): ReconciliationSession
    {
        return DB::transaction(function () use ($sessionId, $matchId, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it before unmatching.");
            }

            $match = ReconciliationMatch::where('id', $matchId)
                ->where('reconciliation_session_id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            $stmtItem = ReconciliationItem::where('id', $match->statement_item_id)->lockForUpdate()->firstOrFail();
            if ($stmtItem->status === 'adjusted') {
                throw new InvalidArgumentException("Use 'Reverse Adjustment' to undo a bank fee or interest entry.");
            }

            $ledgerItem = $match->ledger_item_id
                ? ReconciliationItem::where('id', $match->ledger_item_id)->lockForUpdate()->first()
                : null;

            $amt = (float) $match->matched_amount;
            $match->delete();

            $stmtMatched = round(max(0.00, (float) $stmtItem->matched_amount - $amt), 2);
            $stmtItem->update([
                'matched_amount' => $stmtMatched,
                'matched_item_id' => $stmtMatched > 0 ? $stmtItem->matched_item_id : null,
                'status' => ($stmtItem->amount - $stmtMatched) < 0.01 ? 'matched' : 'unmatched',
            ]);

            if ($ledgerItem) {
                $ledMatched = round(max(0.00, (float) $ledgerItem->matched_amount - $amt), 2);
                $ledgerItem->update([
                    'matched_amount' => $ledMatched,
                    'matched_item_id' => $ledMatched > 0 ? $ledgerItem->matched_item_id : null,
                    'status' => ($ledgerItem->amount - $ledMatched) < 0.01 ? 'matched' : 'unmatched',
                ]);
            }

            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.unmatched',
                'ReconciliationSession',
                $session->id,
                "Removed match #{$matchId} (৳{$amt}) in {$session->session_number}."
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Toggle dispute/flag status on an unmatched statement line so discrepancies are visibly tracked.
     */
    public function setDisputedStatus(int $sessionId, int $itemId, bool $disputed, ?string $notes = null, ?User $actor = null): ReconciliationSession
    {
        return DB::transaction(function () use ($sessionId, $itemId, $disputed, $notes, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();
            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it first.");
            }

            $item = ReconciliationItem::where('id', $itemId)
                ->where('reconciliation_session_id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($item->matched_amount > 0.009 || $item->status === 'adjusted') {
                throw new InvalidArgumentException("Unmatch or reverse adjustments on this item before flagging it.");
            }

            $item->update([
                'status' => $disputed ? 'disputed' : 'unmatched',
                'notes' => $notes !== null ? trim($notes) : $item->notes,
            ]);

            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                $disputed ? 'bank_reconciliation.item_disputed' : 'bank_reconciliation.item_undisputed',
                'ReconciliationItem',
                $item->id,
                ($disputed ? 'Flagged' : 'Cleared flag on') . " item #{$item->id} in {$session->session_number}."
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Record a genuine Bank Fee, Interest Earned, or legitimate bank adjustment JE for an unmatched statement line.
     */
    public function postAdjustmentForItem(
        int $sessionId,
        int $statementItemId,
        string $adjustmentType,
        ?int $offsetCoaId,
        ?string $entryDate,
        ?string $memo,
        User $actor
    ): ReconciliationSession {
        return DB::transaction(function () use ($sessionId, $statementItemId, $adjustmentType, $offsetCoaId, $entryDate, $memo, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->with('bankAccount')->firstOrFail();

            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it before posting adjustments.");
            }

            $stmtItem = ReconciliationItem::where('id', $statementItemId)
                ->where('reconciliation_session_id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($stmtItem->item_type !== 'statement_line') {
                throw new InvalidArgumentException("Adjustments can only be created from unmatched bank statement lines.");
            }
            if ($stmtItem->status === 'adjusted' || $stmtItem->adjustment_journal_entry_id !== null) {
                throw new InvalidArgumentException("An adjustment journal entry has already been posted for this statement line.");
            }

            $remaining = round((float) $stmtItem->amount - (float) $stmtItem->matched_amount, 2);
            if ($remaining <= 0.009) {
                throw new InvalidArgumentException("This statement line has no remaining unmatched amount.");
            }

            $adjDate = $entryDate ? Carbon::parse($entryDate)->toDateString() : $stmtItem->transaction_date->toDateString();

            $je = AccountingService::postBankReconciliationAdjustment(
                $session->bankAccount,
                $stmtItem,
                $adjustmentType,
                $remaining,
                $adjDate,
                $offsetCoaId,
                $memo ?: $stmtItem->description,
                $actor->id
            );

            $bankLine = $je->lines->firstWhere('chart_of_account_id', $session->chart_of_account_id);
            $ledgerItem = ReconciliationItem::create([
                'reconciliation_session_id' => $session->id,
                'item_type' => 'ledger_line',
                'transaction_date' => $je->entry_date->toDateString(),
                'reference_number' => $je->entry_number,
                'description' => $je->narration,
                'amount' => $remaining,
                'matched_amount' => $remaining,
                'direction' => $stmtItem->direction,
                'journal_entry_line_id' => $bankLine?->id,
                'matched_item_id' => $stmtItem->id,
                'status' => 'adjusted',
            ]);

            ReconciliationMatch::create([
                'reconciliation_session_id' => $session->id,
                'statement_item_id' => $stmtItem->id,
                'ledger_item_id' => $ledgerItem->id,
                'journal_entry_line_id' => $bankLine?->id,
                'matched_amount' => $remaining,
                'notes' => "Auto-matched via {$je->entry_number} ({$adjustmentType})",
                'created_by_user_id' => $actor->id,
            ]);

            $stmtItem->update([
                'matched_amount' => round((float) $stmtItem->matched_amount + $remaining, 2),
                'matched_item_id' => $ledgerItem->id,
                'adjustment_journal_entry_id' => $je->id,
                'status' => 'adjusted',
            ]);

            if ($session->status === 'draft') {
                $session->update(['status' => 'in_progress']);
            }

            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.adjustment_posted',
                'ReconciliationSession',
                $session->id,
                "Posted {$adjustmentType} adjustment of ৳{$remaining} ({$je->entry_number}) in {$session->session_number}."
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Reverse a previously posted Bank Reconciliation adjustment JE cleanly (only while session is open).
     */
    public function reverseAdjustmentForItem(
        int $sessionId,
        int $statementItemId,
        string $reason,
        ?string $reversalDate,
        User $actor
    ): ReconciliationSession {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reversing this bank adjustment.");
        }

        return DB::transaction(function () use ($sessionId, $statementItemId, $cleanReason, $reversalDate, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status === 'reconciled') {
                throw new InvalidArgumentException("Session {$session->session_number} is locked. Reopen it before reversing an adjustment.");
            }

            $stmtItem = ReconciliationItem::where('id', $statementItemId)
                ->where('reconciliation_session_id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$stmtItem->adjustment_journal_entry_id) {
                throw new InvalidArgumentException("This item does not have a posted bank adjustment to reverse.");
            }

            $je = JournalEntry::where('id', $stmtItem->adjustment_journal_entry_id)->lockForUpdate()->firstOrFail();
            $revJe = AccountingService::reverseJournalEntry($je, $cleanReason, $actor->id, $reversalDate);

            // Remove the adjustment match and its synthetic ledger item link
            $adjMatches = ReconciliationMatch::where('reconciliation_session_id', $session->id)
                ->where('statement_item_id', $stmtItem->id)
                ->whereHas('ledgerItem', fn ($q) => $q->where('status', 'adjusted'))
                ->lockForUpdate()
                ->get();

            $deductedAmt = 0.00;
            foreach ($adjMatches as $m) {
                $deductedAmt += (float) $m->matched_amount;
                $adjLedId = $m->ledger_item_id;
                $m->delete();
                if ($adjLedId) {
                    ReconciliationItem::where('id', $adjLedId)->delete();
                }
            }

            $newMatched = round(max(0.00, (float) $stmtItem->matched_amount - $deductedAmt), 2);
            $stmtItem->update([
                'matched_amount' => $newMatched,
                'matched_item_id' => $newMatched > 0 ? $stmtItem->matched_item_id : null,
                'adjustment_journal_entry_id' => null,
                'status' => ($stmtItem->amount - $newMatched) < 0.01 ? 'matched' : 'unmatched',
            ]);

            $this->syncLedgerLinesForSession($session);
            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.adjustment_reversed',
                'ReconciliationSession',
                $session->id,
                "Reversed bank adjustment {$je->entry_number} via {$revJe->entry_number} in {$session->session_number}. Reason: {$cleanReason}"
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Lock & finalize a reconciliation session strictly when true cleared balance equals statement closing balance.
     */
    public function completeSession(int $sessionId, User $actor): array
    {
        return DB::transaction(function () use ($sessionId, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status === 'reconciled') {
                return [
                    'already_completed' => true,
                    'session' => $this->getSessionDetail($session->id),
                ];
            }

            $this->recalculateSession($session);
            $session->refresh();

            $disputedCount = ReconciliationItem::where('reconciliation_session_id', $session->id)
                ->where('status', 'disputed')
                ->count();
            if ($disputedCount > 0) {
                throw new InvalidArgumentException("Resolve {$disputedCount} flagged line(s) before finishing this check.");
            }

            if (abs((float) $session->difference_amount) >= 0.01) {
                throw new InvalidArgumentException(
                    "Statement difference is ৳" . number_format((float) $session->difference_amount, 2)
                    . ". Match missing transactions or record bank fees/interest until the difference is ৳0.00."
                );
            }

            $session->update([
                'status' => 'reconciled',
                'reconciled_at' => now(),
                'reconciled_by_user_id' => $actor->id,
            ]);

            AuditLog::log(
                $actor,
                'bank_reconciliation.completed',
                'ReconciliationSession',
                $session->id,
                "Completed & locked bank reconciliation {$session->session_number} (Ending: ৳{$session->closing_balance})."
            );

            return [
                'already_completed' => false,
                'session' => $this->getSessionDetail($session->id),
            ];
        });
    }

    /**
     * Reopen a locked reconciliation session with mandatory reason & audit trail.
     */
    public function reopenSession(int $sessionId, string $reason, User $actor): ReconciliationSession
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reopening this reconciliation.");
        }

        return DB::transaction(function () use ($sessionId, $cleanReason, $actor) {
            $session = ReconciliationSession::where('id', $sessionId)->lockForUpdate()->firstOrFail();

            if ($session->status !== 'reconciled') {
                throw new InvalidArgumentException("Only finished/locked reconciliation sessions can be reopened.");
            }

            $session->update([
                'status' => 'in_progress',
                'reconciled_at' => null,
                'reconciled_by_user_id' => null,
                'reopened_at' => now(),
                'reopened_by_user_id' => $actor->id,
                'reopen_reason' => $cleanReason,
            ]);

            $this->syncLedgerLinesForSession($session);
            $this->recalculateSession($session);

            AuditLog::log(
                $actor,
                'bank_reconciliation.reopened',
                'ReconciliationSession',
                $session->id,
                "Reopened bank reconciliation {$session->session_number}. Reason: {$cleanReason}"
            );

            return $this->getSessionDetail($session->id);
        });
    }

    /**
     * Recompute true bank proof balances from matches (never auto-plugged or forced).
     */
    public function recalculateSession(ReconciliationSession $session): void
    {
        $session->loadMissing('bankAccount');

        $matchedDebits = (float) ReconciliationMatch::query()
            ->join('reconciliation_items as stmt', 'reconciliation_matches.statement_item_id', '=', 'stmt.id')
            ->where('reconciliation_matches.reconciliation_session_id', $session->id)
            ->where('stmt.direction', 'debit')
            ->sum('reconciliation_matches.matched_amount');

        $matchedCredits = (float) ReconciliationMatch::query()
            ->join('reconciliation_items as stmt', 'reconciliation_matches.statement_item_id', '=', 'stmt.id')
            ->where('reconciliation_matches.reconciliation_session_id', $session->id)
            ->where('stmt.direction', 'credit')
            ->sum('reconciliation_matches.matched_amount');

        $matchedDebits = round($matchedDebits, 2);
        $matchedCredits = round($matchedCredits, 2);
        $reconciledBalance = round((float) $session->opening_balance + $matchedDebits - $matchedCredits, 2);
        $differenceAmount = round((float) $session->closing_balance - $reconciledBalance, 2);

        $erpBalance = $session->bankAccount
            ? $this->computeErpLedgerBalanceAsOf($session->bankAccount, $session->statement_end_date->toDateString())
            : (float) $session->erp_ledger_balance;

        $session->update([
            'total_matched_debits' => $matchedDebits,
            'total_matched_credits' => $matchedCredits,
            'reconciled_balance' => $reconciledBalance,
            'difference_amount' => $differenceAmount,
            'erp_ledger_balance' => $erpBalance,
        ]);
    }

    /**
     * Load full session detail along with separated statement lines, book lines, matches, and suggestions.
     */
    public function getSessionDetail(int $sessionId): ReconciliationSession
    {
        return ReconciliationSession::with([
            'bankAccount.chartOfAccount',
            'createdByUser:id,name,email',
            'reconciledByUser:id,name,email',
            'reopenedByUser:id,name,email',
            'items' => fn ($q) => $q->orderBy('transaction_date')->orderBy('id'),
            'items.journalEntryLine.journalEntry:id,entry_number,entry_date,reference_type,reference_number,narration,is_reversed',
            'items.adjustmentJournalEntry:id,entry_number,entry_date,is_reversed',
            'matches.statementItem',
            'matches.ledgerItem',
        ])->findOrFail($sessionId);
    }

    private function computeErpLedgerBalanceAsOf(BankAccount $bankAccount, string $asOfDate): float
    {
        if (!$bankAccount->chart_of_account_id) {
            return round((float) $bankAccount->opening_balance, 2);
        }

        $totals = JournalEntryLine::where('chart_of_account_id', $bankAccount->chart_of_account_id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted')->whereDate('entry_date', '<=', $asOfDate))
            ->selectRaw('COALESCE(SUM(debit), 0) as deb, COALESCE(SUM(credit), 0) as cred')
            ->first();

        return round((float) $bankAccount->opening_balance + ((float) ($totals->deb ?? 0) - (float) ($totals->cred ?? 0)), 2);
    }
}
