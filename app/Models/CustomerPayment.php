<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CustomerPayment extends Model
{
    use HasFactory;

    protected $table = 'customer_payments';

    protected static function booted(): void
    {
        static::deleting(function (CustomerPayment $payment) {
            if (JournalEntry::where('reference_type', 'CustomerPayment')->where('reference_id', $payment->id)->exists()) {
                throw new LogicException("Posted CustomerPayment {$payment->payment_number} cannot be deleted.");
            }
        });
    }

    protected $fillable = [
        'payment_number',
        'order_id',
        'user_id',
        'amount',
        'payment_method',
        'bank_account_id',
        'payment_date',
        'reference_number',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount' => 'float',
        'payment_date' => 'date',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
