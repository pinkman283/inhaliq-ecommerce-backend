<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class JournalEntry extends Model
{
    use HasFactory;

    protected $table = 'journal_entries';

    protected $fillable = [
        'entry_number',
        'entry_date',
        'reference_type',
        'reference_id',
        'reference_number',
        'narration',
        'status',
        'created_by_user_id',
        'posted_at',
        'posted_by_user_id',
        'is_reversed',
        'reversal_entry_id',
        'idempotency_key',
        'source_module',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'posted_at' => 'datetime',
        'is_reversed' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(function (JournalEntry $entry) {
            if ($entry->status === 'posted' || $entry->is_reversed || $entry->reversal_entry_id !== null) {
                throw new LogicException(
                    "Posted or reversed Journal Entry {$entry->entry_number} is immutable and cannot be deleted; create a reversing entry instead."
                );
            }
        });
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function postedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }

    public function reversalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_entry_id');
    }

    public function reversedByEntry(): HasOne
    {
        return $this->hasOne(JournalEntry::class, 'reversal_entry_id');
    }

    public function getTotalDebitAttribute(): float
    {
        return (float) $this->lines->sum('debit');
    }

    public function getTotalCreditAttribute(): float
    {
        return (float) $this->lines->sum('credit');
    }

    public function getIsBalancedAttribute(): bool
    {
        return round($this->total_debit, 2) === round($this->total_credit, 2);
    }
}
