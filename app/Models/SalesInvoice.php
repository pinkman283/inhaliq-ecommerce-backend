<?php

namespace App\Models;

use App\Services\DocumentSequenceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class SalesInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_VOID = 'void';

    private const IMMUTABLE_AFTER_ISSUE = [
        'invoice_number',
        'order_id',
        'revision_number',
        'previous_invoice_id',
        'order_number_snapshot',
        'order_source',
        'customer_name',
        'customer_email',
        'customer_phone',
        'shipping_address',
        'billing_address',
        'subtotal',
        'discount_amount',
        'promo_discount_amount',
        'manual_discount_amount',
        'tax_amount',
        'additional_charges_total',
        'shipping_amount',
        'total_amount',
        'pricing_breakdown',
        'currency',
        'payment_method',
        'issued_at',
        'issued_by_user_id',
    ];

    protected $fillable = [
        'invoice_number',
        'order_id',
        'status',
        'revision_number',
        'previous_invoice_id',
        'superseded_by_invoice_id',
        'order_number_snapshot',
        'order_source',
        'customer_name',
        'customer_email',
        'customer_phone',
        'shipping_address',
        'billing_address',
        'subtotal',
        'discount_amount',
        'promo_discount_amount',
        'manual_discount_amount',
        'tax_amount',
        'additional_charges_total',
        'shipping_amount',
        'total_amount',
        'pricing_breakdown',
        'currency',
        'payment_status_snapshot',
        'payment_method',
        'issued_at',
        'issued_by_user_id',
        'cancelled_at',
        'void_reason',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'revision_number' => 'integer',
            'previous_invoice_id' => 'integer',
            'superseded_by_invoice_id' => 'integer',
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'subtotal' => 'float',
            'discount_amount' => 'float',
            'promo_discount_amount' => 'float',
            'manual_discount_amount' => 'float',
            'tax_amount' => 'float',
            'additional_charges_total' => 'float',
            'shipping_amount' => 'float',
            'total_amount' => 'float',
            'pricing_breakdown' => 'array',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (SalesInvoice $invoice) {
            $status = $invoice->status ?: self::STATUS_ISSUED;
            $invoice->status = $status;
            $invoice->revision_number = $invoice->revision_number ?: 1;

            if ($status === self::STATUS_DRAFT) {
                $invoice->invoice_number = null;
                $invoice->issued_at = null;
                return;
            }

            if (empty($invoice->invoice_number)) {
                $invoice->invoice_number = DocumentSequenceService::nextInvoiceNumber();
            }

            if (empty($invoice->issued_at)) {
                $invoice->issued_at = now();
            }
        });

        static::updating(function (SalesInvoice $invoice) {
            $originalNumber = $invoice->getRawOriginal('invoice_number');
            if ($originalNumber !== null && $originalNumber !== '' && $invoice->isDirty('invoice_number')) {
                throw new LogicException('Invoice number is immutable once assigned.');
            }

            $originalOrderId = $invoice->getRawOriginal('order_id');
            if ($originalOrderId !== null && $invoice->isDirty('order_id')) {
                throw new LogicException('Originating order relationship on a persisted sales invoice cannot be changed.');
            }

            $originalStatus = $invoice->getRawOriginal('status');
            if (in_array($originalStatus, [self::STATUS_ISSUED, self::STATUS_CANCELLED, self::STATUS_VOID], true)) {
                if ($invoice->isDirty('status')) {
                    $newStatus = $invoice->status;
                    $validLifecycle = $originalStatus === self::STATUS_ISSUED
                        && in_array($newStatus, [self::STATUS_CANCELLED, self::STATUS_VOID], true);

                    if (!$validLifecycle) {
                        throw new LogicException("Invalid sales invoice status transition from '{$originalStatus}' to '{$newStatus}'.");
                    }
                }

                if ($invoice->isDirty('superseded_by_invoice_id')) {
                    $originalSuperseder = $invoice->getRawOriginal('superseded_by_invoice_id');
                    $validSingleSupersede = $originalStatus === self::STATUS_ISSUED
                        && $invoice->status === self::STATUS_VOID
                        && $originalSuperseder === null
                        && $invoice->superseded_by_invoice_id !== null;

                    if (!$validSingleSupersede) {
                        throw new LogicException('Superseding invoice link can only be set once when voiding an issued invoice.');
                    }
                }

                foreach (self::IMMUTABLE_AFTER_ISSUE as $protectedField) {
                    if ($invoice->isDirty($protectedField)) {
                        throw new LogicException("Field '{$protectedField}' is immutable once a sales invoice has been issued.");
                    }
                }
            }
        });

        static::deleting(function () {
            throw new LogicException('Sales invoices cannot be physically deleted; cancel or void the invoice to preserve financial history.');
        });
    }

    public function isLocked(): bool
    {
        return in_array($this->getRawOriginal('status') ?: $this->status, [
            self::STATUS_ISSUED,
            self::STATUS_CANCELLED,
            self::STATUS_VOID,
        ], true);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_ISSUED]);
    }

    public function isSuperseded(): bool
    {
        return $this->status === self::STATUS_VOID && $this->superseded_by_invoice_id !== null;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function previousInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_invoice_id');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_invoice_id');
    }

    public function amendmentAsPrevious(): HasOne
    {
        return $this->hasOne(OrderAmendment::class, 'previous_invoice_id');
    }

    public function amendmentAsNew(): HasOne
    {
        return $this->hasOne(OrderAmendment::class, 'new_invoice_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(RefundAdjustment::class, 'sales_invoice_id')->orderBy('created_at', 'desc');
    }
}
