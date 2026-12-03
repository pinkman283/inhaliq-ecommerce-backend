<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SupplierInvoiceItem extends Model
{
    use HasFactory;

    protected $table = 'supplier_invoice_items';

    protected $fillable = [
        'supplier_invoice_id',
        'purchase_order_id',
        'purchase_order_item_id',
        'goods_receipt_id',
        'goods_receipt_item_id',
        'product_id',
        'variant_id',
        'expense_coa_id',
        'description',
        'sku',
        'quantity',
        'unit_cost',
        'po_unit_cost_snapshot',
        'grn_unit_cost_snapshot',
        'matched_grni_amount',
        'variance_amount',
        'line_total',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost' => 'float',
        'po_unit_cost_snapshot' => 'float',
        'grn_unit_cost_snapshot' => 'float',
        'matched_grni_amount' => 'float',
        'variance_amount' => 'float',
        'line_total' => 'float',
    ];

    protected static function booted(): void
    {
        $guard = function (SupplierInvoiceItem $item, string $op) {
            $bill = $item->supplierInvoice;
            if ($bill && in_array((string) $bill->status, ['posted', 'partially_paid', 'paid', 'reversed', 'cancelled'], true)) {
                throw new LogicException(
                    "SupplierInvoice {$bill->invoice_number} is {$bill->status}; invoice items cannot be {$op}."
                );
            }
        };

        static::updating(fn (SupplierInvoiceItem $item) => $guard($item, 'modified'));
        static::deleting(fn (SupplierInvoiceItem $item) => $guard($item, 'deleted'));
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'purchase_order_item_id');
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'expense_coa_id');
    }
}
