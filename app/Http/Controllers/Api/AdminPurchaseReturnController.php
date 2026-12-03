<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryCostLayer;
use App\Models\PurchaseReturn;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Services\IdempotencyService;
use App\Services\PurchaseReturnService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class AdminPurchaseReturnController extends Controller
{
    public function __construct(private PurchaseReturnService $returnService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.view', 'purchase_returns.manage', 'goods_receipts.view', 'goods_receipts.manage', 'accounting.view');

        $query = PurchaseReturn::with([
            'vendor',
            'purchaseOrder',
            'goodsReceipt',
            'supplierInvoice',
            'journalEntry',
            'createdByUser',
        ])->withCount('items')->orderByDesc('return_date')->orderByDesc('id');

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->input('vendor_id'));
        }
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('settlement_target')) {
            $query->where('settlement_target', $request->input('settlement_target'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                    ->orWhere('external_reference', 'like', "%{$search}%")
                    ->orWhereHas('goodsReceipt', fn ($gq) => $gq->where('receipt_number', 'like', "%{$search}%"))
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'like', "%{$search}%"))
                    ->orWhereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$search}%"))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', "%{$search}%")->orWhere('company_name', 'like', "%{$search}%")->orWhere('vendor_code', 'like', "%{$search}%"));
            });
        }

        $perPage = min(100, max(5, (int) $request->input('per_page', 20)));
        $returns = $query->paginate($perPage);

        $dispatched = PurchaseReturn::whereIn('status', ['dispatched', 'settled'])->get();

        return response()->json([
            'purchase_returns' => $returns,
            'stats' => [
                'total_returns' => PurchaseReturn::count(),
                'dispatched_count' => $dispatched->count(),
                'open_claims_amount' => round((float) $dispatched->sum('unsettled_claim_amount'), 2),
                'total_returned_value' => round((float) $dispatched->sum('total_vendor_credit'), 2),
            ],
        ]);
    }

    public function eligibleItems(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.view', 'purchase_returns.manage', 'goods_receipts.manage', 'accounting.view');

        $query = GoodsReceiptItem::with(['goodsReceipt.vendor', 'purchaseOrderItem.purchaseOrder', 'product', 'variant'])
            ->whereHas('goodsReceipt', function ($q) use ($request) {
                $q->where('status', 'posted');
                if ($request->filled('vendor_id')) {
                    $q->where('vendor_id', (int) $request->input('vendor_id'));
                }
                if ($request->filled('goods_receipt_id')) {
                    $q->where('id', (int) $request->input('goods_receipt_id'));
                }
            })
            ->whereRaw('(CAST(quantity_received AS SIGNED) - CAST(quantity_returned AS SIGNED)) > 0')
            ->orderByDesc('id');

        $items = $query->get()->map(function (GoodsReceiptItem $gi) {
            $exactRemaining = (int) InventoryCostLayer::where('goods_receipt_item_id', $gi->id)
                ->where('is_depleted', false)
                ->sum('remaining_quantity');

            $skuQuery = InventoryCostLayer::where('product_id', $gi->product_id)->where('is_depleted', false);
            if ($gi->variant_id) {
                $skuQuery->where('variant_id', $gi->variant_id);
            } else {
                $skuQuery->whereNull('variant_id');
            }
            $totalLayerStock = (int) $skuQuery->sum('remaining_quantity');

            $postedBills = SupplierInvoiceItem::with('supplierInvoice')
                ->where('goods_receipt_item_id', $gi->id)
                ->whereHas('supplierInvoice', fn ($q) => $q->whereIn('status', ['posted', 'partially_paid', 'paid']))
                ->get()
                ->map(fn (SupplierInvoiceItem $si) => [
                    'supplier_invoice_id' => $si->supplier_invoice_id,
                    'invoice_number' => $si->supplierInvoice?->invoice_number,
                    'status' => $si->supplierInvoice?->status,
                    'due_amount' => $si->supplierInvoice?->due_amount,
                    'billed_quantity' => $si->quantity,
                    'unit_cost' => (float) $si->unit_cost,
                ]);

            return [
                'goods_receipt_item_id' => $gi->id,
                'goods_receipt_id' => $gi->goods_receipt_id,
                'receipt_number' => $gi->goodsReceipt?->receipt_number,
                'vendor_id' => $gi->goodsReceipt?->vendor_id,
                'vendor_name' => $gi->goodsReceipt?->vendor?->company_name ?: $gi->goodsReceipt?->vendor?->name,
                'purchase_order_id' => $gi->goodsReceipt?->purchase_order_id,
                'po_number' => $gi->purchaseOrderItem?->purchaseOrder?->po_number,
                'product_id' => $gi->product_id,
                'variant_id' => $gi->variant_id,
                'product_name' => $gi->purchaseOrderItem?->product_name ?: $gi->product?->name,
                'sku' => $gi->purchaseOrderItem?->sku ?: ($gi->variant?->sku ?: $gi->product?->sku),
                'quantity_received' => (int) $gi->quantity_received,
                'quantity_returned' => (int) $gi->quantity_returned,
                'quantity_billed' => (int) $gi->quantity_billed,
                'remaining_billable_quantity' => $gi->remaining_billable_quantity,
                'remaining_returnable_quantity' => $gi->remaining_returnable_quantity,
                'unit_cost' => (float) $gi->unit_cost,
                'exact_layer_remaining' => $exactRemaining,
                'total_sku_layer_stock' => $totalLayerStock,
                'posted_bills' => $postedBills,
            ];
        })->values();

        $bills = SupplierInvoice::whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->when($request->filled('vendor_id'), fn ($q) => $q->where('vendor_id', (int) $request->input('vendor_id')))
            ->orderByDesc('id')
            ->get(['id', 'invoice_number', 'vendor_id', 'status', 'total_amount', 'paid_amount', 'credited_amount', 'debit_adjustment_amount']);

        return response()->json([
            'eligible_items' => $items,
            'posted_bills' => $bills,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.view', 'purchase_returns.manage', 'goods_receipts.view', 'goods_receipts.manage', 'accounting.view');

        $ret = PurchaseReturn::with([
            'vendor',
            'purchaseOrder',
            'goodsReceipt',
            'supplierInvoice',
            'items.goodsReceiptItem',
            'items.purchaseOrderItem',
            'items.inventoryCostLayer',
            'items.product.primaryImage',
            'items.variant',
            'adjustments.journalEntry',
            'journalEntry.lines.account',
            'reversalJournalEntry.lines.account',
            'createdByUser',
            'approvedByUser',
            'dispatchedByUser',
            'reversedByUser',
            'cancelledByUser',
        ])->findOrFail($id);

        $auditLogs = AuditLog::where('entity_type', 'PurchaseReturn')
            ->where('entity_id', $ret->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'purchase_return' => $ret,
            'audit_logs' => $auditLogs,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.manage', 'goods_receipts.manage', 'accounting.manage');

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'goods_receipt_id' => 'required|exists:goods_receipts,id',
            'supplier_invoice_id' => 'nullable|exists:supplier_invoices,id',
            'return_date' => 'required|date',
            'reason_category' => 'required|in:damaged,rejected,wrong_item,warranty,overstock,other',
            'reason' => 'required|string|min:3|max:500',
            'external_reference' => 'nullable|string|max:100',
            'allow_fungible_fifo_fallback' => 'nullable|boolean',
            'auto_dispatch' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.goods_receipt_item_id' => 'required|exists:goods_receipt_items,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.credit_unit_cost' => 'nullable|numeric|min:0.01',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'pret_create:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $validated) {
                    $ret = $this->returnService->create($validated, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Purchase Return {$ret->return_number} saved ({$ret->status}).",
                        'purchase_return' => $ret,
                    ], 201);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['message' => 'Duplicate external return reference for this vendor.'], 422);
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.approve', 'accounting.manage');

        $ret = PurchaseReturn::findOrFail($id);
        $autoDispatch = (bool) $request->boolean('auto_dispatch', false);

        try {
            $updated = $this->returnService->approve($ret, $request->user(), $autoDispatch);
            return response()->json([
                'success' => true,
                'message' => "Purchase Return {$updated->return_number} approved ({$updated->status}).",
                'purchase_return' => $updated,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function dispatchReturn(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.manage', 'purchase_returns.approve', 'goods_receipts.manage', 'accounting.manage');

        $ret = PurchaseReturn::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'pret_dispatch:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['purchase_return_id' => $id],
                function () use ($ret, $request) {
                    $dispatched = $this->returnService->dispatch($ret, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Purchase Return {$dispatched->return_number} dispatched ({$dispatched->settlement_target}).",
                        'purchase_return' => $dispatched,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.manage', 'accounting.manage');

        $validated = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $ret = PurchaseReturn::findOrFail($id);

        try {
            $cancelled = $this->returnService->cancel($ret, $validated['reason'], $request->user());
            return response()->json([
                'success' => true,
                'message' => "Purchase Return {$cancelled->return_number} cancelled.",
                'purchase_return' => $cancelled,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_returns.approve', 'accounting.manage');

        $validated = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $ret = PurchaseReturn::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'pret_rev:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['purchase_return_id' => $id, 'reason' => $validated['reason']],
                function () use ($ret, $validated, $request) {
                    $reversed = $this->returnService->reverse($ret, $validated['reason'], $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Purchase Return {$reversed->return_number} reversed cleanly.",
                        'purchase_return' => $reversed,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
