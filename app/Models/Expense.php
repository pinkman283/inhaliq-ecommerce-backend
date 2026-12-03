<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Expense extends Model
{
    use HasFactory;

    protected $fillable = [
        'expense_number',
        'expense_category_id',
        'title',
        'amount',
        'expense_date',
        'payee_vendor_id',
        'payee_name',
        'payment_method',
        'bank_account_id',
        'reference_number',
        'receipt_attachment_url',
        'notes',
        'status',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'cancelled_at',
        'cancelled_by_user_id',
        'cancellation_reason',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'expense_date' => 'date',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Expense $expense) {
            if (!$expense->canBeHardDeleted()) {
                throw new LogicException(
                    "Expense #{$expense->expense_number} is posted to the general ledger and cannot be deleted. Cancel or void the expense to preserve the audit trail."
                );
            }
        });
    }

    public function canBeHardDeleted(): bool
    {
        $originalStatus = (string) ($this->getRawOriginal('status') ?? $this->status ?? '');
        if ($originalStatus !== 'draft') {
            return false;
        }

        return !JournalEntry::where('reference_type', 'Expense')
            ->where('reference_id', $this->id)
            ->exists();
    }

    public function isPostedToLedger(): bool
    {
        return JournalEntry::where('reference_type', 'Expense')
            ->where('reference_id', $this->id)
            ->exists();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    public function payeeVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'payee_vendor_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
