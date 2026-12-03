<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoodsReceiptItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'goods_receipt_id',
        'purchase_order_item_id',
        'product_id',
        'variant_id',
        'quantity_received',
        'quantity_damaged',
        'quantity_rejected',
        'quantity_returned',
        'quantity_returned_billed',
        'quantity_billed',
        'unit_cost',
        'total_cost',
    ];

    protected $casts = [
        'quantity_received' => 'integer',
        'quantity_damaged' => 'integer',
        'quantity_rejected' => 'integer',
        'quantity_returned' => 'integer',
        'quantity_returned_billed' => 'integer',
        'quantity_billed' => 'integer',
        'unit_cost' => 'float',
        'total_cost' => 'float',
    ];

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function costLayers(): HasMany
    {
        return $this->hasMany(InventoryCostLayer::class);
    }

    public function supplierInvoiceItems(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class, 'goods_receipt_item_id');
    }

    public function purchaseReturnItems(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class, 'goods_receipt_item_id');
    }

    public function getRemainingBillableQuantityAttribute(): int
    {
        $unbilledReturned = max(0, (int) $this->quantity_returned - (int) $this->quantity_returned_billed);
        return max(0, (int) $this->quantity_received - $unbilledReturned - (int) $this->quantity_billed);
    }

    public function getRemainingReturnableQuantityAttribute(): int
    {
        return max(0, (int) $this->quantity_received - (int) $this->quantity_returned);
    }
}
