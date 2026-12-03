<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReconciliationMatch extends Model
{
    use HasFactory;

    protected $table = 'reconciliation_matches';

    protected $fillable = [
        'reconciliation_session_id',
        'statement_item_id',
        'ledger_item_id',
        'journal_entry_line_id',
        'matched_amount',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'matched_amount' => 'float',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(ReconciliationSession::class, 'reconciliation_session_id');
    }

    public function statementItem(): BelongsTo
    {
        return $this->belongsTo(ReconciliationItem::class, 'statement_item_id');
    }

    public function ledgerItem(): BelongsTo
    {
        return $this->belongsTo(ReconciliationItem::class, 'ledger_item_id');
    }

    public function journalEntryLine(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
