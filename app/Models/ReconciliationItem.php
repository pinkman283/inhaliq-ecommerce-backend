<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReconciliationItem extends Model
{
    use HasFactory;

    protected $table = 'reconciliation_items';

    protected $fillable = [
        'reconciliation_session_id',
        'item_type',
        'transaction_date',
        'reference_number',
        'description',
        'amount',
        'matched_amount',
        'direction',
        'matched_item_id',
        'journal_entry_line_id',
        'adjustment_journal_entry_id',
        'status',
        'notes',
        'external_line_hash',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'float',
        'matched_amount' => 'float',
    ];

    protected $appends = ['remaining_amount'];

    public function getRemainingAmountAttribute(): float
    {
        return round(max(0.00, (float) $this->amount - (float) ($this->matched_amount ?? 0)), 2);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(ReconciliationSession::class, 'reconciliation_session_id');
    }

    public function journalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }

    public function adjustmentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'adjustment_journal_entry_id');
    }

    public function matchedItem(): BelongsTo
    {
        return $this->belongsTo(ReconciliationItem::class, 'matched_item_id');
    }

    public function statementMatches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class, 'statement_item_id');
    }

    public function ledgerMatches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class, 'ledger_item_id');
    }
}
