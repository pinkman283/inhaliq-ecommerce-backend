<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class RefundAdjustment extends Model
{
    use HasFactory;

    public const IMMUTABLE_AFTER_ISSUE_FIELDS = [
        'adjustment_number',
        'category',
        'settlement_channel',
        'order_id',
        'sales_invoice_id',
        'order_return_id',
        'customer_id',
        'order_payment_id',
        'store_credit_transaction_id',
        'journal_entry_id',
        'order_number_snapshot',
        'invoice_number_snapshot',
        'order_total_snapshot',
        'eligible_balance_snapshot',
        'adjustment_amount',
        'currency',
        'issued_by_user_id',
        'issued_at',
    ];

    protected $fillable = [
        'adjustment_number',
        'status',
        'category',
        'settlement_channel',
        'order_id',
        'sales_invoice_id',
        'order_return_id',
        'customer_id',
        'order_payment_id',
        'store_credit_transaction_id',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'order_number_snapshot',
        'invoice_number_snapshot',
        'order_total_snapshot',
        'eligible_balance_snapshot',
        'adjustment_amount',
        'currency',
        'inventory_restocked',
        'reason',
        'internal_notes',
        'created_by_user_id',
        'approved_by_user_id',
        'issued_by_user_id',
        'issued_at',
        'reversed_by_user_id',
        'reversed_at',
        'reversal_reason',
        'cancelled_by_user_id',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'order_total_snapshot' => 'float',
        'eligible_balance_snapshot' => 'float',
        'adjustment_amount' => 'float',
        'inventory_restocked' => 'boolean',
        'issued_at' => 'datetime',
        'reversed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (RefundAdjustment $adjustment) {
            $originalStatus = (string) $adjustment->getOriginal('status');

            if ($originalStatus === 'cancelled' && $adjustment->isDirty(['status', 'adjustment_amount', 'journal_entry_id', 'order_payment_id', 'store_credit_transaction_id'])) {
                throw new LogicException("Cancelled adjustment #{$adjustment->adjustment_number} cannot be modified or re-issued.");
            }

            if ($originalStatus === 'reversed') {
                throw new LogicException("Reversed adjustment #{$adjustment->adjustment_number} is permanently immutable.");
            }

            if ($originalStatus === 'issued') {
                if ((string) $adjustment->status !== 'reversed' && $adjustment->isDirty('status')) {
                    throw new LogicException("Issued adjustment #{$adjustment->adjustment_number} may only transition to 'reversed'.");
                }
                foreach (self::IMMUTABLE_AFTER_ISSUE_FIELDS as $field) {
                    if ($adjustment->isDirty($field)) {
                        throw new LogicException("Financial field '{$field}' on issued adjustment #{$adjustment->adjustment_number} is immutable.");
                    }
                }
            }
        });

        static::deleting(function (RefundAdjustment $adjustment) {
            if (in_array((string) $adjustment->status, ['issued', 'reversed'], true)) {
                throw new LogicException("Issued or reversed adjustment #{$adjustment->adjustment_number} cannot be deleted; issue a reversal instead.");
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class, 'order_return_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function orderPayment(): BelongsTo
    {
        return $this->belongsTo(OrderPayment::class, 'order_payment_id');
    }

    public function storeCreditTransaction(): BelongsTo
    {
        return $this->belongsTo(StoreCreditTransaction::class, 'store_credit_transaction_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RefundAdjustmentItem::class);
    }
}
