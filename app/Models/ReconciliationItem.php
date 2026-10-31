<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'direction',
        'matched_item_id',
        'journal_entry_line_id',
        'status',
        'notes',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'float',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ReconciliationSession::class, 'reconciliation_session_id');
    }

    public function journalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }

    public function matchedItem(): BelongsTo
    {
        return $this->belongsTo(ReconciliationItem::class, 'matched_item_id');
    }
}

