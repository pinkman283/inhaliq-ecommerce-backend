<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SupplierPayment extends Model
{
    use HasFactory;

    protected $table = 'supplier_payments';

    protected $fillable = [
        'payment_number',
        'payment_type',
        'status',
        'purchase_order_id',
        'vendor_id',
        'amount',
        'applied_amount',
        'refunded_amount',
        'payment_method',
        'bank_account_id',
        'payment_date',
        'reference_number',
        'active_reference_key',
        'notes',
        'requires_approval',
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
        'amount' => 'float',
        'applied_amount' => 'float',
        'refunded_amount' => 'float',
        'requires_approval' => 'boolean',
        'payment_date' => 'date',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'reversed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected $appends = ['unapplied_amount'];

    protected static function booted(): void
    {
        static::updating(function (SupplierPayment $payment) {
            $originalStatus = (string) ($payment->getOriginal('status') ?: 'posted');

            if (in_array($originalStatus, ['posted', 'reversed', 'cancelled'], true)) {
                $immutableFields = [
                    'payment_number',
                    'payment_type',
                    'vendor_id',
                    'purchase_order_id',
                    'amount',
                    'payment_method',
                    'bank_account_id',
                    'payment_date',
                    'reference_number',
                ];

                foreach ($immutableFields as $col) {
                    if ($payment->isDirty($col)) {
                        throw new LogicException(
                            "SupplierPayment {$payment->payment_number} is '{$originalStatus}'; immutable field '{$col}' cannot be altered."
                        );
                    }
                }
            }

            if ($payment->isDirty('status')) {
                $newStatus = (string) $payment->status;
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
                        "Invalid SupplierPayment {$payment->payment_number} status transition from '{$originalStatus}' to '{$newStatus}'."
                    );
                }
            }
        });

        static::deleting(function (SupplierPayment $payment) {
            $originalStatus = (string) ($payment->getRawOriginal('status') ?? $payment->status ?? 'posted');
            $hasJe = $payment->journal_entry_id !== null
                || JournalEntry::where('reference_type', 'SupplierPayment')->where('reference_id', $payment->id)->exists();

            if ($originalStatus !== 'draft' || $hasJe) {
                throw new LogicException("SupplierPayment {$payment->payment_number} ({$originalStatus}) cannot be deleted; use cancel or reversal instead.");
            }
        });
    }

    public static function normalizeReferenceKey(int $vendorId, ?string $referenceNumber): ?string
    {
        $trimmed = trim((string) ($referenceNumber ?? ''));
        if ($trimmed === '') {
            return null;
        }
        $normalizedRef = strtoupper(preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed);
        return "{$vendorId}:{$normalizedRef}";
    }

    public function getUnappliedAmountAttribute(): float
    {
        return max(0.00, round((float) $this->amount - (float) $this->applied_amount - (float) $this->refunded_amount, 2));
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class, 'supplier_payment_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(SupplierAdjustment::class, 'related_supplier_payment_id');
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
