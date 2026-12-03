<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SupplierInvoice extends Model
{
    use HasFactory;

    protected $table = 'supplier_invoices';

    protected $fillable = [
        'invoice_number',
        'vendor_id',
        'purchase_order_id',
        'vendor_invoice_number',
        'active_duplicate_key',
        'bill_type',
        'status',
        'match_status',
        'invoice_date',
        'due_date',
        'received_date',
        'payment_terms_snapshot',
        'subtotal',
        'shipping_amount',
        'other_charges',
        'matched_grni_amount',
        'variance_amount',
        'total_amount',
        'paid_amount',
        'credited_amount',
        'debit_adjustment_amount',
        'variance_exceeds_tolerance',
        'discrepancy_summary',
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
        'notes',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'due_date' => 'date',
        'received_date' => 'date',
        'subtotal' => 'float',
        'shipping_amount' => 'float',
        'other_charges' => 'float',
        'matched_grni_amount' => 'float',
        'variance_amount' => 'float',
        'total_amount' => 'float',
        'paid_amount' => 'float',
        'credited_amount' => 'float',
        'debit_adjustment_amount' => 'float',
        'variance_exceeds_tolerance' => 'boolean',
        'discrepancy_summary' => 'array',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected $appends = ['due_amount'];

    protected static function booted(): void
    {
        static::updating(function (SupplierInvoice $bill) {
            $originalStatus = (string) ($bill->getOriginal('status') ?: 'draft');

            if (in_array($originalStatus, ['posted', 'partially_paid', 'paid', 'reversed', 'cancelled'], true)) {
                $immutableFields = [
                    'invoice_number',
                    'vendor_id',
                    'purchase_order_id',
                    'vendor_invoice_number',
                    'bill_type',
                    'invoice_date',
                    'due_date',
                    'received_date',
                    'payment_terms_snapshot',
                    'subtotal',
                    'shipping_amount',
                    'other_charges',
                    'matched_grni_amount',
                    'variance_amount',
                    'total_amount',
                    'variance_exceeds_tolerance',
                ];

                foreach ($immutableFields as $col) {
                    if ($bill->isDirty($col)) {
                        throw new LogicException(
                            "SupplierInvoice {$bill->invoice_number} is '{$originalStatus}'; immutable field '{$col}' cannot be altered."
                        );
                    }
                }
            }

            if ($bill->isDirty('status')) {
                $newStatus = (string) $bill->status;
                $allowed = match ($originalStatus) {
                    'draft' => ['draft', 'pending_approval', 'posted', 'cancelled'],
                    'pending_approval' => ['draft', 'pending_approval', 'posted', 'cancelled'],
                    'posted' => ['posted', 'partially_paid', 'paid', 'reversed'],
                    'partially_paid' => ['partially_paid', 'paid', 'posted'],
                    'paid' => ['paid', 'partially_paid', 'posted'],
                    'reversed' => ['reversed'],
                    'cancelled' => ['cancelled'],
                    default => [],
                };

                if (!in_array($newStatus, $allowed, true)) {
                    throw new LogicException(
                        "Invalid SupplierInvoice {$bill->invoice_number} status transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });

        static::deleting(function (SupplierInvoice $bill) {
            $originalStatus = (string) ($bill->getRawOriginal('status') ?? $bill->status ?? 'draft');
            if ($originalStatus !== 'draft' || $bill->journal_entry_id !== null) {
                throw new LogicException(
                    "SupplierInvoice {$bill->invoice_number} ({$originalStatus}) cannot be deleted; use cancel or reversal instead."
                );
            }
        });
    }

    public static function normalizeDuplicateKey(int $vendorId, string $vendorInvoiceNumber): string
    {
        $normalizedRef = strtoupper(preg_replace('/\s+/', ' ', trim($vendorInvoiceNumber)) ?? trim($vendorInvoiceNumber));
        return "{$vendorId}:{$normalizedRef}";
    }

    public function getDueAmountAttribute(): float
    {
        return max(
            0.00,
            round(
                (float) $this->total_amount + (float) $this->debit_adjustment_amount - (float) $this->paid_amount - (float) $this->credited_amount,
                2
            )
        );
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class);
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class, 'supplier_invoice_id');
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'supplier_invoice_id');
    }

    public function supplierAdjustments(): HasMany
    {
        return $this->hasMany(SupplierAdjustment::class, 'supplier_invoice_id');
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
