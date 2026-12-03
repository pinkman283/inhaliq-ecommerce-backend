<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefundAdjustmentItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'refund_adjustment_id',
        'order_item_id',
        'order_return_item_id',
        'product_name_snapshot',
        'quantity',
        'amount',
        'memo',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'amount' => 'float',
    ];

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(RefundAdjustment::class, 'refund_adjustment_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function orderReturnItem(): BelongsTo
    {
        return $this->belongsTo(OrderReturnItem::class, 'order_return_item_id');
    }
}
