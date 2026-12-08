<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SalesInvoiceItem extends Model
{
    protected $fillable = [
        'sales_invoice_id',
        'order_item_id',
        'product_id',
        'variant_id',
        'sku',
        'product_name',
        'variant_name',
        'variant_attributes',
        'quantity',
        'unit_price',
        'original_unit_price',
        'is_price_overridden',
        'override_reason',
        'discount_amount',
        'promo_discount_amount',
        'manual_discount_type',
        'manual_discount_value',
        'manual_discount_amount',
        'manual_discount_reason',
        'order_manual_discount_amount',
        'tax_amount',
        'total_price',
    ];

    protected function casts(): array
    {
        return [
            'variant_attributes' => 'array',
            'quantity' => 'integer',
            'unit_price' => 'float',
            'original_unit_price' => 'float',
            'is_price_overridden' => 'boolean',
            'discount_amount' => 'float',
            'promo_discount_amount' => 'float',
            'manual_discount_value' => 'float',
            'manual_discount_amount' => 'float',
            'order_manual_discount_amount' => 'float',
            'tax_amount' => 'float',
            'total_price' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (SalesInvoiceItem $item) {
            if ($item->salesInvoice?->isLocked()) {
                throw new LogicException('Line items of an issued, cancelled, or voided sales invoice are immutable.');
            }
        });

        static::deleting(function (SalesInvoiceItem $item) {
            if ($item->salesInvoice?->isLocked()) {
                throw new LogicException('Line items of an issued, cancelled, or voided sales invoice cannot be deleted.');
            }
        });
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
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
