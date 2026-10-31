<?php

namespace App\Observers;

use App\Models\Expense;
use App\Models\JournalEntry;
use App\Services\AccountingService;
use Illuminate\Support\Facades\Log;

class ExpenseObserver
{
    /**
     * Handle the Expense "created" event.
     */
    public function created(Expense $expense): void
    {
        try {
            if ($expense->status !== 'cancelled') {
                AccountingService::postExpense($expense);
            }
        } catch (\Throwable $e) {
            Log::error("[ExpenseObserver] Failed to post expense journal for {$expense->expense_number}: {$e->getMessage()}", [
                'expense_id' => $expense->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Handle the Expense "updated" event.
     * Reverses previous journal entry and re-posts updated entry if amount, category, or payment method changed.
     */
    public function updated(Expense $expense): void
    {
        try {
            $trackedFields = ['amount', 'expense_category_id', 'payment_method', 'status', 'expense_date'];
            $isDirty = false;
            foreach ($trackedFields as $field) {
                if ($expense->wasChanged($field)) {
                    $isDirty = true;
                    break;
                }
            }

            if (!$isDirty) {
                return;
            }

            // Find existing non-reversed journal entry
            $existing = JournalEntry::where('reference_type', 'Expense')
                ->where('reference_id', $expense->id)
                ->where('is_reversed', false)
                ->first();

            if ($existing) {
                AccountingService::reverseJournalEntry(
                    $existing,
                    "Expense {$expense->expense_number} updated to ৳{$expense->amount}"
                );
            }

            if ($expense->status !== 'cancelled') {
                AccountingService::postExpense($expense);
            }
        } catch (\Throwable $e) {
            Log::error("[ExpenseObserver] Failed to update expense journal for {$expense->expense_number}: {$e->getMessage()}", [
                'expense_id' => $expense->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Handle the Expense "deleted" event.
     * Automatically reverses the journal entry so the General Ledger remains balanced and accurate.
     */
    public function deleted(Expense $expense): void
    {
        try {
            $existing = JournalEntry::where('reference_type', 'Expense')
                ->where('reference_id', $expense->id)
                ->where('is_reversed', false)
                ->first();

            if ($existing) {
                AccountingService::reverseJournalEntry(
                    $existing,
                    "Expense {$expense->expense_number} deleted"
                );
            }
        } catch (\Throwable $e) {
            Log::error("[ExpenseObserver] Failed to reverse journal for deleted expense {$expense->expense_number}: {$e->getMessage()}", [
                'expense_id' => $expense->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}

