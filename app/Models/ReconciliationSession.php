<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReconciliationSession extends Model
{
    use HasFactory;

    protected $table = 'reconciliation_sessions';

    protected $fillable = [
        'session_number',
        'type',
        'bank_account_id',
        'chart_of_account_id',
        'accounting_period_id',
        'statement_start_date',
        'statement_end_date',
        'opening_balance',
        'closing_balance',
        'reconciled_balance',
        'difference_amount',
        'erp_ledger_balance',
        'total_matched_credits',
        'total_matched_debits',
        'status',
        'reconciled_at',
        'reconciled_by_user_id',
        'reopened_at',
        'reopened_by_user_id',
        'reopen_reason',
        'created_by_user_id',
        'import_hash',
        'notes',
    ];

    protected $casts = [
        'statement_start_date' => 'date',
        'statement_end_date' => 'date',
        'opening_balance' => 'float',
        'closing_balance' => 'float',
        'reconciled_balance' => 'float',
        'difference_amount' => 'float',
        'erp_ledger_balance' => 'float',
        'total_matched_credits' => 'float',
        'total_matched_debits' => 'float',
        'reconciled_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'reconciliation_session_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(ReconciliationMatch::class, 'reconciliation_session_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function chartOfAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_id');
    }

    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function reconciledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by_user_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reopenedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by_user_id');
    }
}
