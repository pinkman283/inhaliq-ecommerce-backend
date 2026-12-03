<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class GoodsReceipt extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (GoodsReceipt $receipt) {
            $immutable = ['receipt_number', 'purchase_order_id', 'vendor_id', 'received_by_user_id', 'received_date'];
            foreach ($immutable as $col) {
                if ($receipt->isDirty($col)) {
                    throw new LogicException("Posted GoodsReceipt {$receipt->receipt_number} immutable field '{$col}' cannot be altered.");
                }
            }

            if ($receipt->isDirty('status')) {
                $from = (string) ($receipt->getOriginal('status') ?: 'posted');
                $to = (string) $receipt->status;
                if (!($from === 'posted' && $to === 'reversed')) {
                    throw new LogicException("Invalid GoodsReceipt {$receipt->receipt_number} status transition from '{$from}' to '{$to}'.");
                }
            }
        });

        static::deleting(function (GoodsReceipt $receipt) {
            if (JournalEntry::where('reference_type', 'GoodsReceipt')->where('reference_id', $receipt->id)->exists()) {
                throw new LogicException("Posted GoodsReceipt {$receipt->receipt_number} cannot be deleted.");
            }
        });
    }

    protected $fillable = [
        'receipt_number',
        'purchase_order_id',
        'vendor_id',
        'received_by_user_id',
        'received_date',
        'status',
        'notes',
        'reversed_at',
        'reversed_by_user_id',
        'reversal_reason',
        'reversal_journal_entry_id',
    ];

    protected $casts = [
        'received_date' => 'date',
        'reversed_at' => 'datetime',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function receivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    public function reversedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class);
    }

    public function supplierInvoiceItems(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class, 'goods_receipt_id');
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'goods_receipt_id');
    }
}
