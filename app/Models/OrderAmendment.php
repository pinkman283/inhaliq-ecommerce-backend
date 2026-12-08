<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable append-only amendment audit record (`AMD-YYYY-NNNNNN`) tracking
 * order item/financial changes and linked SalesInvoice revisions.
 */
class OrderAmendment extends Model
{
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    public $timestamps = false;

    protected $fillable = [
        'order_id',
        'amendment_number',
        'idempotency_key',
        'actor_user_id',
        'order_number_snapshot',
        'reason',
        'internal_notes',
        'repricing_mode',
        'shipping_mode',
        'subtotal_delta',
        'discount_delta',
        'additional_charges_delta',
        'shipping_delta',
        'tax_delta',
        'store_credit_delta',
        'total_delta',
        'cogs_delta',
        'before_snapshot',
        'after_snapshot',
        'item_diffs',
        'previous_invoice_id',
        'new_invoice_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_delta' => 'float',
            'discount_delta' => 'float',
            'additional_charges_delta' => 'float',
            'shipping_delta' => 'float',
            'tax_delta' => 'float',
            'store_credit_delta' => 'float',
            'total_delta' => 'float',
            'cogs_delta' => 'float',
            'before_snapshot' => 'array',
            'after_snapshot' => 'array',
            'item_diffs' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (OrderAmendment $amendment) {
            if (empty($amendment->created_at)) {
                $amendment->created_at = now();
            }
        });

        static::updating(function () {
            throw new LogicException('Order amendment records are permanently immutable and cannot be modified.');
        });

        static::deleting(function () {
            throw new LogicException('Order amendment records are permanently immutable and cannot be deleted.');
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function previousInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'previous_invoice_id');
    }

    public function newInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'new_invoice_id');
    }
}
