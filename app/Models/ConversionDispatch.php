<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversionDispatch extends Model
{
    use HasFactory;

    public const PROVIDER_GA4_MP = 'ga4_mp';
    public const PROVIDER_META_CAPI = 'meta_capi';

    public const EVENT_ORDER_PLACED = 'order_placed';
    public const EVENT_PURCHASE = 'purchase';
    public const EVENT_REFUND = 'refund';
    public const EVENT_ORDER_CANCELLED = 'order_cancelled';
    public const EVENT_DELIVERY_FAILED = 'delivery_failed';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED_NO_CONSENT = 'skipped_no_consent';
    public const STATUS_SKIPPED_DISABLED = 'skipped_disabled';
    public const STATUS_SKIPPED_MISSING_ID = 'skipped_missing_identifier';

    protected $fillable = [
        'order_id',
        'refund_adjustment_id',
        'order_return_id',
        'provider',
        'event_name',
        'idempotency_key',
        'event_id',
        'transaction_id',
        'currency',
        'value',
        'status',
        'attempts',
        'http_status',
        'last_error',
        'request_payload',
        'response_excerpt',
        'dispatched_at',
        'next_retry_at',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'attempts' => 'integer',
            'http_status' => 'integer',
            'request_payload' => 'array',
            'dispatched_at' => 'datetime',
            'next_retry_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function refundAdjustment(): BelongsTo
    {
        return $this->belongsTo(RefundAdjustment::class);
    }
}
