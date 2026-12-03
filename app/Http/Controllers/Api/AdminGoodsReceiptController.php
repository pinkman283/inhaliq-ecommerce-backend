<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\AccountingService;
use App\Services\DocumentSequenceService;
use App\Services\IdempotencyService;
use App\Services\InventoryCostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminGoodsReceiptController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'goods_receipts.view', 'goods_receipts.manage');

        $query = GoodsReceipt::with(['purchaseOrder', 'vendor', 'receivedByUser'])
            ->withCount('items')
            ->latest();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'like', "%{$search}%")
                  ->orWhereHas('purchaseOrder', function ($pq) use ($search) {
                      $pq->where('po_number', 'like', "%{$search}%");
                  })
                  ->orWhereHas('vendor', function ($vq) use ($search) {
                      $vq->where('name', 'like', "%{$search}%")
                         ->orWhere('company_name', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('received_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('received_date', '<=', $request->input('date_to'));
        }

        $perPage = (int) $request->input('per_page', 20);
        $receipts = $query->paginate($perPage);

        return response()->json($receipts);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'goods_receipts.view', 'goods_receipts.manage');

        $receipt = GoodsReceipt::with([
            'purchaseOrder.items',
            'vendor',
            'receivedByUser',
            'reversedByUser',
            'reversalJournalEntry',
            'items.product.primaryImage',
            'items.variant',
            'items.purchaseOrderItem',
        ])->findOrFail($id);

        return response()->json($receipt);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'goods_receipts.manage');

        $validated = $request->validate([
            'purchase_order_id' => 'required|exists:purchase_orders,id',
            'received_date' => 'required|date',
            'notes' => 'nullable|string|max:5000',
            'items' => 'required|array|min:1',
            'items.*.purchase_order_item_id' => 'required|exists:purchase_order_items,id',
            'items.*.quantity_received' => 'required|integer|min:0',
            'items.*.quantity_damaged' => 'nullable|integer|min:0',
            'items.*.quantity_rejected' => 'nullable|integer|min:0',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'grn:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $validated) {
                    return DB::transaction(function () use ($request, $validated) {
                        \App\Services\PeriodLockGuard::assertOpen($validated['received_date']);
                        $po = PurchaseOrder::where('id', $validated['purchase_order_id'])->lockForUpdate()->firstOrFail();

                    if (!in_array($po->status, ['approved', 'partially_received'], true)) {
                        return response()->json([
                            'message' => "Goods can only be received against an 'approved' or 'partially_received' PO. Current status: {$po->status}",
                        ], 422);
                    }

                    // Aggregate submitted items by purchase_order_item_id to catch duplicate line inputs deterministically
                    $aggregated = [];
                    foreach ($validated['items'] as $itemInput) {
                        $poItemId = (int) $itemInput['purchase_order_item_id'];
                        $qtyReceived = (int) $itemInput['quantity_received'];
                        $qtyDamaged = (int) ($itemInput['quantity_damaged'] ?? 0);
                        $qtyRejected = (int) ($itemInput['quantity_rejected'] ?? 0);

                        if ($qtyReceived <= 0 && $qtyDamaged <= 0 && $qtyRejected <= 0) {
                            continue;
                        }

                        if (!isset($aggregated[$poItemId])) {
                            $aggregated[$poItemId] = ['received' => 0, 'damaged' => 0, 'rejected' => 0];
                        }
                        $aggregated[$poItemId]['received'] += $qtyReceived;
                        $aggregated[$poItemId]['damaged'] += $qtyDamaged;
                        $aggregated[$poItemId]['rejected'] += $qtyRejected;
                    }

                    if (empty($aggregated)) {
                        return response()->json([
                            'message' => 'Cannot create a zero-quantity Goods Receipt. At least one item must have received, damaged, or rejected quantity > 0.',
                        ], 422);
                    }

                    ksort($aggregated);
                    $lockedPoItems = PurchaseOrderItem::where('purchase_order_id', $po->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    foreach ($aggregated as $poItemId => $counts) {
                        $poItem = $lockedPoItems->get($poItemId);
                        if (!$poItem) {
                            return response()->json([
                                'message' => "PO item #{$poItemId} does not belong to Purchase Order #{$po->po_number}.",
                            ], 422);
                        }

                        $remainingOrderable = max(0, (int) $poItem->quantity_ordered - (int) $poItem->quantity_received);
                        if ($counts['received'] > $remainingOrderable) {
                            return response()->json([
                                'message' => "Cannot receive {$counts['received']} unit(s) for '{$poItem->sku}'; remaining ordered quantity on {$po->po_number} is {$remainingOrderable}.",
                            ], 422);
                        }
                    }

                    $receiptNumber = DocumentSequenceService::nextGoodsReceiptNumber();

                    $receipt = GoodsReceipt::create([
                        'receipt_number' => $receiptNumber,
                        'purchase_order_id' => $po->id,
                        'vendor_id' => $po->vendor_id,
                        'received_by_user_id' => $request->user()->id,
                        'received_date' => $validated['received_date'],
                        'status' => 'posted',
                        'notes' => $validated['notes'] ?? null,
                    ]);

                    $totalReceivedInBatch = 0;

                    foreach ($aggregated as $poItemId => $counts) {
                        /** @var PurchaseOrderItem $poItem */
                        $poItem = $lockedPoItems->get($poItemId);
                        $qtyReceived = $counts['received'];
                        $qtyDamaged = $counts['damaged'];
                        $qtyRejected = $counts['rejected'];
                        $totalCost = round($qtyReceived * (float) $poItem->unit_cost, 2);

                        $grItem = GoodsReceiptItem::create([
                            'goods_receipt_id' => $receipt->id,
                            'purchase_order_item_id' => $poItem->id,
                            'product_id' => $poItem->product_id,
                            'variant_id' => $poItem->variant_id,
                            'quantity_received' => $qtyReceived,
                            'quantity_damaged' => $qtyDamaged,
                            'quantity_rejected' => $qtyRejected,
                            'quantity_returned' => 0,
                            'quantity_billed' => 0,
                            'unit_cost' => $poItem->unit_cost,
                            'total_cost' => $totalCost,
                        ]);

                        if ($qtyReceived > 0) {
                            $poItem->increment('quantity_received', $qtyReceived);
                            InventoryCostingService::receiveGoods(
                                $grItem,
                                $request->user(),
                                "Received shipment via GRN #{$receiptNumber} for PO #{$po->po_number}"
                            );
                            $totalReceivedInBatch += $qtyReceived;
                        }
                        if ($qtyDamaged > 0) {
                            $poItem->increment('quantity_damaged', $qtyDamaged);
                        }
                        if ($qtyRejected > 0) {
                            $poItem->increment('quantity_rejected', $qtyRejected);
                        }
                    }

                    $po->load('items');
                    $allReceived = $po->items->every(fn (PurchaseOrderItem $item) => (int) $item->quantity_received >= (int) $item->quantity_ordered);
                    $anyReceived = $po->items->contains(fn (PurchaseOrderItem $item) => (int) $item->quantity_received > 0);

                    $newPoStatus = $allReceived ? 'received' : ($anyReceived ? 'partially_received' : $po->status);
                    if ($newPoStatus !== $po->status) {
                        $po->update(['status' => $newPoStatus]);
                    }

                    AuditLog::log(
                        $request->user(),
                        'goods_receipt.created',
                        'GoodsReceipt',
                        $receipt->id,
                        "Processed Goods Receipt {$receipt->receipt_number} for PO #{$po->po_number} ({$totalReceivedInBatch} good unit(s) received into FIFO stock)."
                    );

                    AccountingService::postGoodsReceipt($receipt->load('items', 'vendor', 'purchaseOrder'));

                    return response()->json([
                        'message' => "Goods receipt note {$receipt->receipt_number} processed successfully.",
                        'goods_receipt' => $receipt->load(['items.product', 'vendor', 'purchaseOrder']),
                        'purchase_order_status' => $newPoStatus,
                    ], 201);
                });
            },
            $request->user()?->id
        );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'goods_receipts.manage');

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? "grn_rev:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['grn_id' => $id, 'reason' => $validated['reason']],
                function () use ($request, $id, $validated) {
                    return DB::transaction(function () use ($request, $id, $validated) {
                        \App\Services\PeriodLockGuard::assertOpen(now()->toDateString());
                        $receiptHeader = GoodsReceipt::findOrFail($id);
                    $po = PurchaseOrder::where('id', $receiptHeader->purchase_order_id)->lockForUpdate()->firstOrFail();

                    PurchaseOrderItem::where('purchase_order_id', $po->id)->orderBy('id')->lockForUpdate()->get();

                    $receipt = GoodsReceipt::where('id', $id)->lockForUpdate()->firstOrFail();
                    if ($receipt->status === 'reversed') {
                        return response()->json([
                            'message' => "Goods Receipt {$receipt->receipt_number} has already been reversed.",
                        ], 422);
                    }

                    $items = GoodsReceiptItem::where('goods_receipt_id', $receipt->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($items as $item) {
                        if ((int) $item->quantity_billed > 0) {
                            return response()->json([
                                'message' => "Cannot reverse GRN {$receipt->receipt_number}: line #{$item->id} already has {$item->quantity_billed} billed unit(s). Reverse the Supplier Invoice first.",
                            ], 422);
                        }
                        if ((int) $item->quantity_returned > 0) {
                            return response()->json([
                                'message' => "Cannot reverse GRN {$receipt->receipt_number}: line #{$item->id} already has {$item->quantity_returned} unit(s) returned to vendor.",
                            ], 422);
                        }

                        if ((int) $item->quantity_received > 0) {
                            $layers = InventoryCostLayer::where('goods_receipt_item_id', $item->id)
                                ->orderBy('id')
                                ->lockForUpdate()
                                ->get();
                            $remainingSum = (int) $layers->sum('remaining_quantity');
                            $initialSum = (int) $layers->sum('initial_quantity');
                            if ($remainingSum !== (int) $item->quantity_received || $remainingSum !== $initialSum) {
                                return response()->json([
                                    'message' => "Cannot reverse GRN {$receipt->receipt_number}: FIFO inventory from this receipt has already been partially or fully consumed.",
                                ], 422);
                            }
                        }
                    }

                    // Execute stock & layer rollback in deterministic product lock order
                    foreach ($items as $item) {
                        $poItem = PurchaseOrderItem::where('id', $item->purchase_order_item_id)->lockForUpdate()->firstOrFail();
                        $qtyReceived = (int) $item->quantity_received;
                        $qtyDamaged = (int) $item->quantity_damaged;
                        $qtyRejected = (int) $item->quantity_rejected;

                        if ($qtyReceived > 0) {
                            $product = Product::where('id', $item->product_id)->lockForUpdate()->firstOrFail();
                            $variant = $item->variant_id
                                ? ProductVariant::where('id', $item->variant_id)->lockForUpdate()->first()
                                : null;

                            if ((int) $product->stock_quantity < $qtyReceived
                                || ($variant && (int) $variant->stock_quantity < $qtyReceived)
                            ) {
                                return response()->json([
                                    'message' => "Cannot reverse GRN {$receipt->receipt_number}: insufficient stock on hand for '{$product->name}'.",
                                ], 422);
                            }

                            $layers = InventoryCostLayer::where('goods_receipt_item_id', $item->id)
                                ->orderBy('id')
                                ->lockForUpdate()
                                ->get();
                            foreach ($layers as $layer) {
                                $layer->remaining_quantity = 0;
                                $layer->is_depleted = true;
                                $layer->save();
                            }

                            $product->decrement('stock_quantity', $qtyReceived);
                            if ($variant) {
                                $variant->decrement('stock_quantity', $qtyReceived);
                            }

                            $balanceAfter = (int) $product->fresh()->stock_quantity;
                            InventoryMovement::create([
                                'product_id' => $product->id,
                                'variant_id' => $variant?->id,
                                'movement_type' => 'grn_reversal',
                                'quantity' => -$qtyReceived,
                                'unit_cost' => $item->unit_cost,
                                'total_cost' => round((float) $item->total_cost, 2),
                                'balance_after' => $balanceAfter,
                                'reference_type' => 'GoodsReceiptReversal',
                                'reference_id' => $receipt->receipt_number,
                                'user_id' => $request->user()->id,
                                'notes' => "Reversed GRN #{$receipt->receipt_number}: {$validated['reason']}",
                            ]);

                            $poItem->decrement('quantity_received', min($qtyReceived, (int) $poItem->quantity_received));
                        }

                        if ($qtyDamaged > 0) {
                            $poItem->decrement('quantity_damaged', min($qtyDamaged, (int) $poItem->quantity_damaged));
                        }
                        if ($qtyRejected > 0) {
                            $poItem->decrement('quantity_rejected', min($qtyRejected, (int) $poItem->quantity_rejected));
                        }
                    }

                    $revJe = null;
                    $origJe = JournalEntry::where('reference_type', 'GoodsReceipt')
                        ->where('reference_id', $receipt->id)
                        ->first();
                    if ($origJe && !$origJe->is_reversed) {
                        $revJe = AccountingService::reverseJournalEntry(
                            $origJe,
                            "GRN reversal {$receipt->receipt_number}: {$validated['reason']}",
                            $request->user()->id
                        );
                    }

                    $receipt->update([
                        'status' => 'reversed',
                        'reversed_at' => now(),
                        'reversed_by_user_id' => $request->user()->id,
                        'reversal_reason' => $validated['reason'],
                        'reversal_journal_entry_id' => $revJe?->id,
                    ]);

                    $po->load('items');
                    if (in_array($po->status, ['received', 'partially_received'], true)) {
                        $anyReceivedLeft = $po->items->contains(fn (PurchaseOrderItem $item) => (int) $item->quantity_received > 0);
                        $allReceivedLeft = $po->items->every(fn (PurchaseOrderItem $item) => (int) $item->quantity_received >= (int) $item->quantity_ordered);
                        $po->update([
                            'status' => $allReceivedLeft ? 'received' : ($anyReceivedLeft ? 'partially_received' : 'approved'),
                        ]);
                    }

                    AuditLog::log(
                        $request->user(),
                        'goods_receipt.reversed',
                        'GoodsReceipt',
                        $receipt->id,
                        "Reversed Goods Receipt {$receipt->receipt_number} for PO #{$po->po_number}. Reason: {$validated['reason']}"
                    );

                    return response()->json([
                        'message' => "Goods receipt note {$receipt->receipt_number} reversed successfully.",
                        'goods_receipt' => $receipt->fresh(['items.product', 'vendor', 'purchaseOrder', 'reversalJournalEntry']),
                        'purchase_order_status' => $po->fresh()->status,
                    ]);
                });
            },
            $request->user()?->id
        );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
