<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StocktakeItem extends Model
{
    protected $fillable = [
        'stocktake_id',
        'product_id',
        'variant_id',
        'system_qty',
        'counted_qty',
        'variance_qty',
        'unit_cost',
        'variance_value',
        'last_movement_id_snapshot',
        'product_updated_at_snapshot',
        'is_stale',
        'stale_reason',
        'inventory_movement_id',
        'reversal_movement_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'system_qty' => 'integer',
            'counted_qty' => 'integer',
            'variance_qty' => 'integer',
            'unit_cost' => 'float',
            'variance_value' => 'float',
            'last_movement_id_snapshot' => 'integer',
            'product_updated_at_snapshot' => 'datetime',
            'is_stale' => 'boolean',
        ];
    }

    public function stocktake(): BelongsTo
    {
        return $this->belongsTo(Stocktake::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function inventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }

    public function reversalMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'reversal_movement_id');
    }
}
