<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lead extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'city',
        'postal_code',
        'cart_items',
        'total_amount',
        'status',
        'notes',
        'source',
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
        'first_touch_campaign',
        'first_touch_landing_page',
        'first_touch_at',
        'last_touch_at',
        'user_id',
        'converted_order_id',
    ];

    protected $casts = [
        'cart_items' => 'array',
        'total_amount' => 'decimal:2',
        'first_touch_at' => 'datetime',
        'last_touch_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'converted_order_id');
    }
}
