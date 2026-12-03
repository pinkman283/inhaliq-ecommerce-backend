<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Vendor;
use App\Services\DocumentSequenceService;
use App\Services\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminPurchaseOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.view');

        $query = PurchaseOrder::with(['vendor', 'createdByUser', 'approvedByUser'])
            ->withCount('items')
            ->latest();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                  ->orWhereHas('vendor', function ($vq) use ($search) {
                      $vq->where('name', 'like', "%{$search}%")
                         ->orWhere('company_name', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->input('vendor_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('order_date', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('order_date', '<=', $request->input('date_to'));
        }

        $perPage = (int) $request->input('per_page', 20);
        $purchaseOrders = $query->paginate($perPage);

        // Procurement summary stats
        $totalPOs = PurchaseOrder::count();
        $draftCount = PurchaseOrder::where('status', 'draft')->count();
        $submittedCount = PurchaseOrder::where('status', 'submitted')->count();
        $approvedCount = PurchaseOrder::where('status', 'approved')->count();
        $partiallyReceivedCount = PurchaseOrder::where('status', 'partially_received')->count();
        $receivedCount = PurchaseOrder::where('status', 'received')->count();
        $totalSpend = (float) PurchaseOrder::whereIn('status', ['approved', 'partially_received', 'received'])->sum('total_amount');

        return response()->json([
            'purchase_orders' => $purchaseOrders,
            'stats' => [
                'total_pos' => $totalPOs,
                'draft_count' => $draftCount,
                'submitted_count' => $submittedCount,
                'approved_count' => $approvedCount,
                'partially_received_count' => $partiallyReceivedCount,
                'received_count' => $receivedCount,
                'total_procurement_spend' => $totalSpend,
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.view');

        $po = PurchaseOrder::with([
            'vendor',
            'createdByUser',
            'approvedByUser',
            'shortClosedByUser',
            'items.product.primaryImage',
            'items.variant',
            'goodsReceipts.items',
            'goodsReceipts.receivedByUser',
            'supplierPayments',
        ])->findOrFail($id);

        return response()->json($po);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.create');

        $validated = $this->validatePoPayload($request);
        $scopedKey = $this->resolveIdempotencyKey($request, 'po_create');

        return IdempotencyService::run(
            $scopedKey,
            $validated,
            function () use ($request, $validated) {
                return DB::transaction(function () use ($request, $validated) {
                    $vendor = Vendor::where('id', $validated['vendor_id'])->lockForUpdate()->firstOrFail();
                    if ($vendor->status !== 'active') {
                        return response()->json([
                            'message' => "Cannot create Purchase Order for inactive vendor '{$vendor->company_name}'.",
                        ], 422);
                    }

                    $built = $this->buildItemsAndTotals($validated);
                    $poNumber = DocumentSequenceService::nextPurchaseOrderNumber();

                    $po = PurchaseOrder::create([
                        'po_number' => $poNumber,
                        'vendor_id' => $vendor->id,
                        'status' => 'draft',
                        'order_date' => $validated['order_date'],
                        'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                        'subtotal' => $built['subtotal'],
                        'shipping_cost' => $built['shipping_cost'],
                        'tax_amount' => $built['tax_amount'],
                        'other_costs' => $built['other_costs'],
                        'total_amount' => $built['total_amount'],
                        'notes' => $validated['notes'] ?? null,
                        'created_by_user_id' => $request->user()->id,
                    ]);

                    foreach ($built['items'] as $itemData) {
                        $po->items()->create($itemData);
                    }

                    AuditLog::log(
                        $request->user(),
                        'purchase_order.created',
                        'PurchaseOrder',
                        $po->id,
                        "Drafted Purchase Order {$po->po_number} for vendor #{$po->vendor_id} (Total: ৳{$po->total_amount}).",
                        null,
                        $po->toArray()
                    );

                    return response()->json([
                        'message' => "Purchase order {$po->po_number} created in draft status.",
                        'purchase_order' => $po->load(['vendor', 'items']),
                    ], 201);
                });
            },
            $request->user()?->id
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.create');

        $validated = $this->validatePoPayload($request);
        $scopedKey = $this->resolveIdempotencyKey($request, "po_update:{$id}");

        return IdempotencyService::run(
            $scopedKey,
            $validated,
            function () use ($request, $id, $validated) {
                return DB::transaction(function () use ($request, $id, $validated) {
                    $po = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();

                    if ($po->status !== 'draft') {
                        return response()->json([
                            'message' => "Only draft Purchase Orders can be edited. Current status: {$po->status}.",
                        ], 422);
                    }

                    $vendor = Vendor::where('id', $validated['vendor_id'])->lockForUpdate()->firstOrFail();
                    if ($vendor->status !== 'active') {
                        return response()->json([
                            'message' => "Cannot assign Purchase Order to inactive vendor '{$vendor->company_name}'.",
                        ], 422);
                    }

                    $oldValues = $po->load('items')->toArray();
                    $built = $this->buildItemsAndTotals($validated);

                    $po->update([
                        'vendor_id' => $vendor->id,
                        'order_date' => $validated['order_date'],
                        'expected_delivery_date' => $validated['expected_delivery_date'] ?? null,
                        'subtotal' => $built['subtotal'],
                        'shipping_cost' => $built['shipping_cost'],
                        'tax_amount' => $built['tax_amount'],
                        'other_costs' => $built['other_costs'],
                        'total_amount' => $built['total_amount'],
                        'notes' => $validated['notes'] ?? null,
                    ]);

                    $po->items()->delete();
                    foreach ($built['items'] as $itemData) {
                        $po->items()->create($itemData);
                    }

                    AuditLog::log(
                        $request->user(),
                        'purchase_order.updated',
                        'PurchaseOrder',
                        $po->id,
                        "Updated draft Purchase Order {$po->po_number} (New Total: ৳{$po->total_amount}).",
                        $oldValues,
                        $po->fresh('items')->toArray()
                    );

                    return response()->json([
                        'message' => "Purchase Order {$po->po_number} updated successfully.",
                        'purchase_order' => $po->fresh(['vendor', 'items']),
                    ]);
                });
            },
            $request->user()?->id
        );
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.create');

        return DB::transaction(function () use ($request, $id) {
            $po = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($po->status !== 'draft') {
                return response()->json(['message' => "Only draft POs can be submitted. Current status: {$po->status}"], 422);
            }

            $vendor = Vendor::where('id', $po->vendor_id)->lockForUpdate()->first();
            if (!$vendor || $vendor->status !== 'active') {
                return response()->json(['message' => 'Cannot submit Purchase Order for an inactive or missing vendor.'], 422);
            }

            $po->update(['status' => 'submitted']);

            AuditLog::log(
                $request->user(),
                'purchase_order.submitted',
                'PurchaseOrder',
                $po->id,
                "Submitted Purchase Order {$po->po_number} for administrative approval."
            );

            return response()->json([
                'message' => "Purchase Order {$po->po_number} submitted successfully.",
                'purchase_order' => $po->fresh(['vendor', 'items']),
            ]);
        });
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.approve');

        $scopedKey = $this->resolveIdempotencyKey($request, "po_approve:{$id}");

        return IdempotencyService::run(
            $scopedKey,
            ['po_id' => $id, 'action' => 'approve'],
            function () use ($request, $id) {
                return DB::transaction(function () use ($request, $id) {
                    $po = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();

                    if (!in_array($po->status, ['draft', 'submitted'], true)) {
                        return response()->json(['message' => "PO cannot be approved in its current status ({$po->status})."], 422);
                    }

                    $actor = $request->user();
                    $isSelfApproval = (int) $po->created_by_user_id === (int) $actor->id;
                    if ($isSelfApproval && !$actor->isSuperAdmin()) {
                        return response()->json([
                            'message' => 'Segregation of duties violation: the creator of a Purchase Order cannot self-approve it.',
                        ], 422);
                    }

                    $vendor = Vendor::where('id', $po->vendor_id)->lockForUpdate()->first();
                    if (!$vendor || $vendor->status !== 'active') {
                        return response()->json(['message' => 'Cannot approve Purchase Order for an inactive or missing vendor.'], 422);
                    }

                    $po->update([
                        'status' => 'approved',
                        'approved_by_user_id' => $actor->id,
                        'approved_at' => now(),
                    ]);

                    $overrideNote = $isSelfApproval ? ' [Super Admin self-approval override]' : '';
                    AuditLog::log(
                        $actor,
                        'purchase_order.approved',
                        'PurchaseOrder',
                        $po->id,
                        "Approved Purchase Order {$po->po_number} for fulfillment (Approved by {$actor->name}).{$overrideNote}"
                    );

                    return response()->json([
                        'message' => "Purchase Order {$po->po_number} approved.",
                        'purchase_order' => $po->fresh(['vendor', 'items', 'approvedByUser']),
                    ]);
                });
            },
            $request->user()?->id
        );
    }

    public function shortClose(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.approve');

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);
        $scopedKey = $this->resolveIdempotencyKey($request, "po_short_close:{$id}");

        return IdempotencyService::run(
            $scopedKey,
            ['po_id' => $id, 'reason' => $validated['reason']],
            function () use ($request, $id, $validated) {
                return DB::transaction(function () use ($request, $id, $validated) {
                    $po = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();

                    if ($po->status !== 'partially_received') {
                        return response()->json([
                            'message' => "Only partially_received Purchase Orders can be short-closed. Current status: {$po->status}.",
                        ], 422);
                    }

                    $po->update([
                        'status' => 'short_closed',
                        'short_closed_at' => now(),
                        'short_closed_by_user_id' => $request->user()->id,
                        'short_close_reason' => $validated['reason'],
                    ]);

                    AuditLog::log(
                        $request->user(),
                        'purchase_order.short_closed',
                        'PurchaseOrder',
                        $po->id,
                        "Short-closed partially received Purchase Order {$po->po_number}. Reason: {$validated['reason']}"
                    );

                    return response()->json([
                        'message' => "Purchase Order {$po->po_number} short-closed successfully.",
                        'purchase_order' => $po->fresh(['vendor', 'items', 'shortClosedByUser']),
                    ]);
                });
            },
            $request->user()?->id
        );
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'purchase_orders.create', 'purchase_orders.approve');

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);
        $scopedKey = $this->resolveIdempotencyKey($request, "po_cancel:{$id}");

        return IdempotencyService::run(
            $scopedKey,
            ['po_id' => $id, 'reason' => $validated['reason']],
            function () use ($request, $id, $validated) {
                return DB::transaction(function () use ($request, $id, $validated) {
                    $po = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();
                    $actor = $request->user();

                    if ($po->status !== 'draft'
                        && !$actor->isSuperAdmin()
                        && !$actor->isAdmin()
                        && !$actor->hasPermission('purchase_orders.approve')
                    ) {
                        return response()->json([
                            'message' => 'Unauthorized: cancelling submitted or approved Purchase Orders requires approval permission.',
                        ], 403);
                    }

                    if (!in_array($po->status, ['draft', 'submitted', 'approved'], true)) {
                        return response()->json([
                            'message' => "Cannot cancel a PO in status '{$po->status}'. Use short-close for partially received POs.",
                        ], 422);
                    }

                    if ($po->goodsReceipts()->where('status', 'posted')->exists()) {
                        return response()->json([
                            'message' => "Cannot cancel Purchase Order {$po->po_number} while posted Goods Receipts exist. Reverse unbilled receipts or use short-close.",
                        ], 422);
                    }

                    $po->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'cancellation_reason' => $validated['reason'],
                    ]);

                    AuditLog::log(
                        $actor,
                        'purchase_order.cancelled',
                        'PurchaseOrder',
                        $po->id,
                        "Cancelled Purchase Order {$po->po_number}. Reason: {$validated['reason']}"
                    );

                    return response()->json([
                        'message' => "Purchase Order {$po->po_number} cancelled.",
                        'purchase_order' => $po->fresh(['vendor', 'items']),
                    ]);
                });
            },
            $request->user()?->id
        );
    }

    private function validatePoPayload(Request $request): array
    {
        return $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'order_date' => 'required|date',
            'expected_delivery_date' => 'nullable|date|after_or_equal:order_date',
            'shipping_cost' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'other_costs' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.quantity_ordered' => 'required|integer|min:1',
        ]);
    }

    private function buildItemsAndTotals(array $validated): array
    {
        $subtotal = 0.00;
        $itemsData = [];

        foreach ($validated['items'] as $itemInput) {
            $product = Product::findOrFail($itemInput['product_id']);
            $variant = !empty($itemInput['variant_id']) ? ProductVariant::find($itemInput['variant_id']) : null;

            if ($variant && (int) $variant->product_id !== (int) $product->id) {
                throw ValidationException::withMessages([
                    'items' => ["Selected variant does not belong to product '{$product->name}'."],
                ]);
            }

            $unitCost = round((float) $itemInput['unit_cost'], 2);
            $qty = (int) $itemInput['quantity_ordered'];
            $itemSubtotal = round($unitCost * $qty, 2);
            $subtotal = round($subtotal + $itemSubtotal, 2);

            $itemsData[] = [
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'product_name' => $product->name . ($variant ? " ({$variant->name})" : ""),
                'sku' => $variant?->sku ?: $product->sku,
                'unit_cost' => $unitCost,
                'quantity_ordered' => $qty,
                'quantity_received' => 0,
                'quantity_damaged' => 0,
                'quantity_rejected' => 0,
                'subtotal' => $itemSubtotal,
            ];
        }

        $shipping = round((float) ($validated['shipping_cost'] ?? 0), 2);
        $tax = round((float) ($validated['tax_amount'] ?? 0), 2);
        $other = round((float) ($validated['other_costs'] ?? 0), 2);

        return [
            'items' => $itemsData,
            'subtotal' => $subtotal,
            'shipping_cost' => $shipping,
            'tax_amount' => $tax,
            'other_costs' => $other,
            'total_amount' => round($subtotal + $shipping + $tax + $other, 2),
        ];
    }

    private function resolveIdempotencyKey(Request $request, string $scope): ?string
    {
        $raw = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        return !empty($raw) ? "{$scope}:" . trim((string) $raw) : null;
    }
}
