<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StocktakeService
{
    /**
     * Create a controlled Stocktake header and optionally freeze its initial SKU snapshot.
     */
    public function createStocktake(array $data, User $actor): Stocktake
    {
        return DB::transaction(function () use ($data, $actor) {
            $scopeType = $data['scope_type'] ?? 'all';
            $categoryId = !empty($data['category_id']) ? (int) $data['category_id'] : null;
            $productIds = !empty($data['product_ids']) && is_array($data['product_ids'])
                ? array_values(array_unique(array_map('intval', $data['product_ids'])))
                : [];

            if ($scopeType === 'category' && !$categoryId) {
                throw new InvalidArgumentException("Please select a category for a category stock count.");
            }
            if ($scopeType === 'selected' && empty($productIds)) {
                throw new InvalidArgumentException("Please pick at least one product for a selected SKU count.");
            }

            $varCoa = !empty($data['variance_coa_id'])
                ? ChartOfAccount::findOrFail((int) $data['variance_coa_id'])
                : AccountingService::resolveChartOfAccount('5030');

            if (!$varCoa->is_active || !in_array($varCoa->account_type, ['cogs', 'expense'], true)) {
                throw new InvalidArgumentException("Variance account must be an active COGS or Expense account.");
            }

            $countDate = Carbon::parse($data['count_date'] ?? now()->toDateString());
            $number = DocumentSequenceService::nextStocktakeNumber($countDate);

            $stocktake = Stocktake::create([
                'stocktake_number' => $number,
                'title' => trim((string) ($data['title'] ?? "Stock Count {$countDate->toDateString()}")),
                'scope_type' => $scopeType,
                'category_id' => $categoryId,
                'status' => 'draft',
                'count_date' => $countDate->toDateString(),
                'variance_coa_id' => $varCoa->id,
                'created_by_user_id' => $actor->id,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            ]);

            AuditLog::log(
                $actor,
                'stocktake.created',
                'Stocktake',
                $stocktake->id,
                "Created stocktake {$stocktake->stocktake_number} ({$stocktake->title})."
            );

            $capture = $data['capture_snapshot'] ?? true;
            if ($capture) {
                return $this->captureSnapshot($stocktake->id, $actor, false, $productIds);
            }

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Freeze current system quantities, active FIFO cost estimates, and latest movement pointers.
     * Supports refreshing stale snapshots while optionally preserving already entered physical counts.
     */
    public function captureSnapshot(int $stocktakeId, User $actor, bool $preserveCounts = false, array $explicitProductIds = []): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $actor, $preserveCounts, $explicitProductIds) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->firstOrFail();

            if (!in_array($stocktake->status, ['draft', 'counting', 'in_review', 'approved'], true)) {
                throw new InvalidArgumentException("Snapshot cannot be taken or refreshed while stocktake is '{$stocktake->status}'.");
            }

            $existingItems = StocktakeItem::where('stocktake_id', $stocktake->id)->get();
            $preservedBySku = [];
            if ($preserveCounts) {
                foreach ($existingItems as $existing) {
                    $key = $existing->product_id . ':' . ($existing->variant_id ?? 0);
                    $preservedBySku[$key] = [
                        'counted_qty' => $existing->counted_qty,
                        'unit_cost' => $existing->unit_cost,
                        'notes' => $existing->notes,
                    ];
                }
            }

            $selectedIds = $explicitProductIds;
            if (empty($selectedIds) && $stocktake->scope_type === 'selected') {
                $selectedIds = $existingItems->pluck('product_id')->unique()->values()->all();
            }

            $query = Product::with(['variants' => fn ($q) => $q->orderBy('id')])
                ->orderBy('id')
                ->lockForUpdate();

            if ($stocktake->scope_type === 'category' && $stocktake->category_id) {
                $query->where('category_id', $stocktake->category_id);
            } elseif ($stocktake->scope_type === 'selected' && !empty($selectedIds)) {
                $query->whereIn('id', $selectedIds);
            } else {
                $query->where(function ($q) {
                    $q->where('is_active', true)->orWhere('stock_quantity', '!=', 0);
                });
            }

            $products = $query->get();
            if ($products->isEmpty()) {
                throw new InvalidArgumentException("No products matched this stocktake scope.");
            }

            // Clear old snapshot items before inserting refreshed snapshot
            StocktakeItem::where('stocktake_id', $stocktake->id)->delete();

            $hashSeed = [];
            $now = now();

            foreach ($products as $product) {
                $variants = $product->variants;
                if ($variants->isNotEmpty()) {
                    foreach ($variants as $variant) {
                        $row = $this->buildSnapshotRow($stocktake->id, $product, $variant, $preservedBySku);
                        $hashSeed[] = "{$product->id}:{$variant->id}:{$row['system_qty']}:{$row['last_movement_id_snapshot']}";
                    }
                } else {
                    $row = $this->buildSnapshotRow($stocktake->id, $product, null, $preservedBySku);
                    $hashSeed[] = "{$product->id}:0:{$row['system_qty']}:{$row['last_movement_id_snapshot']}";
                }
            }

            $stocktake->update([
                'status' => 'counting',
                'snapshot_at' => $now,
                'snapshot_version_hash' => hash('sha256', implode('|', $hashSeed)),
                'stale_detected' => false,
                'submitted_by_user_id' => null,
                'submitted_at' => null,
                'approved_by_user_id' => null,
                'approved_at' => null,
            ]);

            $this->recalculateTotals($stocktake);

            AuditLog::log(
                $actor,
                $preserveCounts ? 'stocktake.snapshot_refreshed' : 'stocktake.snapshot_taken',
                'Stocktake',
                $stocktake->id,
                ($preserveCounts ? 'Refreshed' : 'Captured') . " snapshot for {$stocktake->stocktake_number} (" . count($hashSeed) . ' SKUs).'
            );

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Save physical counts entered by warehouse / operations staff.
     *
     * @param  array<int, array{id?: int, stocktake_item_id?: int, counted_qty: ?int, unit_cost?: ?float, notes?: ?string}>  $itemsInput
     */
    public function updateCounts(int $stocktakeId, array $itemsInput, User $actor): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $itemsInput, $actor) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->firstOrFail();

            if (!in_array($stocktake->status, ['draft', 'counting'], true)) {
                throw new InvalidArgumentException("Counts can only be edited while stocktake is in Draft or Counting status.");
            }

            $itemsById = StocktakeItem::where('stocktake_id', $stocktake->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($itemsInput as $entry) {
                $itemId = (int) ($entry['stocktake_item_id'] ?? ($entry['id'] ?? 0));
                $item = $itemsById->get($itemId);
                if (!$item) {
                    throw new InvalidArgumentException("Stocktake line #{$itemId} does not belong to {$stocktake->stocktake_number}.");
                }

                $counted = array_key_exists('counted_qty', $entry) && $entry['counted_qty'] !== null && $entry['counted_qty'] !== ''
                    ? (int) $entry['counted_qty']
                    : null;
                if ($counted !== null && $counted < 0) {
                    throw new InvalidArgumentException("Counted quantity cannot be negative.");
                }

                $overrideUnitCost = isset($entry['unit_cost']) && $entry['unit_cost'] !== '' && $entry['unit_cost'] !== null
                    ? round((float) $entry['unit_cost'], 4)
                    : $item->unit_cost;

                if ($overrideUnitCost !== null && $overrideUnitCost < 0) {
                    throw new InvalidArgumentException("Unit cost cannot be negative.");
                }

                $varianceQty = $counted !== null ? ($counted - (int) $item->system_qty) : 0;
                $varianceVal = $counted !== null
                    ? $this->previewVarianceValue($item->product_id, $item->variant_id, $varianceQty, $overrideUnitCost)
                    : 0.00;

                $item->update([
                    'counted_qty' => $counted,
                    'variance_qty' => $varianceQty,
                    'unit_cost' => $overrideUnitCost,
                    'variance_value' => $varianceVal,
                    'notes' => array_key_exists('notes', $entry) ? (trim((string) $entry['notes']) ?: null) : $item->notes,
                ]);
            }

            if ($stocktake->status === 'draft') {
                $stocktake->update(['status' => 'counting']);
            }

            $this->detectStaleItems($stocktake);
            $this->recalculateTotals($stocktake);

            AuditLog::log(
                $actor,
                'stocktake.counts_updated',
                'Stocktake',
                $stocktake->id,
                "Updated physical counts on {$stocktake->stocktake_number}."
            );

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Submit completed physical counts for review (blocks if uncounted rows or stale snapshot exist).
     */
    public function submitForReview(int $stocktakeId, User $actor): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $actor) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->with('items.product', 'items.variant')->firstOrFail();

            if ($stocktake->status !== 'counting') {
                throw new InvalidArgumentException("Only counting-stage stocktakes can be submitted for review.");
            }
            if ($stocktake->items->isEmpty()) {
                throw new InvalidArgumentException("Take a stock snapshot before submitting.");
            }

            $uncounted = $stocktake->items->whereNull('counted_qty')->count();
            if ($uncounted > 0) {
                throw new InvalidArgumentException("{$uncounted} SKU(s) still have no counted quantity.");
            }

            $staleCount = $this->detectStaleItems($stocktake);
            if ($staleCount > 0) {
                throw new InvalidArgumentException("Stock changed on {$staleCount} SKU(s) after the snapshot was taken. Refresh the snapshot before submitting.");
            }

            // Ensure every SKU with a non-zero variance has a valid non-negative cost basis
            foreach ($stocktake->items as $item) {
                if ((int) $item->variance_qty !== 0) {
                    $cost = $this->resolveEffectiveUnitCost($item->product, $item->variant, $item->unit_cost);
                    if ($cost === null) {
                        $sku = $item->variant?->sku ?: $item->product?->sku ?: "Product #{$item->product_id}";
                        throw new InvalidArgumentException(
                            "SKU '{$sku}' has a count difference ({$item->variance_qty}) but no documented unit cost. Enter unit cost first."
                        );
                    }
                    $val = $this->previewVarianceValue($item->product_id, $item->variant_id, (int) $item->variance_qty, $cost);
                    $item->update(['unit_cost' => $cost, 'variance_value' => $val]);
                }
            }

            $this->recalculateTotals($stocktake);

            $stocktake->update([
                'status' => 'in_review',
                'submitted_by_user_id' => $actor->id,
                'submitted_at' => now(),
            ]);

            AuditLog::log(
                $actor,
                'stocktake.submitted',
                'Stocktake',
                $stocktake->id,
                "Submitted stocktake {$stocktake->stocktake_number} for approval."
            );

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Approve a reviewed stocktake with Segregation of Duties & live stale verification.
     */
    public function approve(int $stocktakeId, User $actor): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $actor) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->with('items')->firstOrFail();

            if ($stocktake->status !== 'in_review') {
                throw new InvalidArgumentException("Only in-review stocktakes can be approved (current: '{$stocktake->status}').");
            }

            // Segregation of Duties: creator or submitter cannot self-approve unless super_admin
            $isSelfAction = ($stocktake->created_by_user_id && (int) $stocktake->created_by_user_id === (int) $actor->id)
                || ($stocktake->submitted_by_user_id && (int) $stocktake->submitted_by_user_id === (int) $actor->id);
            if ($isSelfAction && !$actor->isSuperAdmin()) {
                throw new InvalidArgumentException(
                    "Segregation of duties violation: the creator or submitter cannot self-approve {$stocktake->stocktake_number}."
                );
            }

            $staleCount = $this->detectStaleItems($stocktake);
            if ($staleCount > 0) {
                throw new InvalidArgumentException("Stock changed on {$staleCount} SKU(s) since snapshot. Refresh snapshot before approving.");
            }

            $stocktake->update([
                'status' => 'approved',
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
            ]);

            AuditLog::log(
                $actor,
                'stocktake.approved',
                'Stocktake',
                $stocktake->id,
                "Approved stocktake {$stocktake->stocktake_number}."
            );

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Post an approved stocktake atomically: update physical stock, FIFO layers, InventoryMovements, and compound GL JE.
     */
    public function post(int $stocktakeId, User $actor, ?string $postingDate = null): array
    {
        return DB::transaction(function () use ($stocktakeId, $actor, $postingDate) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->firstOrFail();

            if ($stocktake->status === 'posted') {
                return [
                    'already_posted' => true,
                    'stocktake' => $this->getDetail($stocktake->id),
                ];
            }

            if ($stocktake->status !== 'approved') {
                throw new InvalidArgumentException("Stocktake {$stocktake->stocktake_number} must be approved before posting.");
            }

            $postDate = $postingDate
                ? Carbon::parse($postingDate)->toDateString()
                : ($stocktake->count_date ? $stocktake->count_date->toDateString() : now()->toDateString());

            // Enforce fiscal period governance BEFORE any stock, layer, or GL mutation
            PeriodLockGuard::assertOpen($postDate);

            $items = StocktakeItem::where('stocktake_id', $stocktake->id)
                ->orderBy('product_id')
                ->orderBy('variant_id')
                ->lockForUpdate()
                ->get();

            // Deterministic locking on all target Products & ProductVariants
            $productIds = $items->pluck('product_id')->unique()->sort()->values()->all();
            $variantIds = $items->pluck('variant_id')->filter()->unique()->sort()->values()->all();

            $lockedProducts = Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedVariants = !empty($variantIds)
                ? ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            // Re-run authoritative stale check under locks to prevent TOCTOU race conditions
            $staleReasons = [];
            foreach ($items as $item) {
                $p = $lockedProducts->get($item->product_id);
                $v = $item->variant_id ? $lockedVariants->get($item->variant_id) : null;
                $liveQty = $v ? (int) $v->stock_quantity : (int) ($p?->stock_quantity ?? 0);
                $latestMov = (int) (InventoryMovement::where('product_id', $item->product_id)
                    ->where('variant_id', $item->variant_id)
                    ->max('id') ?? 0);

                if ($liveQty !== (int) $item->system_qty || ($item->last_movement_id_snapshot !== null && $latestMov > (int) $item->last_movement_id_snapshot)) {
                    $sku = $v?->sku ?: $p?->sku ?: "Product #{$item->product_id}";
                    $reason = "Stock changed for {$sku} (snapshot {$item->system_qty} vs live {$liveQty}).";
                    $item->update(['is_stale' => true, 'stale_reason' => $reason]);
                    $staleReasons[] = $reason;
                }
            }

            if (!empty($staleReasons)) {
                $stocktake->update(['stale_detected' => true]);
                throw new InvalidArgumentException(
                    'Stale snapshot detected while posting: ' . implode(' ', array_slice($staleReasons, 0, 3)) . ' Refresh snapshot and re-approve.'
                );
            }

            $gainTotal = 0.00;
            $lossTotal = 0.00;
            $createdMovementIds = [];
            $syncedVariantParents = [];

            foreach ($items as $item) {
                $varQty = (int) $item->variance_qty;
                if ($varQty === 0) {
                    continue;
                }

                $product = $lockedProducts->get($item->product_id);
                $variant = $item->variant_id ? $lockedVariants->get($item->variant_id) : null;

                if ($varQty > 0) {
                    $unitCost = $this->resolveEffectiveUnitCost($product, $variant, $item->unit_cost);
                    if ($unitCost === null || $unitCost < 0) {
                        throw new InvalidArgumentException("Missing documented unit cost for stocktake gain on Product #{$item->product_id}.");
                    }
                    $lineCost = round($varQty * $unitCost, 2);

                    InventoryCostLayer::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'unit_cost' => $unitCost,
                        'initial_quantity' => $varQty,
                        'remaining_quantity' => $varQty,
                        'is_depleted' => false,
                    ]);

                    if ($variant) {
                        $variant->increment('stock_quantity', $varQty);
                        $syncedVariantParents[$product->id] = $product;
                        $balanceAfter = (int) $variant->fresh()->stock_quantity;
                    } else {
                        $product->increment('stock_quantity', $varQty);
                        $balanceAfter = (int) $product->fresh()->stock_quantity;
                    }

                    $mov = InventoryMovement::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'movement_type' => 'stocktake_gain',
                        'quantity' => $varQty,
                        'unit_cost' => round($unitCost, 4),
                        'total_cost' => $lineCost,
                        'balance_after' => $balanceAfter,
                        'reference_type' => 'Stocktake',
                        'reference_id' => $stocktake->stocktake_number,
                        'user_id' => $actor->id,
                        'notes' => "Stocktake {$stocktake->stocktake_number} physical overage (+{$varQty} units)",
                    ]);

                    $item->update([
                        'unit_cost' => round($unitCost, 4),
                        'variance_value' => $lineCost,
                        'inventory_movement_id' => $mov->id,
                    ]);
                    $createdMovementIds[] = $mov->id;
                    $gainTotal = round($gainTotal + $lineCost, 2);
                } else {
                    // Stocktake loss: consume FIFO layers strictly oldest first
                    $needed = abs($varQty);
                    $layers = InventoryCostLayer::where('product_id', $product->id)
                        ->where('variant_id', $variant?->id)
                        ->where('is_depleted', false)
                        ->where('remaining_quantity', '>', 0)
                        ->orderBy('created_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->lockForUpdate()
                        ->get();

                    $lossCost = 0.00;
                    foreach ($layers as $layer) {
                        if ($needed <= 0) {
                            break;
                        }
                        $take = min($layer->remaining_quantity, $needed);
                        $lossCost += ($take * (float) $layer->unit_cost);
                        $layer->remaining_quantity -= $take;
                        if ($layer->remaining_quantity <= 0) {
                            $layer->is_depleted = true;
                        }
                        $layer->save();
                        $needed -= $take;
                    }

                    if ($needed > 0) {
                        $fallbackCost = $this->resolveEffectiveUnitCost($product, $variant, $item->unit_cost);
                        if ($fallbackCost === null || $fallbackCost < 0) {
                            throw new InvalidArgumentException("Missing documented unit cost for unlayered stocktake loss on Product #{$item->product_id}.");
                        }
                        $lossCost += ($needed * $fallbackCost);
                    }

                    $lineCost = round($lossCost, 2);
                    $effectiveLossUnit = round($lineCost / abs($varQty), 4);

                    if ($variant) {
                        $variant->decrement('stock_quantity', abs($varQty));
                        $syncedVariantParents[$product->id] = $product;
                        $balanceAfter = (int) $variant->fresh()->stock_quantity;
                    } else {
                        $product->decrement('stock_quantity', abs($varQty));
                        $balanceAfter = (int) $product->fresh()->stock_quantity;
                    }

                    $mov = InventoryMovement::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'movement_type' => 'stocktake_loss',
                        'quantity' => $varQty,
                        'unit_cost' => $effectiveLossUnit,
                        'total_cost' => $lineCost,
                        'balance_after' => $balanceAfter,
                        'reference_type' => 'Stocktake',
                        'reference_id' => $stocktake->stocktake_number,
                        'user_id' => $actor->id,
                        'notes' => "Stocktake {$stocktake->stocktake_number} physical shortage ({$varQty} units)",
                    ]);

                    $item->update([
                        'unit_cost' => $effectiveLossUnit,
                        'variance_value' => -$lineCost,
                        'inventory_movement_id' => $mov->id,
                    ]);
                    $createdMovementIds[] = $mov->id;
                    $lossTotal = round($lossTotal + $lineCost, 2);
                }
            }

            foreach ($syncedVariantParents as $parent) {
                $parent->syncStockFromVariants();
            }

            $je = AccountingService::postStocktake(
                $stocktake,
                $gainTotal,
                $lossTotal,
                $postDate,
                $stocktake->variance_coa_id,
                $actor->id
            );

            if ($je && !empty($createdMovementIds)) {
                InventoryMovement::whereIn('id', $createdMovementIds)->update(['journal_entry_id' => $je->id]);
            }

            $stocktake->update([
                'status' => 'posted',
                'posting_date' => $postDate,
                'posted_by_user_id' => $actor->id,
                'posted_at' => now(),
                'journal_entry_id' => $je?->id,
            ]);

            $this->recalculateTotals($stocktake);

            AuditLog::log(
                $actor,
                'stocktake.posted',
                'Stocktake',
                $stocktake->id,
                "Posted stocktake {$stocktake->stocktake_number} (Gain: ৳{$gainTotal}, Loss: ৳{$lossTotal}" . ($je ? ", JE: {$je->entry_number}" : ', zero variance') . ")."
            );

            return [
                'already_posted' => false,
                'stocktake' => $this->getDetail($stocktake->id),
            ];
        });
    }

    /**
     * Safely reverse a posted stocktake: reverses its GL entry, stock changes, and FIFO layers.
     * Blocks reversal if gained stock units have already been sold or consumed.
     */
    public function reverse(int $stocktakeId, string $reason, User $actor, ?string $reversalDate = null): Stocktake
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reversing this stocktake.");
        }

        return DB::transaction(function () use ($stocktakeId, $cleanReason, $actor, $reversalDate) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->firstOrFail();

            if ($stocktake->status !== 'posted') {
                throw new InvalidArgumentException("Only posted stocktakes can be reversed.");
            }

            $revDate = $reversalDate ? Carbon::parse($reversalDate)->toDateString() : now()->toDateString();
            PeriodLockGuard::assertOpen($revDate);

            $items = StocktakeItem::where('stocktake_id', $stocktake->id)
                ->orderBy('product_id')
                ->orderBy('variant_id')
                ->lockForUpdate()
                ->get();

            $productIds = $items->pluck('product_id')->unique()->sort()->values()->all();
            $variantIds = $items->pluck('variant_id')->filter()->unique()->sort()->values()->all();

            $lockedProducts = Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedVariants = !empty($variantIds)
                ? ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $syncedParents = [];
            $revMovIds = [];

            foreach ($items as $item) {
                $varQty = (int) $item->variance_qty;
                if ($varQty === 0) {
                    continue;
                }

                $product = $lockedProducts->get($item->product_id);
                $variant = $item->variant_id ? $lockedVariants->get($item->variant_id) : null;

                if ($varQty > 0) {
                    // Verify gained FIFO layer from this exact stocktake posting is still completely untouched
                    $gainLayer = InventoryCostLayer::where('product_id', $product->id)
                        ->where('variant_id', $variant?->id)
                        ->where('initial_quantity', $varQty)
                        ->where('unit_cost', (float) $item->unit_cost)
                        ->where('created_at', '>=', $stocktake->posted_at->copy()->subSeconds(5))
                        ->where('created_at', '<=', $stocktake->posted_at->copy()->addSeconds(5))
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();

                    if (!$gainLayer || (int) $gainLayer->remaining_quantity < $varQty) {
                        $sku = $variant?->sku ?: $product->sku;
                        throw new InvalidArgumentException(
                            "Cannot reverse {$stocktake->stocktake_number}: gained units on SKU '{$sku}' have already been sold or depleted."
                        );
                    }

                    $gainLayer->update(['remaining_quantity' => 0, 'is_depleted' => true]);

                    $liveQty = $variant ? (int) $variant->stock_quantity : (int) $product->stock_quantity;
                    if ($liveQty < $varQty) {
                        throw new InvalidArgumentException("Insufficient live stock on {$product->sku} to reverse stocktake gain.");
                    }

                    if ($variant) {
                        $variant->decrement('stock_quantity', $varQty);
                        $syncedParents[$product->id] = $product;
                        $balanceAfter = (int) $variant->fresh()->stock_quantity;
                    } else {
                        $product->decrement('stock_quantity', $varQty);
                        $balanceAfter = (int) $product->fresh()->stock_quantity;
                    }

                    $mov = InventoryMovement::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'movement_type' => 'stocktake_reversal',
                        'quantity' => -$varQty,
                        'unit_cost' => (float) $item->unit_cost,
                        'total_cost' => abs((float) $item->variance_value),
                        'balance_after' => $balanceAfter,
                        'reference_type' => 'StocktakeReversal',
                        'reference_id' => $stocktake->stocktake_number,
                        'user_id' => $actor->id,
                        'notes' => "Reversal of {$stocktake->stocktake_number}: {$cleanReason}",
                    ]);
                    $item->update(['reversal_movement_id' => $mov->id]);
                    $revMovIds[] = $mov->id;
                } else {
                    // Restore lost units via fresh FIFO cost layer at exact posted loss cost
                    $restoreQty = abs($varQty);
                    $restoreUnitCost = (float) ($item->unit_cost ?? 0);

                    InventoryCostLayer::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'unit_cost' => $restoreUnitCost,
                        'initial_quantity' => $restoreQty,
                        'remaining_quantity' => $restoreQty,
                        'is_depleted' => false,
                    ]);

                    if ($variant) {
                        $variant->increment('stock_quantity', $restoreQty);
                        $syncedParents[$product->id] = $product;
                        $balanceAfter = (int) $variant->fresh()->stock_quantity;
                    } else {
                        $product->increment('stock_quantity', $restoreQty);
                        $balanceAfter = (int) $product->fresh()->stock_quantity;
                    }

                    $mov = InventoryMovement::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'movement_type' => 'stocktake_reversal',
                        'quantity' => $restoreQty,
                        'unit_cost' => $restoreUnitCost,
                        'total_cost' => abs((float) $item->variance_value),
                        'balance_after' => $balanceAfter,
                        'reference_type' => 'StocktakeReversal',
                        'reference_id' => $stocktake->stocktake_number,
                        'user_id' => $actor->id,
                        'notes' => "Reversal of {$stocktake->stocktake_number}: {$cleanReason}",
                    ]);
                    $item->update(['reversal_movement_id' => $mov->id]);
                    $revMovIds[] = $mov->id;
                }
            }

            foreach ($syncedParents as $parent) {
                $parent->syncStockFromVariants();
            }

            $revJe = null;
            if ($stocktake->journal_entry_id) {
                $origJe = \App\Models\JournalEntry::where('id', $stocktake->journal_entry_id)->lockForUpdate()->firstOrFail();
                $revJe = AccountingService::reverseJournalEntry($origJe, $cleanReason, $actor->id, $revDate);
                if (!empty($revMovIds)) {
                    InventoryMovement::whereIn('id', $revMovIds)->update(['journal_entry_id' => $revJe->id]);
                }
            }

            $stocktake->update([
                'status' => 'reversed',
                'reversal_journal_entry_id' => $revJe?->id,
                'reversed_by_user_id' => $actor->id,
                'reversed_at' => now(),
                'reverse_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'stocktake.reversed',
                'Stocktake',
                $stocktake->id,
                "Reversed stocktake {$stocktake->stocktake_number}. Reason: {$cleanReason}"
            );

            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Cancel an unposted stocktake cleanly.
     */
    public function cancel(int $stocktakeId, User $actor): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $actor) {
            $stocktake = Stocktake::where('id', $stocktakeId)->lockForUpdate()->firstOrFail();
            if (in_array($stocktake->status, ['posted', 'reversed', 'cancelled'], true)) {
                throw new InvalidArgumentException("Cannot cancel a stocktake in '{$stocktake->status}' status.");
            }
            $stocktake->update(['status' => 'cancelled']);
            AuditLog::log($actor, 'stocktake.cancelled', 'Stocktake', $stocktake->id, "Cancelled stocktake {$stocktake->stocktake_number}.");
            return $this->getDetail($stocktake->id);
        });
    }

    /**
     * Load full detail and evaluate live stale snapshot status (without mutating counts).
     */
    public function getDetail(int $stocktakeId, bool $checkStale = true): Stocktake
    {
        $stocktake = Stocktake::with([
            'category:id,name',
            'varianceAccount:id,account_code,account_name',
            'journalEntry:id,entry_number,entry_date,is_reversed',
            'reversalJournalEntry:id,entry_number,entry_date',
            'createdByUser:id,name',
            'submittedByUser:id,name',
            'approvedByUser:id,name',
            'postedByUser:id,name',
            'reversedByUser:id,name',
            'items' => fn ($q) => $q->orderBy('product_id')->orderBy('variant_id'),
            'items.product:id,name,sku,cost_price,stock_quantity',
            'items.variant:id,product_id,name,sku,cost_price,stock_quantity',
            'items.inventoryMovement:id,movement_type,quantity,total_cost',
        ])->findOrFail($stocktakeId);

        if ($checkStale && in_array($stocktake->status, ['counting', 'in_review', 'approved'], true)) {
            $this->detectStaleItems($stocktake);
            $stocktake->refresh();
        }

        return $stocktake;
    }

    private function buildSnapshotRow(int $stocktakeId, Product $product, ?ProductVariant $variant, array $preservedBySku): array
    {
        $sysQty = $variant ? (int) $variant->stock_quantity : (int) $product->stock_quantity;
        $latestMovId = InventoryMovement::where('product_id', $product->id)
            ->where('variant_id', $variant?->id)
            ->max('id');

        $unitCost = $this->resolveEffectiveUnitCost($product, $variant, null);
        $key = $product->id . ':' . ($variant?->id ?? 0);
        $preserved = $preservedBySku[$key] ?? null;

        $counted = $preserved ? $preserved['counted_qty'] : null;
        $finalCost = ($preserved && $preserved['unit_cost'] !== null) ? $preserved['unit_cost'] : $unitCost;
        $varQty = $counted !== null ? ((int) $counted - $sysQty) : 0;
        $varVal = $counted !== null
            ? $this->previewVarianceValue($product->id, $variant?->id, $varQty, $finalCost)
            : 0.00;

        StocktakeItem::create([
            'stocktake_id' => $stocktakeId,
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'system_qty' => $sysQty,
            'counted_qty' => $counted,
            'variance_qty' => $varQty,
            'unit_cost' => $finalCost,
            'variance_value' => $varVal,
            'last_movement_id_snapshot' => $latestMovId ? (int) $latestMovId : null,
            'product_updated_at_snapshot' => $variant?->updated_at ?? $product->updated_at,
            'is_stale' => false,
            'stale_reason' => null,
            'notes' => $preserved['notes'] ?? null,
        ]);

        return ['system_qty' => $sysQty, 'last_movement_id_snapshot' => $latestMovId ? (int) $latestMovId : 0];
    }

    private function detectStaleItems(Stocktake $stocktake): int
    {
        if (!in_array($stocktake->status, ['counting', 'in_review', 'approved'], true)) {
            return 0;
        }

        $items = StocktakeItem::where('stocktake_id', $stocktake->id)->with(['product:id,stock_quantity', 'variant:id,stock_quantity'])->get();
        $staleCount = 0;

        foreach ($items as $item) {
            $liveQty = $item->variant ? (int) $item->variant->stock_quantity : (int) ($item->product?->stock_quantity ?? 0);
            $latestMov = (int) (InventoryMovement::where('product_id', $item->product_id)
                ->where('variant_id', $item->variant_id)
                ->max('id') ?? 0);

            $qtyChanged = $liveQty !== (int) $item->system_qty;
            $movAdvanced = $item->last_movement_id_snapshot !== null && $latestMov > (int) $item->last_movement_id_snapshot;
            $movAppeared = $item->last_movement_id_snapshot === null && $latestMov > 0;

            if ($qtyChanged || $movAdvanced || $movAppeared) {
                $reason = $qtyChanged
                    ? "Live stock is now {$liveQty} (snapshot was {$item->system_qty})."
                    : "New stock movement #{$latestMov} recorded after snapshot.";
                $item->update(['is_stale' => true, 'stale_reason' => $reason]);
                $staleCount++;
            } elseif ($item->is_stale) {
                $item->update(['is_stale' => false, 'stale_reason' => null]);
            }
        }

        $stocktake->update(['stale_detected' => $staleCount > 0]);

        return $staleCount;
    }

    private function resolveEffectiveUnitCost(?Product $product, ?ProductVariant $variant, ?float $override): ?float
    {
        if ($override !== null && $override >= 0) {
            return round((float) $override, 4);
        }

        $activeLayers = InventoryCostLayer::where('product_id', $product?->id ?? 0)
            ->where('variant_id', $variant?->id)
            ->where('is_depleted', false)
            ->where('remaining_quantity', '>', 0)
            ->get(['remaining_quantity', 'unit_cost']);

        $layerQty = (int) $activeLayers->sum('remaining_quantity');
        if ($layerQty > 0) {
            $layerVal = (float) $activeLayers->sum(fn ($l) => (int) $l->remaining_quantity * (float) $l->unit_cost);
            return round($layerVal / $layerQty, 4);
        }

        if ($variant && $variant->cost_price !== null && (float) $variant->cost_price >= 0) {
            return round((float) $variant->cost_price, 4);
        }
        if ($product && $product->cost_price !== null && (float) $product->cost_price >= 0) {
            return round((float) $product->cost_price, 4);
        }

        return null;
    }

    private function previewVarianceValue(int $productId, ?int $variantId, int $varianceQty, ?float $unitCost): float
    {
        if ($varianceQty === 0) {
            return 0.00;
        }
        if ($varianceQty > 0) {
            return round($varianceQty * (float) ($unitCost ?? 0), 2);
        }

        $needed = abs($varianceQty);
        $layers = InventoryCostLayer::where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->where('is_depleted', false)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $lossCost = 0.00;
        foreach ($layers as $layer) {
            if ($needed <= 0) {
                break;
            }
            $take = min($layer->remaining_quantity, $needed);
            $lossCost += ($take * (float) $layer->unit_cost);
            $needed -= $take;
        }

        if ($needed > 0) {
            $lossCost += ($needed * (float) ($unitCost ?? 0));
        }

        return -round($lossCost, 2);
    }

    private function recalculateTotals(Stocktake $stocktake): void
    {
        $items = StocktakeItem::where('stocktake_id', $stocktake->id)->get();
        $counted = $items->whereNotNull('counted_qty');

        $gainQty = (int) $counted->where('variance_qty', '>', 0)->sum('variance_qty');
        $lossQty = (int) abs($counted->where('variance_qty', '<', 0)->sum('variance_qty'));
        $gainVal = round((float) $counted->where('variance_value', '>', 0)->sum('variance_value'), 2);
        $lossVal = round((float) abs($counted->where('variance_value', '<', 0)->sum('variance_value')), 2);

        $stocktake->update([
            'total_skus_counted' => $counted->count(),
            'total_system_qty' => (int) $items->sum('system_qty'),
            'total_counted_qty' => (int) $counted->sum('counted_qty'),
            'total_gain_qty' => $gainQty,
            'total_loss_qty' => $lossQty,
            'total_gain_value' => $gainVal,
            'total_loss_value' => $lossVal,
            'net_variance_value' => round($gainVal - $lossVal, 2),
        ]);
    }
}
