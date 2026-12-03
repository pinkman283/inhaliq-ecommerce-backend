<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PurchaseReturnService
{
    public function create(array $data, ?User $actor = null): PurchaseReturn
    {
        return DB::transaction(function () use ($data, $actor) {
            $vendor = Vendor::where('id', (int) $data['vendor_id'])->lockForUpdate()->firstOrFail();
            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Vendor '{$vendor->company_name}' is inactive.");
            }

            $grn = GoodsReceipt::where('id', (int) $data['goods_receipt_id'])
                ->with('items')
                ->lockForUpdate()
                ->firstOrFail();

            if ($grn->status !== 'posted') {
                throw new InvalidArgumentException("Goods Receipt {$grn->receipt_number} is '{$grn->status}' and cannot accept returns.");
            }
            if ((int) $grn->vendor_id !== (int) $vendor->id) {
                throw new InvalidArgumentException("Goods Receipt {$grn->receipt_number} does not belong to vendor '{$vendor->company_name}'.");
            }

            $bill = null;
            if (!empty($data['supplier_invoice_id'])) {
                $bill = SupplierInvoice::where('id', (int) $data['supplier_invoice_id'])
                    ->with('items')
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $bill->vendor_id !== (int) $vendor->id) {
                    throw new InvalidArgumentException("Supplier Invoice {$bill->invoice_number} belongs to a different vendor.");
                }
                if (!in_array($bill->status, ['posted', 'partially_paid', 'paid'], true)) {
                    throw new InvalidArgumentException("Supplier Invoice {$bill->invoice_number} must be posted before creating a billed return.");
                }
            }

            $itemsInput = $data['items'] ?? [];
            if (empty($itemsInput)) {
                throw new InvalidArgumentException("At least one return item is required.");
            }

            $returnDate = Carbon::parse($data['return_date']);
            $seenGrnItems = [];
            $preparedLines = [];
            $totalVendorCredit = 0.00;
            $grnItemsMap = $grn->items->keyBy('id');

            foreach ($itemsInput as $line) {
                $grnItemId = (int) ($line['goods_receipt_item_id'] ?? 0);
                $qty = (int) ($line['quantity'] ?? 0);
                if ($grnItemId <= 0 || $qty <= 0) {
                    throw new InvalidArgumentException("Each return line requires a valid goods_receipt_item_id and quantity > 0.");
                }
                if (isset($seenGrnItems[$grnItemId])) {
                    throw new InvalidArgumentException("Duplicate goods_receipt_item_id #{$grnItemId} in the same return.");
                }
                $seenGrnItems[$grnItemId] = true;

                /** @var GoodsReceiptItem|null $grnItem */
                $grnItem = $grnItemsMap->get($grnItemId);
                if (!$grnItem) {
                    throw new InvalidArgumentException("GoodsReceiptItem #{$grnItemId} does not belong to GRN {$grn->receipt_number}.");
                }

                $this->assertEligibleReturnQuantity($grnItem, $qty, $bill);

                if ($bill) {
                    $billItem = $bill->items->firstWhere('goods_receipt_item_id', $grnItem->id);
                    $creditUnitCost = isset($line['credit_unit_cost'])
                        ? round((float) $line['credit_unit_cost'], 2)
                        : round((float) ($billItem?->unit_cost ?? $grnItem->unit_cost), 2);
                } else {
                    // Pre-bill return clears exact 2015 GRNI unit cost to keep GRNI subledger tied to GL 2015
                    $creditUnitCost = round((float) $grnItem->unit_cost, 2);
                }

                if ($creditUnitCost <= 0) {
                    throw new InvalidArgumentException("Credit unit cost must be greater than zero.");
                }

                $lineTotal = round($qty * $creditUnitCost, 2);
                $totalVendorCredit = round($totalVendorCredit + $lineTotal, 2);

                $preparedLines[] = [
                    'grn_item' => $grnItem,
                    'quantity' => $qty,
                    'credit_unit_cost' => $creditUnitCost,
                    'line_total' => $lineTotal,
                ];
            }

            $returnNumber = DocumentSequenceService::nextPurchaseReturnNumber((int) $returnDate->year);
            $extRef = !empty($data['external_reference']) ? trim((string) $data['external_reference']) : null;
            $activeRefKey = PurchaseReturn::normalizeReferenceKey($vendor->id, $extRef);

            $return = PurchaseReturn::create([
                'return_number' => $returnNumber,
                'vendor_id' => $vendor->id,
                'purchase_order_id' => $grn->purchase_order_id,
                'goods_receipt_id' => $grn->id,
                'supplier_invoice_id' => $bill?->id,
                'status' => 'draft',
                'return_date' => $returnDate->toDateString(),
                'reason_category' => (string) ($data['reason_category'] ?? 'damaged'),
                'reason' => trim((string) $data['reason']),
                'external_reference' => $extRef,
                'active_reference_key' => $activeRefKey,
                'allow_fungible_fifo_fallback' => (bool) ($data['allow_fungible_fifo_fallback'] ?? false),
                'total_inventory_cost' => 0.00,
                'total_vendor_credit' => $totalVendorCredit,
                'variance_amount' => 0.00,
                'created_by_user_id' => $actor?->id,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($preparedLines as $pl) {
                /** @var GoodsReceiptItem $gi */
                $gi = $pl['grn_item'];
                PurchaseReturnItem::create([
                    'purchase_return_id' => $return->id,
                    'goods_receipt_item_id' => $gi->id,
                    'purchase_order_item_id' => $gi->purchase_order_item_id,
                    'product_id' => $gi->product_id,
                    'variant_id' => $gi->variant_id,
                    'quantity' => $pl['quantity'],
                    'layer_unit_cost' => 0.00,
                    'credit_unit_cost' => $pl['credit_unit_cost'],
                    'inventory_cost_total' => 0.00,
                    'line_total' => $pl['line_total'],
                    'variance_amount' => 0.00,
                ]);
            }

            AuditLog::log(
                $actor,
                'purchase_return.created',
                'PurchaseReturn',
                $return->id,
                "Created purchase return {$return->return_number} (৳{$totalVendorCredit}) against {$grn->receipt_number}.",
                null,
                $return->load('items')->toArray()
            );

            $requireApproval = (bool) Setting::get('p2p_return_require_approval', false);
            $autoDispatch = (bool) ($data['auto_dispatch'] ?? false);

            if ($autoDispatch && !$requireApproval) {
                return $this->dispatch($return, $actor);
            }

            return $return->fresh(['vendor', 'purchaseOrder', 'goodsReceipt', 'supplierInvoice', 'items.product', 'items.variant']);
        });
    }

    public function approve(PurchaseReturn $return, ?User $actor = null, bool $autoDispatch = false): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $actor, $autoDispatch) {
            $locked = PurchaseReturn::where('id', $return->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException("Only draft purchase returns can be approved (current status: '{$locked->status}').");
            }

            if ($actor && $locked->created_by_user_id && (int) $actor->id === (int) $locked->created_by_user_id && !$actor->hasRole('super_admin')) {
                throw new InvalidArgumentException("Segregation of duties: the return creator cannot self-approve {$locked->return_number}.");
            }

            $locked->update([
                'status' => 'approved',
                'approved_by_user_id' => $actor?->id,
                'approved_at' => now(),
            ]);

            AuditLog::log(
                $actor,
                'purchase_return.approved',
                'PurchaseReturn',
                $locked->id,
                "Approved purchase return {$locked->return_number}."
            );

            if ($autoDispatch) {
                return $this->dispatch($locked, $actor);
            }

            return $locked->fresh(['vendor', 'purchaseOrder', 'goodsReceipt', 'supplierInvoice', 'items.product', 'items.variant']);
        });
    }

    public function dispatch(PurchaseReturn $return, ?User $actor = null): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $actor) {
            // Deterministic global lock hierarchy:
            // Vendor -> PO -> GRN -> GRNItems(id ASC) -> Bill -> Product(id ASC) -> Variant(id ASC) -> CostLayer(id ASC) -> Return
            $vendor = Vendor::where('id', $return->vendor_id)->lockForUpdate()->firstOrFail();
            if ($return->purchase_order_id) {
                PurchaseOrder::where('id', $return->purchase_order_id)->lockForUpdate()->first();
            }
            $grn = GoodsReceipt::where('id', $return->goods_receipt_id)->lockForUpdate()->firstOrFail();
            if ($grn->status !== 'posted') {
                throw new InvalidArgumentException("Goods Receipt {$grn->receipt_number} is '{$grn->status}' and cannot dispatch returns.");
            }

            $draftItems = PurchaseReturnItem::where('purchase_return_id', $return->id)->orderBy('id')->get();
            $grnItemIds = $draftItems->pluck('goods_receipt_item_id')->unique()->sort()->values()->all();
            $lockedGrnItems = GoodsReceiptItem::whereIn('id', $grnItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $lockedBill = null;
            if ($return->supplier_invoice_id) {
                $lockedBill = SupplierInvoice::where('id', $return->supplier_invoice_id)
                    ->with('items')
                    ->lockForUpdate()
                    ->firstOrFail();
                if (!in_array($lockedBill->status, ['posted', 'partially_paid', 'paid'], true)) {
                    throw new InvalidArgumentException("Supplier Invoice {$lockedBill->invoice_number} is '{$lockedBill->status}' and cannot settle returns.");
                }
            }

            $productIds = $draftItems->pluck('product_id')->unique()->sort()->values()->all();
            $lockedProducts = Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $variantIds = $draftItems->pluck('variant_id')->filter()->unique()->sort()->values()->all();
            $lockedVariants = !empty($variantIds)
                ? ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $lockedReturn = PurchaseReturn::where('id', $return->id)->lockForUpdate()->firstOrFail();

            if (in_array($lockedReturn->status, ['dispatched', 'settled'], true) && $lockedReturn->journal_entry_id !== null) {
                return $lockedReturn->fresh(['vendor', 'purchaseOrder', 'goodsReceipt', 'supplierInvoice', 'items.product', 'items.variant', 'journalEntry.lines.account']);
            }

            if (!in_array($lockedReturn->status, ['draft', 'approved'], true)) {
                throw new InvalidArgumentException("PurchaseReturn {$lockedReturn->return_number} cannot be dispatched from status '{$lockedReturn->status}'.");
            }

            if ((bool) Setting::get('p2p_return_require_approval', false) && $lockedReturn->status !== 'approved') {
                throw new InvalidArgumentException("PurchaseReturn {$lockedReturn->return_number} requires approval before dispatch.");
            }

            PeriodLockGuard::assertOpen(Carbon::parse($lockedReturn->return_date));

            $totalInvCost = 0.00;
            $totalVendorCredit = 0.00;

            foreach ($draftItems as $retItem) {
                /** @var GoodsReceiptItem $gi */
                $gi = $lockedGrnItems->get($retItem->goods_receipt_item_id);
                if (!$gi) {
                    throw new InvalidArgumentException("Referenced GoodsReceiptItem #{$retItem->goods_receipt_item_id} missing.");
                }

                $qty = (int) $retItem->quantity;
                $this->assertEligibleReturnQuantity($gi, $qty, $lockedBill, $lockedReturn->id);

                /** @var Product $product */
                $product = $lockedProducts->get($retItem->product_id);
                $variant = $retItem->variant_id ? $lockedVariants->get($retItem->variant_id) : null;

                if (!$product || (int) $product->stock_quantity < $qty) {
                    throw new InvalidArgumentException(
                        "Insufficient product stock on hand for SKU '{$product?->sku}': have " . (int) ($product?->stock_quantity ?? 0) . ", returning {$qty}. Use a non-inventory SupplierAdjustment (SADJ) claim instead."
                    );
                }
                if ($variant && (int) $variant->stock_quantity < $qty) {
                    throw new InvalidArgumentException(
                        "Insufficient variant stock on hand for '{$variant->name}': have {$variant->stock_quantity}, returning {$qty}."
                    );
                }

                // Consume FIFO layers under pessimistic locks
                $consumptions = [];
                $itemInvCost = 0.00;
                $remainingToConsume = $qty;

                $exactLayers = InventoryCostLayer::where('goods_receipt_item_id', $gi->id)
                    ->where('is_depleted', false)
                    ->where('remaining_quantity', '>', 0)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($exactLayers as $layer) {
                    if ($remainingToConsume <= 0) break;
                    $take = min((int) $layer->remaining_quantity, $remainingToConsume);
                    $layer->remaining_quantity -= $take;
                    $layer->is_depleted = $layer->remaining_quantity <= 0;
                    $layer->save();

                    $itemInvCost = round($itemInvCost + ($take * (float) $layer->unit_cost), 2);
                    $consumptions[] = [
                        'layer_id' => $layer->id,
                        'quantity' => $take,
                        'unit_cost' => (float) $layer->unit_cost,
                    ];
                    $remainingToConsume -= $take;
                }

                if ($remainingToConsume > 0) {
                    if (!$lockedReturn->allow_fungible_fifo_fallback) {
                        $exactAvail = $qty - $remainingToConsume;
                        throw new InvalidArgumentException(
                            "Original FIFO layer for GRN item #{$gi->id} only has {$exactAvail} remaining units (requested {$qty}). Enable fungible FIFO fallback or file a financial SADJ claim instead."
                        );
                    }

                    $fallbackQuery = InventoryCostLayer::where('product_id', $product->id)
                        ->where('is_depleted', false)
                        ->where('remaining_quantity', '>', 0)
                        ->where('goods_receipt_item_id', '!=', $gi->id);

                    if ($variant) {
                        $fallbackQuery->where('variant_id', $variant->id);
                    } else {
                        $fallbackQuery->whereNull('variant_id');
                    }

                    $fallbackLayers = $fallbackQuery->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
                    foreach ($fallbackLayers as $fl) {
                        if ($remainingToConsume <= 0) break;
                        $take = min((int) $fl->remaining_quantity, $remainingToConsume);
                        $fl->remaining_quantity -= $take;
                        $fl->is_depleted = $fl->remaining_quantity <= 0;
                        $fl->save();

                        $itemInvCost = round($itemInvCost + ($take * (float) $fl->unit_cost), 2);
                        $consumptions[] = [
                            'layer_id' => $fl->id,
                            'quantity' => $take,
                            'unit_cost' => (float) $fl->unit_cost,
                        ];
                        $remainingToConsume -= $take;
                    }
                }

                if ($remainingToConsume > 0) {
                    throw new InvalidArgumentException(
                        "Insufficient active FIFO cost layers for product '{$product->name}' ({$remainingToConsume} units unbacked). File a financial SADJ claim instead."
                    );
                }

                // Decrement physical stock atomically
                $product->decrement('stock_quantity', $qty);
                if ($variant) {
                    $variant->decrement('stock_quantity', $qty);
                }

                $avgLayerUnitCost = round($itemInvCost / $qty, 2);
                $lineCredit = round((float) $retItem->line_total, 2);
                $lineVariance = round($itemInvCost - $lineCredit, 2);

                $retItem->update([
                    'inventory_cost_layer_id' => $consumptions[0]['layer_id'] ?? null,
                    'layer_consumptions' => $consumptions,
                    'layer_unit_cost' => $avgLayerUnitCost,
                    'inventory_cost_total' => $itemInvCost,
                    'variance_amount' => $lineVariance,
                ]);

                InventoryMovement::create([
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'movement_type' => 'purchase_return',
                    'quantity' => -$qty,
                    'unit_cost' => $avgLayerUnitCost,
                    'total_cost' => $itemInvCost,
                    'balance_after' => (int) $product->fresh()->stock_quantity,
                    'reference_type' => 'PurchaseReturn',
                    'reference_id' => $lockedReturn->return_number,
                    'user_id' => $actor?->id,
                    'notes' => "Dispatched purchase return {$lockedReturn->return_number} against {$grn->receipt_number}",
                ]);

                // Update GRN item return counters accurately
                $gi->increment('quantity_returned', $qty);
                if ($lockedBill) {
                    $gi->increment('quantity_returned_billed', $qty);
                }

                $totalInvCost = round($totalInvCost + $itemInvCost, 2);
                $totalVendorCredit = round($totalVendorCredit + $lineCredit, 2);
            }

            // Compute settlement routing (2015 GRNI vs 2010 AP vs 1155 Vendor Receivables & Debit Claims)
            $settlementTarget = 'grni_reduction';
            $creditedApAmount = 0.00;
            $claimAmount = 0.00;

            if ($lockedBill) {
                $billDue = $lockedBill->due_amount;
                $creditedApAmount = min($totalVendorCredit, $billDue);
                $claimAmount = round($totalVendorCredit - $creditedApAmount, 2);

                if ($claimAmount > 0.009 && $creditedApAmount > 0.009) {
                    $settlementTarget = 'vendor_claim';
                } elseif ($claimAmount > 0.009) {
                    $settlementTarget = 'vendor_claim';
                } else {
                    $settlementTarget = 'ap_reduction';
                }
            }

            $lockedReturn->update([
                'status' => 'dispatched',
                'total_inventory_cost' => $totalInvCost,
                'total_vendor_credit' => $totalVendorCredit,
                'variance_amount' => round($totalInvCost - $totalVendorCredit, 2),
                'settlement_target' => $settlementTarget,
                'credited_ap_amount' => $creditedApAmount,
                'unsettled_claim_amount' => $claimAmount,
                'dispatched_by_user_id' => $actor?->id,
                'dispatched_at' => now(),
            ]);

            $je = AccountingService::postPurchaseReturn($lockedReturn);
            $lockedReturn->update(['journal_entry_id' => $je->id]);

            if ($lockedBill && $creditedApAmount > 0) {
                $lockedBill->update([
                    'credited_amount' => round((float) $lockedBill->credited_amount + $creditedApAmount, 2),
                ]);
                $this->recalculateInvoiceTotals($lockedBill);
            }

            AuditLog::log(
                $actor,
                'purchase_return.dispatched',
                'PurchaseReturn',
                $lockedReturn->id,
                "Dispatched {$lockedReturn->return_number} to {$vendor->company_name} (Inv Cost: ৳{$totalInvCost}, Credit: ৳{$totalVendorCredit}, Target: {$settlementTarget}) [JE: {$je->entry_number}]."
            );

            return $lockedReturn->fresh([
                'vendor',
                'purchaseOrder',
                'goodsReceipt',
                'supplierInvoice',
                'items.product',
                'items.variant',
                'journalEntry.lines.account',
            ]);
        });
    }

    public function cancel(PurchaseReturn $return, string $reason, ?User $actor = null): PurchaseReturn
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A cancellation reason is required.");
        }

        return DB::transaction(function () use ($return, $cleanReason, $actor) {
            $locked = PurchaseReturn::where('id', $return->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['draft', 'approved'], true) || $locked->journal_entry_id !== null) {
                throw new InvalidArgumentException("Only undispatched draft or approved purchase returns can be cancelled.");
            }

            $locked->update([
                'status' => 'cancelled',
                'active_reference_key' => null,
                'cancelled_by_user_id' => $actor?->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'purchase_return.cancelled',
                'PurchaseReturn',
                $locked->id,
                "Cancelled purchase return {$locked->return_number}. Reason: {$cleanReason}"
            );

            return $locked->fresh(['vendor', 'goodsReceipt', 'supplierInvoice', 'items']);
        });
    }

    public function reverse(PurchaseReturn $return, string $reason, ?User $actor = null): PurchaseReturn
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A reversal reason is required to reverse a dispatched purchase return.");
        }

        return DB::transaction(function () use ($return, $cleanReason, $actor) {
            $vendor = Vendor::where('id', $return->vendor_id)->lockForUpdate()->firstOrFail();
            GoodsReceipt::where('id', $return->goods_receipt_id)->lockForUpdate()->firstOrFail();

            $items = PurchaseReturnItem::where('purchase_return_id', $return->id)->orderBy('id')->lockForUpdate()->get();
            $grnItemIds = $items->pluck('goods_receipt_item_id')->unique()->sort()->values()->all();
            $lockedGrnItems = GoodsReceiptItem::whereIn('id', $grnItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $lockedBill = $return->supplier_invoice_id
                ? SupplierInvoice::where('id', $return->supplier_invoice_id)->lockForUpdate()->firstOrFail()
                : null;

            $productIds = $items->pluck('product_id')->unique()->sort()->values()->all();
            $lockedProducts = Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variantIds = $items->pluck('variant_id')->filter()->unique()->sort()->values()->all();
            $lockedVariants = !empty($variantIds)
                ? ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $locked = PurchaseReturn::where('id', $return->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'dispatched') {
                throw new InvalidArgumentException("Only unsettled dispatched purchase returns can be reversed (current status: '{$locked->status}').");
            }

            if ($locked->adjustments()->where('status', 'posted')->exists()) {
                throw new InvalidArgumentException("Cannot reverse {$locked->return_number} because supplier claim settlements already exist against it. Reverse those adjustments first.");
            }

            if (!$locked->journalEntry) {
                throw new InvalidArgumentException("PurchaseReturn {$locked->return_number} is missing its accounting journal entry.");
            }

            $revJe = AccountingService::reverseJournalEntry($locked->journalEntry, $cleanReason, $actor?->id);

            foreach ($items as $retItem) {
                /** @var GoodsReceiptItem|null $gi */
                $gi = $lockedGrnItems->get($retItem->goods_receipt_item_id);
                if ($gi) {
                    $gi->decrement('quantity_returned', min((int) $retItem->quantity, (int) $gi->quantity_returned));
                    if ($lockedBill) {
                        $gi->decrement('quantity_returned_billed', min((int) $retItem->quantity, (int) $gi->quantity_returned_billed));
                    }
                }

                // Restore FIFO cost layers losslessly
                $consumptions = $retItem->layer_consumptions ?: [];
                foreach ($consumptions as $c) {
                    $layer = InventoryCostLayer::where('id', (int) $c['layer_id'])->lockForUpdate()->first();
                    if ($layer) {
                        $layer->remaining_quantity += (int) $c['quantity'];
                        $layer->is_depleted = $layer->remaining_quantity <= 0;
                        $layer->save();
                    }
                }

                /** @var Product|null $product */
                $product = $lockedProducts->get($retItem->product_id);
                $variant = $retItem->variant_id ? $lockedVariants->get($retItem->variant_id) : null;
                if ($product) {
                    $product->increment('stock_quantity', (int) $retItem->quantity);
                }
                if ($variant) {
                    $variant->increment('stock_quantity', (int) $retItem->quantity);
                }

                InventoryMovement::create([
                    'product_id' => $retItem->product_id,
                    'variant_id' => $retItem->variant_id,
                    'movement_type' => 'manual_adjustment',
                    'quantity' => (int) $retItem->quantity,
                    'unit_cost' => (float) $retItem->layer_unit_cost,
                    'total_cost' => (float) $retItem->inventory_cost_total,
                    'balance_after' => (int) ($product?->fresh()->stock_quantity ?? 0),
                    'reference_type' => 'PurchaseReturnReversal',
                    'reference_id' => $locked->return_number,
                    'user_id' => $actor?->id,
                    'notes' => "Reversed return {$locked->return_number}: {$cleanReason}",
                ]);
            }

            if ($lockedBill && (float) $locked->credited_ap_amount > 0) {
                $lockedBill->update([
                    'credited_amount' => max(0.00, round((float) $lockedBill->credited_amount - (float) $locked->credited_ap_amount, 2)),
                ]);
                $this->recalculateInvoiceTotals($lockedBill);
            }

            $locked->update([
                'status' => 'reversed',
                'active_reference_key' => null,
                'unsettled_claim_amount' => 0.00,
                'reversal_journal_entry_id' => $revJe->id,
                'reversed_by_user_id' => $actor?->id,
                'reversed_at' => now(),
                'reversal_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'purchase_return.reversed',
                'PurchaseReturn',
                $locked->id,
                "Reversed purchase return {$locked->return_number} for {$vendor->company_name} [Rev JE: {$revJe->entry_number}]. Reason: {$cleanReason}"
            );

            return $locked->fresh([
                'vendor',
                'goodsReceipt',
                'supplierInvoice',
                'items',
                'journalEntry',
                'reversalJournalEntry',
            ]);
        });
    }

    private function assertEligibleReturnQuantity(
        GoodsReceiptItem $grnItem,
        int $qty,
        ?SupplierInvoice $bill = null,
        ?int $excludeReturnId = null
    ): void {
        if ($bill) {
            $billedQty = (int) SupplierInvoiceItem::where('supplier_invoice_id', $bill->id)
                ->where('goods_receipt_item_id', $grnItem->id)
                ->sum('quantity');

            if ($billedQty <= 0) {
                throw new InvalidArgumentException(
                    "GoodsReceiptItem #{$grnItem->id} was not billed on {$bill->invoice_number}."
                );
            }

            $alreadyReturnedOnBill = (int) PurchaseReturnItem::where('goods_receipt_item_id', $grnItem->id)
                ->whereHas('purchaseReturn', function ($q) use ($bill, $excludeReturnId) {
                    $q->where('supplier_invoice_id', $bill->id)
                        ->whereIn('status', ['dispatched', 'settled']);
                    if ($excludeReturnId !== null) {
                        $q->where('id', '!=', $excludeReturnId);
                    }
                })
                ->sum('quantity');

            $billRemaining = max(0, $billedQty - $alreadyReturnedOnBill);
            if ($qty > $billRemaining) {
                throw new InvalidArgumentException(
                    "Return quantity ({$qty}) exceeds remaining returnable quantity ({$billRemaining}) billed on {$bill->invoice_number}."
                );
            }

            if ($qty > $grnItem->remaining_returnable_quantity) {
                throw new InvalidArgumentException(
                    "Return quantity ({$qty}) exceeds remaining physical GRN quantity ({$grnItem->remaining_returnable_quantity})."
                );
            }
        } else {
            if ($qty > $grnItem->remaining_billable_quantity) {
                throw new InvalidArgumentException(
                    "Unbilled return quantity ({$qty}) exceeds remaining unbilled GRN quantity ({$grnItem->remaining_billable_quantity}). Link the posted Supplier Invoice to return already-billed units."
                );
            }
        }
    }

    private function recalculateInvoiceTotals(SupplierInvoice $bill): void
    {
        $paidAmount = round((float) SupplierPaymentAllocation::where('supplier_invoice_id', $bill->id)
            ->where('status', 'posted')
            ->sum('amount'), 2);
        $creditedAmount = round((float) $bill->credited_amount, 2);
        $debitAdjAmount = round((float) ($bill->debit_adjustment_amount ?? 0), 2);
        $due = max(0.00, round((float) $bill->total_amount + $debitAdjAmount - $paidAmount - $creditedAmount, 2));

        $newStatus = $due <= 0.009
            ? 'paid'
            : (($paidAmount > 0.009 || $creditedAmount > 0.009) ? 'partially_paid' : 'posted');

        $bill->update([
            'paid_amount' => $paidAmount,
            'status' => $newStatus,
        ]);
    }
}
