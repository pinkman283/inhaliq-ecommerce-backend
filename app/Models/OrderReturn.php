<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class OrderReturn extends Model
{
    use HasFactory;

    protected $fillable = [
        'return_number',
        'order_id',
        'shipment_id',
        'customer_id',
        'return_type',
        'status',
        'return_reason',
        'order_total_snapshot',
        'product_subtotal_snapshot',
        'shipping_charge_snapshot',
        'amount_collected_courier',
        'amount_expected_from_customer',
        'refund_amount',
        'refund_method',
        'refund_status',
        'courier_delivery_fee',
        'courier_rto_fee',
        'courier_tracking_code',
        'inspection_status',
        'received_at',
        'inspected_at',
        'resolved_at',
        'cancelled_at',
        'cancelled_by_user_id',
        'cancellation_reason',
        'notes',
        'created_by_user_id',
        'inspected_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'order_total_snapshot' => 'float',
            'product_subtotal_snapshot' => 'float',
            'shipping_charge_snapshot' => 'float',
            'amount_collected_courier' => 'float',
            'amount_expected_from_customer' => 'float',
            'refund_amount' => 'float',
            'courier_delivery_fee' => 'float',
            'courier_rto_fee' => 'float',
            'received_at' => 'datetime',
            'inspected_at' => 'datetime',
            'resolved_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (OrderReturn $return) {
            $originalStatus = (string) ($return->getRawOriginal('status') ?? '');
            if ($originalStatus === 'cancelled') {
                $protectedFields = ['status', 'inspection_status', 'refund_status', 'refund_amount', 'received_at', 'inspected_at', 'resolved_at'];
                foreach ($protectedFields as $field) {
                    if ($return->isDirty($field)) {
                        throw new LogicException(
                            "Cancelled Return #{$return->return_number} is immutable and '{$field}' cannot be modified."
                        );
                    }
                }
            }
        });

        static::deleting(function (OrderReturn $return) {
            if (!$return->canBeHardDeleted()) {
                throw new LogicException(
                    "Return #{$return->return_number} has financial, inventory, or accounting consequences and cannot be permanently deleted. Cancel or void the return instead."
                );
            }
        });
    }

    public function canBeHardDeleted(): bool
    {
        $originalRefundStatus = (string) ($this->getRawOriginal('refund_status') ?? $this->refund_status ?? 'none');
        $originalRefundAmount = (float) ($this->getRawOriginal('refund_amount') ?? $this->refund_amount ?? 0);
        $originalInspection = (string) ($this->getRawOriginal('inspection_status') ?? $this->inspection_status ?? 'pending');
        $originalStatus = (string) ($this->getRawOriginal('status') ?? $this->status ?? '');

        if (
            in_array($originalRefundStatus, ['processed', 'store_credit_issued'], true)
            || $originalRefundAmount > 0
            || $originalInspection !== 'pending'
            || in_array($originalStatus, ['qc_completed', 'resolved'], true)
        ) {
            return false;
        }

        if (
            JournalEntry::whereIn('reference_type', ['OrderReturn', 'OrderReturnQC'])
                ->where('reference_id', $this->id)
                ->exists()
        ) {
            return false;
        }

        if (OrderPayment::where('order_return_id', $this->id)->exists()) {
            return false;
        }

        if (
            StoreCreditTransaction::where('reference_type', 'OrderReturn')
                ->where('reference_id', (string) $this->id)
                ->exists()
        ) {
            return false;
        }

        if (
            RefundAdjustment::where('order_return_id', $this->id)
                ->whereIn('status', ['draft', 'pending_approval', 'issued', 'reversed'])
                ->exists()
        ) {
            return false;
        }

        return true;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function inspectedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderReturnItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(RefundAdjustment::class, 'order_return_id')->orderBy('created_at', 'desc');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class, 'order_return_id');
    }
}
