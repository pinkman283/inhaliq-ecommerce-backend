<?php

namespace App\Models;

use App\Services\DocumentSequenceService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'order_number',
        'order_source',
        'origin_type',
        'source_domain',
        'acquisition_channel',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'fbclid',
        'gclid',
        'ttclid',
        'referrer_host',
        'landing_page',
        'first_touch_channel',
        'first_touch_source',
        'first_touch_medium',
        'first_touch_campaign',
        'first_touch_term',
        'first_touch_content',
        'first_touch_referrer_host',
        'first_touch_landing_page',
        'first_touch_at',
        'last_touch_at',
        'pos_register_session_id',
        'cashier_user_id',
        'customer_name',
        'customer_email',
        'customer_phone',
        'shipping_address',
        'shipping_city_id',
        'shipping_zone_id',
        'shipping_area_id',
        'billing_address',
        'subtotal',
        'tax_amount',
        'shipping_amount',
        'discount_amount',
        'total_amount',
        'cogs_amount',
        'gross_profit',
        'cash_received',
        'change_returned',
        'payment_status',
        'payment_method',
        'payment_transaction_id',
        'order_status',
        'return_status',
        'amount_collected_courier',
        'amount_remitted_merchant',
        'amount_refunded',
        'non_cash_credited_amount',
        'shipping_method',
        'tracking_code',
        'carrier',
        'notes',
        'coupon_code',
        'promotion_id',
        'store_credit_amount',
        'promotion_discount_details',
        'ip_address',
        'device_type',
        'os',
        'browser',
        'telemetry_session_id',
        'ga_client_id',
        'ga_session_id',
        'analytics_consent',
        'marketing_consent',
        'fbp',
        'shipped_at',
        'delivered_at',
    ];

    protected $hidden = [
        'cogs_amount',
        'gross_profit',
        'pos_register_session_id',
        'cashier_user_id',
        'ip_address',
        'telemetry_session_id',
        'ga_client_id',
        'ga_session_id',
        'fbp',
    ];

    protected function casts(): array
    {
        return [
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'subtotal' => 'float',
            'tax_amount' => 'float',
            'shipping_amount' => 'float',
            'discount_amount' => 'float',
            'store_credit_amount' => 'float',
            'amount_collected_courier' => 'float',
            'amount_remitted_merchant' => 'float',
            'amount_refunded' => 'float',
            'non_cash_credited_amount' => 'float',
            'total_amount' => 'float',
            'cogs_amount' => 'float',
            'gross_profit' => 'float',
            'cash_received' => 'float',
            'change_returned' => 'float',
            'promotion_discount_details' => 'array',
            'analytics_consent' => 'boolean',
            'marketing_consent' => 'boolean',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'first_touch_at' => 'datetime',
            'last_touch_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                $order->order_number = DocumentSequenceService::nextOrderNumber();
            }
        });

        static::updating(function (Order $order) {
            $originalNumber = $order->getRawOriginal('order_number');
            if ($originalNumber !== null && $originalNumber !== '' && $order->isDirty('order_number')) {
                throw new LogicException('Order number cannot be modified once persisted.');
            }
        });
    }

    protected $appends = ['invoice_number'];

    public function getInvoiceNumberAttribute(): ?string
    {
        if ($this->relationLoaded('salesInvoice')) {
            return $this->getRelation('salesInvoice')?->invoice_number;
        }

        if (!$this->exists) {
            return null;
        }

        return $this->salesInvoice()->value('invoice_number');
    }

    public function salesInvoice(): HasOne
    {
        return $this->hasOne(SalesInvoice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    public function cashierUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    public function posSession(): BelongsTo
    {
        return $this->belongsTo(PosRegisterSession::class, 'pos_register_session_id');
    }

    public function posRegisterSession(): BelongsTo
    {
        return $this->belongsTo(PosRegisterSession::class, 'pos_register_session_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function orderItemCostLayers(): \Illuminate\Database\Eloquent\Relations\HasManyThrough
    {
        return $this->hasManyThrough(OrderItemCostLayer::class, OrderItem::class);
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    public function redemption(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PromotionRedemption::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->latest();
    }

    public function latestShipment(): HasOne
    {
        return $this->hasOne(Shipment::class)->latestOfMany();
    }

    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class)->latest();
    }

    public function latestReturn(): HasOne
    {
        return $this->hasOne(OrderReturn::class)->latestOfMany();
    }

    public function timelineEvents(): HasMany
    {
        return $this->hasMany(OrderTimelineEvent::class)->orderBy('created_at', 'asc');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->orderBy('created_at', 'asc');
    }

    public function customerPayments(): HasMany
    {
        return $this->hasMany(CustomerPayment::class)->orderBy('created_at', 'asc');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(RefundAdjustment::class)->orderBy('created_at', 'desc');
    }

    public function conversionDispatches(): HasMany
    {
        return $this->hasMany(ConversionDispatch::class)->orderBy('id', 'asc');
    }

    public function purchaseEventId(): string
    {
        return 'purchase_' . $this->order_number;
    }

    public function orderPlacedEventId(): string
    {
        return 'order_placed_' . $this->order_number;
    }

    /**
     * Compute total collected amount from payment ledger.
     */
    public function getPaidAmountAttribute(): float
    {
        if ($this->relationLoaded('payments')) {
            $ledgerPaid = (float) $this->payments
                ->where('status', 'completed')
                ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
                ->sum('amount');
        } else {
            $ledgerPaid = (float) $this->payments()
                ->where('status', 'completed')
                ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
                ->sum('amount');
        }

        // Include courier collected amount if no ledger records exist yet (backward compatibility)
        if ($ledgerPaid <= 0 && (float) ($this->amount_collected_courier ?? 0) > 0) {
            return (float) $this->amount_collected_courier;
        }

        return round($ledgerPaid, 2);
    }

    /**
     * Effective collectible order total after approved non-cash receivable waivers.
     */
    public function getEffectiveCollectibleTotalAttribute(): float
    {
        $total = round((float) $this->total_amount, 2);
        $nonCashCredited = round((float) ($this->non_cash_credited_amount ?? 0), 2);

        return max(0.00, round($total - $nonCashCredited, 2));
    }

    /**
     * Compute outstanding remaining receivable balance without inflating AR for cash refunds.
     */
    public function getOutstandingBalanceAttribute(): float
    {
        $collectibleTotal = $this->effective_collectible_total;
        $paid = $this->paid_amount;

        return max(0.00, round($collectibleTotal - $paid, 2));
    }

    /**
     * Record a new payment entry in the normalized payment ledger.
     */
    public function recordPayment(
        float $amount,
        string $paymentMethod = 'cash_on_delivery',
        string $type = 'collection',
        string $provider = 'manual',
        ?string $transactionId = null,
        ?string $notes = null,
        ?int $userId = null,
        string $status = 'completed'
    ): OrderPayment {
        $payment = $this->payments()->create([
            'payment_number' => OrderPayment::generatePaymentNumber(),
            'payment_method' => $paymentMethod,
            'provider' => $provider,
            'transaction_id' => $transactionId,
            'amount' => round($amount, 2),
            'currency' => 'BDT',
            'status' => $status,
            'type' => $type,
            'collected_at' => ($status === 'completed') ? now() : null,
            'notes' => $notes,
            'created_by_user_id' => $userId,
        ]);

        $this->recalculatePaymentStatus();

        return $payment;
    }

    /**
     * Synchronize order payment_status based on ledger totals and refunds.
     */
    public function recalculatePaymentStatus(): string
    {
        $total = round((float) $this->total_amount, 2);
        $collectibleTotal = $this->effective_collectible_total;
        $refunded = round((float) ($this->amount_refunded ?? 0), 2);
        $nonCashCredited = round((float) ($this->non_cash_credited_amount ?? 0), 2);
        $paid = $this->paid_amount;

        $newStatus = 'pending';

        if ($paid > 0 && $refunded >= $paid) {
            $newStatus = 'refunded';
        } elseif ($refunded >= $collectibleTotal && $collectibleTotal > 0) {
            $newStatus = 'refunded';
        } elseif ($refunded > 0) {
            $newStatus = 'partially_refunded';
        } elseif ($nonCashCredited > 0 && $paid >= $collectibleTotal && $total > 0) {
            $newStatus = 'paid';
        } elseif ($paid >= $total && $total > 0) {
            $newStatus = 'paid';
        } elseif ($paid > 0) {
            $newStatus = 'partially_paid';
        }

        $previousStatus = (string) ($this->getOriginal('payment_status') ?: $this->payment_status);

        $this->update(['payment_status' => $newStatus]);

        SalesInvoice::where('order_id', $this->id)
            ->update(['payment_status_snapshot' => $newStatus]);

        // Emit Purchase strictly on genuine unpaid/pending/partial -> paid transition
        if (
            $newStatus === 'paid'
            && !in_array($previousStatus, ['paid', 'partially_refunded', 'refunded'], true)
        ) {
            $orderId = $this->id;
            \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($orderId) {
                $freshOrder = self::with('items')->find($orderId);
                if ($freshOrder && $freshOrder->payment_status === 'paid') {
                    app(\App\Services\Tracking\ConversionDispatcherService::class)
                        ->enqueueOrderEvent($freshOrder, ConversionDispatch::EVENT_PURCHASE);
                }
            });
        }

        return $newStatus;
    }
}

