<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OrderPayment extends Model
{
    use HasFactory;

    protected $table = 'order_payments';

    protected $fillable = [
        'order_id',
        'order_return_id',
        'payment_number',
        'payment_method',
        'provider',
        'transaction_id',
        'amount',
        'currency',
        'status', // pending, completed, failed, refunded, partially_refunded
        'type',   // collection, partial_payment, full_payment, refund, advance
        'collected_at',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'collected_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (OrderPayment $payment) {
            $hasJe = JournalEntry::where('reference_type', 'OrderPayment')
                ->where('reference_id', $payment->id)
                ->exists();
            if ($hasJe || $payment->status === 'completed') {
                throw new LogicException(
                    "Completed or ledger-posted OrderPayment {$payment->payment_number} cannot be deleted."
                );
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class, 'order_return_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Generate unique sequential payment number: PAY-YYYYMMDD-00000N
     */
    public static function generatePaymentNumber(): string
    {
        return \App\Services\DocumentSequenceService::nextOrderPaymentNumber();
    }
}
