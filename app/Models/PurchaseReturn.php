<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PurchaseReturn extends Model
{
    use HasFactory;

    protected $table = 'purchase_returns';

    protected $fillable = [
        'return_number',
        'vendor_id',
        'purchase_order_id',
        'goods_receipt_id',
        'supplier_invoice_id',
        'status',
        'return_date',
        'reason_category',
        'reason',
        'external_reference',
        'active_reference_key',
        'allow_fungible_fifo_fallback',
        'total_inventory_cost',
        'total_vendor_credit',
        'variance_amount',
        'settlement_target',
        'credited_ap_amount',
        'unsettled_claim_amount',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'dispatched_by_user_id',
        'dispatched_at',
        'reversed_by_user_id',
        'reversed_at',
        'reversal_reason',
        'cancelled_by_user_id',
        'cancelled_at',
        'cancellation_reason',
        'notes',
    ];

    protected $casts = [
        'return_date' => 'date',
        'allow_fungible_fifo_fallback' => 'boolean',
        'total_inventory_cost' => 'float',
        'total_vendor_credit' => 'float',
        'variance_amount' => 'float',
        'credited_ap_amount' => 'float',
        'unsettled_claim_amount' => 'float',
        'approved_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'reversed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (PurchaseReturn $ret) {
            $originalStatus = (string) ($ret->getOriginal('status') ?: 'draft');

            if (in_array($originalStatus, ['dispatched', 'settled', 'reversed', 'cancelled'], true)) {
                $immutableFields = [
                    'return_number',
                    'vendor_id',
                    'purchase_order_id',
                    'goods_receipt_id',
                    'supplier_invoice_id',
                    'return_date',
                    'reason_category',
                    'reason',
                    'external_reference',
                    'allow_fungible_fifo_fallback',
                    'total_inventory_cost',
                    'total_vendor_credit',
                    'variance_amount',
                    'settlement_target',
                    'credited_ap_amount',
                ];

                foreach ($immutableFields as $col) {
                    if ($ret->isDirty($col)) {
                        throw new LogicException(
                            "PurchaseReturn {$ret->return_number} is '{$originalStatus}'; immutable field '{$col}' cannot be altered."
                        );
                    }
                }
            }

            if ($ret->isDirty('status')) {
                $newStatus = (string) $ret->status;
                $allowed = match ($originalStatus) {
                    'draft' => ['draft', 'approved', 'dispatched', 'cancelled'],
                    'approved' => ['draft', 'approved', 'dispatched', 'cancelled'],
                    'dispatched' => ['dispatched', 'settled', 'reversed'],
                    'settled' => ['settled', 'dispatched'],
                    'reversed' => ['reversed'],
                    'cancelled' => ['cancelled'],
                    default => [],
                };

                if (!in_array($newStatus, $allowed, true)) {
                    throw new LogicException(
                        "Invalid PurchaseReturn {$ret->return_number} transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });

        static::deleting(function (PurchaseReturn $ret) {
            $originalStatus = (string) ($ret->getRawOriginal('status') ?? $ret->status ?? 'draft');
            if ($originalStatus !== 'draft' || $ret->journal_entry_id !== null) {
                throw new LogicException(
                    "PurchaseReturn {$ret->return_number} ({$originalStatus}) cannot be deleted; use cancel or reversal instead."
                );
            }
        });
    }

    public static function normalizeReferenceKey(int $vendorId, ?string $ref): ?string
    {
        $trimmed = trim((string) ($ref ?? ''));
        if ($trimmed === '') {
            return null;
        }
        $normalized = strtoupper(preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed);
        return "{$vendorId}:{$normalized}";
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(SupplierAdjustment::class, 'purchase_return_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function dispatchedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by_user_id');
    }

    public function reversedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
