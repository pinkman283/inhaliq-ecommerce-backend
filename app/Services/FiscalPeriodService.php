<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FiscalPeriodService
{
    /**
     * Return all fiscal years with periods and live readiness diagnostics.
     */
    public function getOverview(): array
    {
        $fiscalYears = FiscalYear::with([
            'periods.closedByUser:id,name,email',
            'periods.reopenedByUser:id,name,email',
            'closedByUser:id,name,email',
            'reopenedByUser:id,name,email',
            'closingJournalEntry.lines.account:id,account_code,account_name,account_type',
        ])
            ->orderBy('start_date', 'desc')
            ->get();

        $formattedYears = $fiscalYears->map(function (FiscalYear $fy) {
            $periods = $fy->periods->map(function (AccountingPeriod $p) use ($fy) {
                $readiness = $this->getPeriodReadiness($p);
                return [
                    'id' => $p->id,
                    'fiscal_year_id' => $p->fiscal_year_id,
                    'period_number' => $p->period_number,
                    'period_name' => $p->period_name,
                    'start_date' => $p->start_date->toDateString(),
                    'end_date' => $p->end_date->toDateString(),
                    'status' => $p->status,
                    'closed_at' => $p->closed_at?->toIso8601String(),
                    'closed_by_user' => $p->closedByUser,
                    'reopened_at' => $p->reopened_at?->toIso8601String(),
                    'reopened_by_user' => $p->reopenedByUser,
                    'reopen_reason' => $p->reopen_reason,
                    'notes' => $p->notes,
                    'fiscal_year_is_closed' => (bool) $fy->is_closed,
                    'readiness' => $readiness,
                ];
            })->values();

            $yearEndPreview = $this->previewYearEndClose($fy);

            return [
                'id' => $fy->id,
                'name' => $fy->name,
                'start_date' => $fy->start_date->toDateString(),
                'end_date' => $fy->end_date->toDateString(),
                'is_closed' => (bool) $fy->is_closed,
                'closed_at' => $fy->closed_at?->toIso8601String(),
                'closed_by_user' => $fy->closedByUser,
                'reopened_at' => $fy->reopened_at?->toIso8601String(),
                'reopened_by_user' => $fy->reopenedByUser,
                'reopen_reason' => $fy->reopen_reason,
                'closing_journal_entry_id' => $fy->closing_journal_entry_id,
                'closing_journal_entry' => $fy->closingJournalEntry,
                'closing_summary' => $fy->closing_summary,
                'periods' => $periods,
                'year_end_preview' => $yearEndPreview,
            ];
        })->values();

        return [
            'fiscal_years' => $formattedYears,
            'today' => now()->toDateString(),
        ];
    }

    /**
     * Create a new Fiscal Year and automatically slice it into monthly Accounting Periods.
     */
    public function createFiscalYear(array $data, User $actor): FiscalYear
    {
        $name = trim((string) ($data['name'] ?? ''));
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();

        if ($name === '') {
            throw new InvalidArgumentException("Please provide a fiscal year name (e.g. FY 2027-2028).");
        }

        if ($end->lte($start)) {
            throw new InvalidArgumentException("End date must be after the start date.");
        }

        if ($start->diffInMonths($end) > 24) {
            throw new InvalidArgumentException("A fiscal year cannot span more than 24 months.");
        }

        return DB::transaction(function () use ($name, $start, $end, $actor) {
            $existingOverlap = FiscalYear::lockForUpdate()
                ->where('start_date', '<=', $end->toDateString())
                ->where('end_date', '>=', $start->toDateString())
                ->first();

            if ($existingOverlap) {
                throw new InvalidArgumentException(
                    "Dates overlap with existing fiscal year '{$existingOverlap->name}' ({$existingOverlap->start_date->toDateString()} to {$existingOverlap->end_date->toDateString()})."
                );
            }

            if (FiscalYear::where('name', $name)->exists()) {
                throw new InvalidArgumentException("A fiscal year named '{$name}' already exists.");
            }

            $fy = FiscalYear::create([
                'name' => $name,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'is_closed' => false,
            ]);

            $cursor = $start->copy();
            $periodNum = 1;
            while ($cursor->lte($end)) {
                $sliceEnd = $cursor->copy()->endOfMonth()->startOfDay();
                if ($sliceEnd->gt($end)) {
                    $sliceEnd = $end->copy();
                }

                AccountingPeriod::create([
                    'fiscal_year_id' => $fy->id,
                    'period_number' => $periodNum++,
                    'period_name' => $cursor->format('F Y'),
                    'start_date' => $cursor->toDateString(),
                    'end_date' => $sliceEnd->toDateString(),
                    'status' => 'open',
                ]);

                $cursor = $sliceEnd->copy()->addDay()->startOfDay();
            }

            AuditLog::log(
                $actor,
                'fiscal_year.created',
                'FiscalYear',
                $fy->id,
                "Created fiscal year '{$fy->name}' ({$fy->start_date->toDateString()} to {$fy->end_date->toDateString()}) with " . ($periodNum - 1) . " monthly periods."
            );

            return $fy->fresh(['periods']);
        });
    }

    /**
     * Soft-lock an accounting period ('closing') for month-end review.
     */
    public function softLockPeriod(int $periodId, User $actor, ?string $notes = null): AccountingPeriod
    {
        return DB::transaction(function () use ($periodId, $actor, $notes) {
            $period = AccountingPeriod::where('id', $periodId)->lockForUpdate()->with('fiscalYear')->firstOrFail();

            if ($period->fiscalYear && $period->fiscalYear->is_closed) {
                throw new InvalidArgumentException("Cannot modify '{$period->period_name}' because fiscal year '{$period->fiscalYear->name}' is closed.");
            }

            if ($period->status === 'closed') {
                throw new InvalidArgumentException("'{$period->period_name}' is already closed.");
            }

            if ($period->status === 'closing') {
                return $period;
            }

            $updated = PeriodLockGuard::softLockPeriod($period, $actor->id, $notes);

            AuditLog::log(
                $actor,
                'accounting_period.soft_locked',
                'AccountingPeriod',
                $period->id,
                "Soft-locked accounting period '{$period->period_name}' for month-end review."
            );

            return $updated;
        });
    }

    /**
     * Hard-close an accounting period ('closed') after readiness checks.
     */
    public function closePeriod(int $periodId, User $actor, ?string $notes = null): AccountingPeriod
    {
        return DB::transaction(function () use ($periodId, $actor, $notes) {
            $period = AccountingPeriod::where('id', $periodId)->lockForUpdate()->with('fiscalYear')->firstOrFail();

            if ($period->fiscalYear && $period->fiscalYear->is_closed) {
                throw new InvalidArgumentException("Fiscal year '{$period->fiscalYear->name}' is already closed.");
            }

            if ($period->status === 'closed') {
                return $period;
            }

            $readiness = $this->getPeriodReadiness($period);
            if (!$readiness['can_close']) {
                throw new InvalidArgumentException(
                    "Cannot close '{$period->period_name}': " . implode(' ', $readiness['blockers'])
                );
            }

            $updated = PeriodLockGuard::closePeriod($period, $actor->id, $notes);

            AuditLog::log(
                $actor,
                'accounting_period.closed',
                'AccountingPeriod',
                $period->id,
                "Closed accounting period '{$period->period_name}' ({$period->start_date->toDateString()} to {$period->end_date->toDateString()})."
            );

            return $updated;
        });
    }

    /**
     * Reopen a closed or soft-locked accounting period with mandatory reason & audit trail.
     */
    public function reopenPeriod(int $periodId, User $actor, string $reason): AccountingPeriod
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reopening this month.");
        }

        return DB::transaction(function () use ($periodId, $actor, $cleanReason) {
            $period = AccountingPeriod::where('id', $periodId)->lockForUpdate()->with('fiscalYear')->firstOrFail();

            if ($period->fiscalYear && $period->fiscalYear->is_closed) {
                throw new InvalidArgumentException(
                    "Reopen fiscal year '{$period->fiscalYear->name}' first before reopening '{$period->period_name}'."
                );
            }

            if ($period->status === 'open') {
                return $period;
            }

            $previousStatus = $period->status;
            $updated = PeriodLockGuard::reopenPeriod($period, $actor->id, $cleanReason);

            AuditLog::log(
                $actor,
                'accounting_period.reopened',
                'AccountingPeriod',
                $period->id,
                "Reopened accounting period '{$period->period_name}' from '{$previousStatus}' to 'open'. Reason: {$cleanReason}"
            );

            return $updated;
        });
    }

    /**
     * Compute year-end P&L closing totals & readiness without mutating data.
     */
    public function previewYearEndClose(FiscalYear $fy): array
    {
        $periods = $fy->periods()->orderBy('period_number')->get();
        $openPeriodNames = $periods->where('status', 'open')->pluck('period_name')->values()->all();

        $startStr = $fy->start_date->toDateString();
        $endStr = $fy->end_date->toDateString();

        $draftCount = JournalEntry::whereBetween('entry_date', [$startStr, $endStr])
            ->where('status', 'draft')
            ->count();

        $unbalancedCount = $this->countUnbalancedPostedEntries($startStr, $endStr);

        $blockers = [];
        if ($fy->is_closed) {
            $blockers[] = "Fiscal year '{$fy->name}' is already closed.";
        }
        if (count($periods) === 0) {
            $blockers[] = "No monthly periods found inside '{$fy->name}'.";
        }
        if (!empty($openPeriodNames)) {
            $previewNames = implode(', ', array_slice($openPeriodNames, 0, 3));
            $more = count($openPeriodNames) > 3 ? ' (+' . (count($openPeriodNames) - 3) . ' more)' : '';
            $blockers[] = "Close or soft-lock all open months first: {$previewNames}{$more}.";
        }
        if ($draftCount > 0) {
            $blockers[] = "{$draftCount} draft journal entry/entries still need to be posted or removed.";
        }
        if ($unbalancedCount > 0) {
            $blockers[] = "{$unbalancedCount} unbalanced posted journal entry/entries found in this year.";
        }

        // Aggregate Revenue (4xxx), COGS (5xxx), Expense (6xxx) for the fiscal year,
        // excluding prior FISCAL_YEAR_CLOSE entries so reopen->re-close stays clean.
        $accountTotals = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('journal_entries.status', 'posted')
            ->whereBetween('journal_entries.entry_date', [$startStr, $endStr])
            ->where(function ($q) {
                $q->whereNull('journal_entries.source_module')
                    ->orWhere('journal_entries.source_module', '!=', 'FISCAL_YEAR_CLOSE');
            })
            ->whereIn('chart_of_accounts.account_type', ['revenue', 'cogs', 'expense'])
            ->groupBy(
                'chart_of_accounts.id',
                'chart_of_accounts.account_code',
                'chart_of_accounts.account_name',
                'chart_of_accounts.account_type'
            )
            ->orderBy('chart_of_accounts.account_code')
            ->select(
                'chart_of_accounts.id as chart_of_account_id',
                'chart_of_accounts.account_code',
                'chart_of_accounts.account_name',
                'chart_of_accounts.account_type'
            )
            ->selectRaw('ROUND(SUM(journal_entry_lines.debit), 2) as total_debit')
            ->selectRaw('ROUND(SUM(journal_entry_lines.credit), 2) as total_credit')
            ->get();

        $totalRevenue = 0.00;
        $totalCogs = 0.00;
        $totalExpenses = 0.00;
        $closingLines = [];

        foreach ($accountTotals as $row) {
            $deb = (float) $row->total_debit;
            $cred = (float) $row->total_credit;

            if ($row->account_type === 'revenue') {
                $netCredit = round($cred - $deb, 2);
                $totalRevenue = round($totalRevenue + $netCredit, 2);
                if (abs($netCredit) >= 0.01) {
                    $closingLines[] = [
                        'chart_of_account_id' => (int) $row->chart_of_account_id,
                        'account_code' => $row->account_code,
                        'account_name' => $row->account_name,
                        'account_type' => $row->account_type,
                        'debit' => $netCredit > 0 ? $netCredit : 0.00,
                        'credit' => $netCredit < 0 ? abs($netCredit) : 0.00,
                        'memo' => "Year-end close ({$fy->name}): {$row->account_name}",
                    ];
                }
            } elseif ($row->account_type === 'cogs' || $row->account_type === 'expense') {
                $netDebit = round($deb - $cred, 2);
                if ($row->account_type === 'cogs') {
                    $totalCogs = round($totalCogs + $netDebit, 2);
                } else {
                    $totalExpenses = round($totalExpenses + $netDebit, 2);
                }
                if (abs($netDebit) >= 0.01) {
                    $closingLines[] = [
                        'chart_of_account_id' => (int) $row->chart_of_account_id,
                        'account_code' => $row->account_code,
                        'account_name' => $row->account_name,
                        'account_type' => $row->account_type,
                        'debit' => $netDebit < 0 ? abs($netDebit) : 0.00,
                        'credit' => $netDebit > 0 ? $netDebit : 0.00,
                        'memo' => "Year-end close ({$fy->name}): {$row->account_name}",
                    ];
                }
            }
        }

        $netIncome = round($totalRevenue - $totalCogs - $totalExpenses, 2);

        return [
            'can_close' => empty($blockers),
            'blockers' => $blockers,
            'open_periods_count' => count($openPeriodNames),
            'draft_entries_count' => $draftCount,
            'unbalanced_entries_count' => $unbalancedCount,
            'total_revenue' => $totalRevenue,
            'total_cogs' => $totalCogs,
            'total_expenses' => $totalExpenses,
            'net_income' => $netIncome,
            'closing_lines_count' => count($closingLines),
            'closing_lines' => $closingLines,
        ];
    }

    /**
     * Execute idempotent Year-End Closing into 3020 Retained Earnings.
     */
    public function closeFiscalYear(int $fiscalYearId, User $actor): array
    {
        return DB::transaction(function () use ($fiscalYearId, $actor) {
            /** @var FiscalYear $fy */
            $fy = FiscalYear::where('id', $fiscalYearId)->lockForUpdate()->firstOrFail();

            if ($fy->is_closed) {
                return [
                    'already_closed' => true,
                    'fiscal_year' => $fy->fresh(['periods', 'closingJournalEntry.lines.account', 'closedByUser']),
                    'journal_entry' => $fy->closingJournalEntry,
                ];
            }

            // Lock all child periods to serialize against concurrent month reopen/post
            $periods = AccountingPeriod::where('fiscal_year_id', $fy->id)
                ->orderBy('period_number')
                ->lockForUpdate()
                ->get();

            $preview = $this->previewYearEndClose($fy);
            if (!$preview['can_close']) {
                throw new InvalidArgumentException(implode(' ', $preview['blockers']));
            }

            $closingEntry = null;
            $closingLines = $preview['closing_lines'];
            $netIncome = round((float) $preview['net_income'], 2);

            if (!empty($closingLines)) {
                $retainedEarningsCoa = AccountingService::resolveChartOfAccount('3020');

                if ($netIncome > 0) {
                    $closingLines[] = [
                        'chart_of_account_id' => $retainedEarningsCoa->id,
                        'debit' => 0.00,
                        'credit' => $netIncome,
                        'memo' => "Year-end net profit transfer for {$fy->name}",
                    ];
                } elseif ($netIncome < 0) {
                    $closingLines[] = [
                        'chart_of_account_id' => $retainedEarningsCoa->id,
                        'debit' => abs($netIncome),
                        'credit' => 0.00,
                        'memo' => "Year-end net loss transfer for {$fy->name}",
                    ];
                }

                // Cycle number ensures clean re-closing if FY was previously closed, reopened, adjusted, and re-closed
                $priorCycleCount = JournalEntry::where('reference_type', 'FiscalYearClose')
                    ->where('reference_id', $fy->id)
                    ->count();
                $cycle = $priorCycleCount + 1;

                $closingEntry = AccountingService::postJournalEntry([
                    'entry_date' => $fy->end_date->toDateString(),
                    'reference_type' => 'FiscalYearClose',
                    'reference_id' => $fy->id,
                    'reference_number' => "FYC-{$fy->id}-C{$cycle}",
                    'narration' => "Year-End Closing Entry for {$fy->name} (Net " . ($netIncome >= 0 ? 'Profit' : 'Loss') . ": ৳" . number_format(abs($netIncome), 2) . ")",
                    'created_by_user_id' => $actor->id,
                    'posted_by_user_id' => $actor->id,
                    'idempotency_key' => "FY-CLOSE-{$fy->id}-C{$cycle}",
                    'source_module' => 'FISCAL_YEAR_CLOSE',
                    'status' => 'posted',
                ], $closingLines);
            }

            // Finalize any 'closing' soft-locked periods inside this fiscal year as 'closed'
            foreach ($periods as $period) {
                if ($period->status === 'closing') {
                    PeriodLockGuard::closePeriod($period, $actor->id, $period->notes ?: "Auto-closed with {$fy->name} year-end close");
                }
            }

            $summary = [
                'total_revenue' => $preview['total_revenue'],
                'total_cogs' => $preview['total_cogs'],
                'total_expenses' => $preview['total_expenses'],
                'net_income' => $netIncome,
                'closed_at' => now()->toIso8601String(),
                'closing_entry_number' => $closingEntry?->entry_number,
            ];

            $fy->update([
                'is_closed' => true,
                'closed_at' => now(),
                'closed_by_user_id' => $actor->id,
                'closing_journal_entry_id' => $closingEntry?->id,
                'closing_summary' => $summary,
            ]);

            AuditLog::log(
                $actor,
                'fiscal_year.closed',
                'FiscalYear',
                $fy->id,
                "Closed fiscal year '{$fy->name}'. Net Income ৳" . number_format($netIncome, 2) . " moved to 3020 Retained Earnings" . ($closingEntry ? " (JE {$closingEntry->entry_number})." : '.')
            );

            return [
                'already_closed' => false,
                'fiscal_year' => $fy->fresh(['periods.closedByUser', 'closingJournalEntry.lines.account', 'closedByUser']),
                'journal_entry' => $closingEntry,
            ];
        });
    }

    /**
     * Reopen a closed Fiscal Year by reversing its closing JE cleanly inside the fiscal year.
     */
    public function reopenFiscalYear(int $fiscalYearId, User $actor, string $reason): FiscalYear
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reopening this fiscal year.");
        }

        return DB::transaction(function () use ($fiscalYearId, $actor, $cleanReason) {
            /** @var FiscalYear $fy */
            $fy = FiscalYear::where('id', $fiscalYearId)->lockForUpdate()->firstOrFail();

            if (!$fy->is_closed) {
                throw new InvalidArgumentException("Fiscal year '{$fy->name}' is already open.");
            }

            $reversalJe = null;
            if ($fy->closing_journal_entry_id) {
                $closingJe = JournalEntry::where('id', $fy->closing_journal_entry_id)->lockForUpdate()->first();
                if ($closingJe && !$closingJe->is_reversed && $closingJe->status === 'posted') {
                    $reversalJe = AccountingService::reverseJournalEntry(
                        $closingJe,
                        "Fiscal year {$fy->name} reopened: {$cleanReason}",
                        $actor->id,
                        $fy->end_date->toDateString(),
                        true
                    );
                }
            }

            $fy->update([
                'is_closed' => false,
                'closed_at' => null,
                'closed_by_user_id' => null,
                'reopened_at' => now(),
                'reopened_by_user_id' => $actor->id,
                'reopen_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'fiscal_year.reopened',
                'FiscalYear',
                $fy->id,
                "Reopened fiscal year '{$fy->name}'. Reason: {$cleanReason}" . ($reversalJe ? " (Reversal JE: {$reversalJe->entry_number})" : '')
            );

            return $fy->fresh(['periods.closedByUser', 'periods.reopenedByUser', 'reopenedByUser', 'closingJournalEntry']);
        });
    }

    /**
     * Inspect entry readiness metrics for a monthly AccountingPeriod.
     */
    public function getPeriodReadiness(AccountingPeriod $period): array
    {
        $startStr = $period->start_date->toDateString();
        $endStr = $period->end_date->toDateString();

        $postedCount = JournalEntry::whereBetween('entry_date', [$startStr, $endStr])
            ->where('status', 'posted')
            ->count();

        $draftCount = JournalEntry::whereBetween('entry_date', [$startStr, $endStr])
            ->where('status', 'draft')
            ->count();

        $unbalancedCount = $this->countUnbalancedPostedEntries($startStr, $endStr);

        $blockers = [];
        if ($draftCount > 0) {
            $blockers[] = "{$draftCount} draft entry/entries still pending.";
        }
        if ($unbalancedCount > 0) {
            $blockers[] = "{$unbalancedCount} unbalanced posted entry/entries found.";
        }

        return [
            'posted_entries_count' => $postedCount,
            'draft_entries_count' => $draftCount,
            'unbalanced_entries_count' => $unbalancedCount,
            'can_close' => empty($blockers),
            'blockers' => $blockers,
        ];
    }

    private function countUnbalancedPostedEntries(string $startDate, string $endDate): int
    {
        return (int) DB::table('journal_entries as je')
            ->leftJoin('journal_entry_lines as jl', 'jl.journal_entry_id', '=', 'je.id')
            ->where('je.status', 'posted')
            ->whereBetween('je.entry_date', [$startDate, $endDate])
            ->groupBy('je.id')
            ->havingRaw('ABS(COALESCE(SUM(jl.debit), 0) - COALESCE(SUM(jl.credit), 0)) >= 0.01')
            ->get(['je.id'])
            ->count();
    }
}
