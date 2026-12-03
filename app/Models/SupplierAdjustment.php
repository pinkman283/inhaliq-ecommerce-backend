<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SupplierAdjustment extends Model
{
    use HasFactory;

    protected $table = 'supplier_adjustments';

    protected $fillable = [
        'adjustment_number',
        'vendor_id',
        'purchase_order_id',
        'supplier_invoice_id',
        'purchase_return_id',
        'related_supplier_payment_id',
        'related_adjustment_id',
        'adjustment_type',
        'category',
        'status',
        'adjustment_date',
        'amount',
        'credited_ap_amount',
        'unsettled_claim_amount',
        'settlement_account_code',
        'bank_account_id',
        'payment_method',
        'reference_number',
        'active_reference_key',
        'reason',
        'notes',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'posted_by_user_id',
        'posted_at',
        'reversed_by_user_id',
        'reversed_at',
        'reversal_reason',
        'cancelled_by_user_id',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'adjustment_date' => 'date',
        'amount' => 'float',
        'credited_ap_amount' => 'float',
        'unsettled_claim_amount' => 'float',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (SupplierAdjustment $adj) {
            $originalStatus = (string) ($adj->getOriginal('status') ?: 'draft');

            if (in_array($originalStatus, ['posted', 'reversed', 'cancelled'], true)) {
                $immutableFields = [
                    'adjustment_number',
                    'vendor_id',
                    'purchase_order_id',
                    'supplier_invoice_id',
                    'purchase_return_id',
                    'related_supplier_payment_id',
                    'related_adjustment_id',
                    'adjustment_type',
                    'category',
                    'adjustment_date',
                    'amount',
                    'credited_ap_amount',
                    'settlement_account_code',
                    'bank_account_id',
                    'payment_method',
                    'reference_number',
                    'reason',
                ];

                foreach ($immutableFields as $col) {
                    if ($adj->isDirty($col)) {
                        throw new LogicException(
                            "SupplierAdjustment {$adj->adjustment_number} is '{$originalStatus}'; immutable field '{$col}' cannot be altered."
                        );
                    }
                }
            }

            if ($adj->isDirty('status')) {
                $newStatus = (string) $adj->status;
                $allowed = match ($originalStatus) {
                    'draft' => ['draft', 'pending_approval', 'posted', 'cancelled'],
                    'pending_approval' => ['draft', 'pending_approval', 'posted', 'cancelled'],
                    'posted' => ['posted', 'reversed'],
                    'reversed' => ['reversed'],
                    'cancelled' => ['cancelled'],
                    default => [],
                };

                if (!in_array($newStatus, $allowed, true)) {
                    throw new LogicException(
                        "Invalid SupplierAdjustment {$adj->adjustment_number} transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });

        static::deleting(function (SupplierAdjustment $adj) {
            $originalStatus = (string) ($adj->getRawOriginal('status') ?? $adj->status ?? 'draft');
            if ($originalStatus !== 'draft' || $adj->journal_entry_id !== null) {
                throw new LogicException(
                    "SupplierAdjustment {$adj->adjustment_number} ({$originalStatus}) cannot be deleted; use cancel or reversal instead."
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

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function relatedSupplierPayment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'related_supplier_payment_id');
    }

    public function relatedAdjustment(): BelongsTo
    {
        return $this->belongsTo(SupplierAdjustment::class, 'related_adjustment_id');
    }

    public function childSettlements(): HasMany
    {
        return $this->hasMany(SupplierAdjustment::class, 'related_adjustment_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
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

    public function postedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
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
