<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderAccessToken extends Model
{
    public const SCOPE_INVOICE = 'invoice';
    public const SCOPE_ORDER_AND_INVOICE = 'order_and_invoice';

    protected $fillable = [
        'order_id',
        'token_hash',
        'scope',
        'expires_at',
        'revoked_at',
        'last_used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    protected $hidden = [
        'token_hash',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isValidForScope(string $requiredScope): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        if ($this->expires_at === null || $this->expires_at->isPast()) {
            return false;
        }

        if ($this->scope === self::SCOPE_ORDER_AND_INVOICE) {
            return in_array($requiredScope, [self::SCOPE_INVOICE, self::SCOPE_ORDER_AND_INVOICE, 'order'], true);
        }

        return $this->scope === $requiredScope;
    }
}
