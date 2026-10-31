<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use Carbon\Carbon;
use InvalidArgumentException;

class PeriodLockGuard
{
    /**
     * Assert that the accounting period for the given date is open.
     * Throws InvalidArgumentException if the period is closed.
     *
     * @param string|Carbon $date
     * @return AccountingPeriod|null
     * @throws InvalidArgumentException
     */
    public static function assertOpen($date): ?AccountingPeriod
    {
        $d = Carbon::parse($date)->toDateString();

        $period = AccountingPeriod::where('start_date', '<=', $d)
            ->where('end_date', '>=', $d)
            ->first();

        if ($period && $period->status === 'closed') {
            throw new InvalidArgumentException(
                "Accounting period '{$period->period_name}' is LOCKED and CLOSED. No transactions can be posted for {$d}."
            );
        }

        return $period;
    }

    /**
     * Check if a date is open without throwing an exception.
     *
     * @param string|Carbon $date
     * @return bool
     */
    public static function isOpen($date): bool
    {
        try {
            self::assertOpen($date);
            return true;
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * Close an accounting period.
     */
    public static function closePeriod(AccountingPeriod $period, ?int $userId = null): AccountingPeriod
    {
        $period->update([
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by_user_id' => $userId,
        ]);

        return $period;
    }

    /**
     * Reopen an accounting period (governance authorized action).
     */
    public static function reopenPeriod(AccountingPeriod $period): AccountingPeriod
    {
        $period->update([
            'status' => 'open',
            'closed_at' => null,
            'closed_by_user_id' => null,
        ]);

        return $period;
    }
}

