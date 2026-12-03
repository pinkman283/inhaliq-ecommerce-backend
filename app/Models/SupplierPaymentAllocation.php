<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SupplierPaymentAllocation extends Model
{
    use HasFactory;

    protected $table = 'supplier_payment_allocations';

    protected $fillable = [
        'allocation_number',
        'supplier_payment_id',
        'supplier_invoice_id',
        'vendor_id',
        'allocation_type',
        'allocation_date',
        'amount',
        'status',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'created_by_user_id',
        'reversed_by_user_id',
        'reversed_at',
        'reversal_reason',
    ];

    protected $casts = [
        'allocation_date' => 'date',
        'amount' => 'float',
        'reversed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (SupplierPaymentAllocation $allocation) {
            $originalStatus = (string) ($allocation->getOriginal('status') ?: 'posted');

            if (in_array($originalStatus, ['posted', 'reversed', 'cancelled'], true)) {
                $immutableFields = [
                    'allocation_number',
                    'supplier_payment_id',
                    'supplier_invoice_id',
                    'vendor_id',
                    'allocation_type',
                    'allocation_date',
                    'amount',
                ];

                foreach ($immutableFields as $col) {
                    if ($allocation->isDirty($col)) {
                        throw new LogicException(
                            "SupplierPaymentAllocation {$allocation->allocation_number} is '{$originalStatus}'; immutable field '{$col}' cannot be altered."
                        );
                    }
                }
            }

            if ($allocation->isDirty('status')) {
                $newStatus = (string) $allocation->status;
                $allowed = match ($originalStatus) {
                    'draft' => ['draft', 'posted', 'cancelled'],
                    'posted' => ['posted', 'reversed'],
                    'reversed' => ['reversed'],
                    'cancelled' => ['cancelled'],
                    default => [],
                };

                if (!in_array($newStatus, $allowed, true)) {
                    throw new LogicException(
                        "Invalid SupplierPaymentAllocation {$allocation->allocation_number} transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });

        static::deleting(function (SupplierPaymentAllocation $allocation) {
            $originalStatus = (string) ($allocation->getRawOriginal('status') ?? $allocation->status ?? 'posted');
            if ($originalStatus !== 'draft' || $allocation->journal_entry_id !== null) {
                throw new LogicException(
                    "SupplierPaymentAllocation {$allocation->allocation_number} ({$originalStatus}) cannot be deleted; use reversal instead."
                );
            }
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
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

    public function reversedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }
}
