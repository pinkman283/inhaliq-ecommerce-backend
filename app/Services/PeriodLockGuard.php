<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use Carbon\Carbon;
use InvalidArgumentException;

class PeriodLockGuard
{
    /**
     * Assert that the accounting period for the given date allows posting.
     *
     * - 'closed': always blocked for normal & manual entries.
     * - 'closing' (soft-lock): blocked for normal operations; allowed only for
     *   explicit closing adjustments when $allowClosingAdjustments is true.
     *
     * @param  string|\Carbon\CarbonInterface  $date
     * @throws InvalidArgumentException
     */
    public static function assertOpen($date, bool $allowClosingAdjustments = false): ?AccountingPeriod
    {
        $d = Carbon::parse($date)->toDateString();

        $period = AccountingPeriod::with('fiscalYear')
            ->where('start_date', '<=', $d)
            ->where('end_date', '>=', $d)
            ->orderBy('id')
            ->first();

        if ($period) {
            if ($period->fiscalYear && $period->fiscalYear->is_closed) {
                throw new InvalidArgumentException(
                    "Fiscal year '{$period->fiscalYear->name}' is closed. Reopen the fiscal year before posting entries for {$d}."
                );
            }

            if ($period->status === 'closed') {
                throw new InvalidArgumentException(
                    "{$period->period_name} is closed. Ask an admin to reopen the month or choose an open date ({$d})."
                );
            }

            if ($period->status === 'closing' && !$allowClosingAdjustments) {
                throw new InvalidArgumentException(
                    "{$period->period_name} is soft-locked for month-end review. Only closing adjustments or reopening can post for {$d}."
                );
            }
        } else {
            // Also block dates belonging to any closed FiscalYear even if outside a custom period slice
            $closedFy = FiscalYear::where('is_closed', true)
                ->where('start_date', '<=', $d)
                ->where('end_date', '>=', $d)
                ->first();

            if ($closedFy) {
                throw new InvalidArgumentException(
                    "Fiscal year '{$closedFy->name}' is closed. Reopen the fiscal year before posting entries for {$d}."
                );
            }
        }

        return $period;
    }

    /**
     * Dedicated check for authorized Year-End Close / Year-End Reopen journal entries.
     */
    public static function assertYearEndPostingAllowed($date, FiscalYear $fiscalYear, bool $isReopenReversal = false): ?AccountingPeriod
    {
        $d = Carbon::parse($date)->toDateString();

        if (!$isReopenReversal && $fiscalYear->is_closed) {
            throw new InvalidArgumentException("Fiscal year '{$fiscalYear->name}' is already closed.");
        }

        if ($isReopenReversal && !$fiscalYear->is_closed) {
            throw new InvalidArgumentException("Fiscal year '{$fiscalYear->name}' is not closed.");
        }

        return AccountingPeriod::where('fiscal_year_id', $fiscalYear->id)
            ->where('start_date', '<=', $d)
            ->where('end_date', '>=', $d)
            ->first();
    }

    /**
     * Check if a date is open without throwing an exception.
     */
    public static function isOpen($date, bool $allowClosingAdjustments = false): bool
    {
        try {
            self::assertOpen($date, $allowClosingAdjustments);
            return true;
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * Soft-lock an accounting period ('closing').
     */
    public static function softLockPeriod(AccountingPeriod $period, ?int $userId = null, ?string $notes = null): AccountingPeriod
    {
        $update = [
            'status' => 'closing',
        ];
        if ($notes !== null && trim($notes) !== '') {
            $update['notes'] = trim($notes);
        }

        $period->update($update);

        return $period->fresh();
    }

    /**
     * Close an accounting period ('closed').
     */
    public static function closePeriod(AccountingPeriod $period, ?int $userId = null, ?string $notes = null): AccountingPeriod
    {
        $update = [
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by_user_id' => $userId,
        ];
        if ($notes !== null && trim($notes) !== '') {
            $update['notes'] = trim($notes);
        }

        $period->update($update);

        return $period->fresh();
    }

    /**
     * Reopen a closing or closed accounting period (governance authorized action).
     */
    public static function reopenPeriod(AccountingPeriod $period, ?int $userId = null, ?string $reason = null): AccountingPeriod
    {
        $period->update([
            'status' => 'open',
            'closed_at' => null,
            'closed_by_user_id' => null,
            'reopened_at' => now(),
            'reopened_by_user_id' => $userId,
            'reopen_reason' => $reason !== null ? trim($reason) : null,
        ]);

        return $period->fresh();
    }
}
