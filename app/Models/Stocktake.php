<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stocktake extends Model
{
    protected $fillable = [
        'stocktake_number',
        'title',
        'scope_type',
        'category_id',
        'status',
        'count_date',
        'posting_date',
        'snapshot_at',
        'snapshot_version_hash',
        'variance_coa_id',
        'total_skus_counted',
        'total_system_qty',
        'total_counted_qty',
        'total_gain_qty',
        'total_loss_qty',
        'total_gain_value',
        'total_loss_value',
        'net_variance_value',
        'stale_detected',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'created_by_user_id',
        'submitted_by_user_id',
        'submitted_at',
        'approved_by_user_id',
        'approved_at',
        'posted_by_user_id',
        'posted_at',
        'reversed_by_user_id',
        'reversed_at',
        'reverse_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'count_date' => 'date:Y-m-d',
            'posting_date' => 'date:Y-m-d',
            'snapshot_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
            'total_skus_counted' => 'integer',
            'total_system_qty' => 'integer',
            'total_counted_qty' => 'integer',
            'total_gain_qty' => 'integer',
            'total_loss_qty' => 'integer',
            'total_gain_value' => 'float',
            'total_loss_value' => 'float',
            'net_variance_value' => 'float',
            'stale_detected' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(StocktakeItem::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function varianceAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'variance_coa_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function submittedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function postedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }

    public function reversedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }
}
