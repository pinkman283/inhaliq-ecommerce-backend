<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PurchaseReturnItem extends Model
{
    use HasFactory;

    protected $table = 'purchase_return_items';

    protected $fillable = [
        'purchase_return_id',
        'goods_receipt_item_id',
        'purchase_order_item_id',
        'inventory_cost_layer_id',
        'layer_consumptions',
        'product_id',
        'variant_id',
        'quantity',
        'layer_unit_cost',
        'credit_unit_cost',
        'inventory_cost_total',
        'line_total',
        'variance_amount',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'layer_unit_cost' => 'float',
        'credit_unit_cost' => 'float',
        'inventory_cost_total' => 'float',
        'line_total' => 'float',
        'variance_amount' => 'float',
        'layer_consumptions' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (PurchaseReturnItem $item) {
            $parentStatus = (string) ($item->purchaseReturn?->status ?? 'draft');
            if (in_array($parentStatus, ['dispatched', 'settled', 'reversed', 'cancelled'], true)
                && ($item->isDirty('quantity') || $item->isDirty('credit_unit_cost') || $item->isDirty('line_total') || $item->isDirty('goods_receipt_item_id'))
            ) {
                throw new LogicException("Cannot modify line items of non-draft PurchaseReturn ({$parentStatus}).");
            }
        });

        static::deleting(function (PurchaseReturnItem $item) {
            $parentStatus = (string) ($item->purchaseReturn?->status ?? 'draft');
            if (!in_array($parentStatus, ['draft', 'approved'], true)) {
                throw new LogicException("Cannot delete line items of non-draft PurchaseReturn ({$parentStatus}).");
            }
        });
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function inventoryCostLayer(): BelongsTo
    {
        return $this->belongsTo(InventoryCostLayer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
