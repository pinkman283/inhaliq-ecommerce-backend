<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceiptItem;
use App\Models\SupplierInvoice;
use App\Services\IdempotencyService;
use App\Services\SupplierInvoiceService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminSupplierInvoiceController extends Controller
{
    public function __construct(private SupplierInvoiceService $invoiceService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.view', 'supplier_invoices.manage', 'accounting.view', 'accounting.manage');

        $query = SupplierInvoice::with(['vendor', 'purchaseOrder', 'createdByUser', 'postedByUser'])
            ->withCount('items')
            ->latest('invoice_date')
            ->latest('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('vendor_invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'like', "%{$search}%"))
                    ->orWhereHas('vendor', function ($vq) use ($search) {
                        $vq->where('name', 'like', "%{$search}%")
                            ->orWhere('company_name', 'like', "%{$search}%")
                            ->orWhere('vendor_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->input('vendor_id'));
        }

        $perPage = min(50, max(1, (int) $request->input('per_page', 20)));
        $invoices = $query->paginate($perPage);

        $postedStatuses = ['posted', 'partially_paid', 'paid'];
        $totalBilled = (float) SupplierInvoice::whereIn('status', $postedStatuses)->sum('total_amount');
        $totalPaid = (float) SupplierInvoice::whereIn('status', $postedStatuses)->sum('paid_amount');
        $totalCredited = (float) SupplierInvoice::whereIn('status', $postedStatuses)->sum('credited_amount');
        $openApBalance = max(0.00, round($totalBilled - $totalPaid - $totalCredited, 2));
        $pendingApprovalCount = SupplierInvoice::where('status', 'pending_approval')->count();

        $remainingGrni = (float) GoodsReceiptItem::whereHas('goodsReceipt', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('COALESCE(SUM(GREATEST(0, CAST(quantity_received AS SIGNED) - CAST(quantity_returned AS SIGNED) - CAST(quantity_billed AS SIGNED)) * unit_cost), 0) as rem')
            ->value('rem');

        return response()->json([
            'supplier_invoices' => $invoices,
            'stats' => [
                'total_bills' => SupplierInvoice::count(),
                'posted_count' => SupplierInvoice::whereIn('status', $postedStatuses)->count(),
                'pending_approval_count' => $pendingApprovalCount,
                'total_billed_amount' => round($totalBilled, 2),
                'open_ap_balance' => $openApBalance,
                'remaining_grni_balance' => round($remainingGrni, 2),
            ],
        ]);
    }

    public function eligibleGrns(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.view', 'supplier_invoices.manage', 'accounting.view', 'accounting.manage');

        $query = GoodsReceiptItem::with(['goodsReceipt', 'purchaseOrderItem.purchaseOrder', 'product', 'variant'])
            ->whereHas('goodsReceipt', function ($q) use ($request) {
                $q->where('status', 'posted');
                if ($request->filled('vendor_id')) {
                    $q->where('vendor_id', (int) $request->input('vendor_id'));
                }
                if ($request->filled('purchase_order_id')) {
                    $q->where('purchase_order_id', (int) $request->input('purchase_order_id'));
                }
            })
            ->whereRaw('(CAST(quantity_received AS SIGNED) - CAST(quantity_returned AS SIGNED) - CAST(quantity_billed AS SIGNED)) > 0')
            ->orderByDesc('id');

        $items = $query->get()->map(function (GoodsReceiptItem $item) {
            return [
                'goods_receipt_item_id' => $item->id,
                'goods_receipt_id' => $item->goods_receipt_id,
                'receipt_number' => $item->goodsReceipt?->receipt_number,
                'received_date' => $item->goodsReceipt?->received_date?->toDateString(),
                'vendor_id' => $item->goodsReceipt?->vendor_id,
                'purchase_order_id' => $item->goodsReceipt?->purchase_order_id,
                'po_number' => $item->purchaseOrderItem?->purchaseOrder?->po_number,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'product_id' => $item->product_id,
                'variant_id' => $item->variant_id,
                'product_name' => $item->purchaseOrderItem?->product_name ?: $item->product?->name,
                'sku' => $item->purchaseOrderItem?->sku ?: ($item->variant?->sku ?: $item->product?->sku),
                'quantity_received' => (int) $item->quantity_received,
                'quantity_billed' => (int) $item->quantity_billed,
                'quantity_returned' => (int) $item->quantity_returned,
                'remaining_billable_quantity' => $item->remaining_billable_quantity,
                'grn_unit_cost' => (float) $item->unit_cost,
                'po_unit_cost' => (float) ($item->purchaseOrderItem?->unit_cost ?? $item->unit_cost),
            ];
        })->values();

        $expenseAccounts = ChartOfAccount::whereIn('account_type', ['expense', 'cogs'])
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'account_name', 'account_type']);

        return response()->json([
            'eligible_grn_items' => $items,
            'expense_accounts' => $expenseAccounts,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.view', 'supplier_invoices.manage', 'accounting.view', 'accounting.manage');

        $bill = SupplierInvoice::with([
            'vendor',
            'purchaseOrder',
            'items.goodsReceipt',
            'items.purchaseOrder',
            'items.purchaseOrderItem',
            'items.goodsReceiptItem',
            'items.product.primaryImage',
            'items.variant',
            'items.expenseAccount',
            'paymentAllocations.payment.bankAccount',
            'paymentAllocations.journalEntry',
            'paymentAllocations.reversalJournalEntry',
            'purchaseReturns.journalEntry',
            'supplierAdjustments.journalEntry',
            'journalEntry.lines.account',
            'reversalJournalEntry.lines.account',
            'createdByUser',
            'approvedByUser',
            'postedByUser',
            'reversedByUser',
            'cancelledByUser',
        ])->findOrFail($id);

        $auditLogs = AuditLog::where('entity_type', 'SupplierInvoice')
            ->where('entity_id', $bill->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'supplier_invoice' => $bill,
            'audit_logs' => $auditLogs,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.manage', 'accounting.manage');

        $validated = $this->validateBillPayload($request);
        $autoPost = (bool) $request->boolean('auto_post', false);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'bill_create:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                array_merge($validated, ['auto_post' => $autoPost]),
                function () use ($request, $validated, $autoPost) {
                    $bill = $this->invoiceService->createDraft($validated, $request->user(), $autoPost);
                    return response()->json([
                        'message' => "Supplier Invoice {$bill->invoice_number} created ({$bill->status}).",
                        'supplier_invoice' => $bill,
                    ], 201);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json([
                'message' => "Duplicate vendor invoice number '{$validated['vendor_invoice_number']}' already exists for this vendor.",
            ], 422);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.manage', 'accounting.manage');

        $bill = SupplierInvoice::findOrFail($id);
        $validated = $this->validateBillPayload($request);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? "bill_update:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $bill, $validated) {
                    $updated = $this->invoiceService->updateDraft($bill, $validated, $request->user());
                    return response()->json([
                        'message' => "Supplier Invoice {$updated->invoice_number} updated.",
                        'supplier_invoice' => $updated,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json([
                'message' => "Duplicate vendor invoice number '{$validated['vendor_invoice_number']}' already exists for this vendor.",
            ], 422);
        }
    }

    public function approveVariance(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.approve_variance', 'accounting.manage');

        $bill = SupplierInvoice::findOrFail($id);
        $validated = $request->validate(['notes' => 'nullable|string|max:500']);

        try {
            $approved = $this->invoiceService->approveVariance($bill, $request->user(), $validated['notes'] ?? null);
            return response()->json([
                'message' => "Variance approved for Supplier Invoice {$approved->invoice_number}.",
                'supplier_invoice' => $approved,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function post(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.manage', 'accounting.manage');

        $bill = SupplierInvoice::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? "bill_post:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['bill_id' => $id, 'action' => 'post'],
                function () use ($request, $bill) {
                    $posted = $this->invoiceService->post($bill, $request->user());
                    return response()->json([
                        'message' => "Supplier Invoice {$posted->invoice_number} posted to General Ledger.",
                        'supplier_invoice' => $posted,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.manage', 'accounting.manage');

        $bill = SupplierInvoice::findOrFail($id);
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        try {
            $cancelled = $this->invoiceService->cancel($bill, $request->user(), $validated['reason']);
            return response()->json([
                'message' => "Supplier Invoice {$cancelled->invoice_number} cancelled.",
                'supplier_invoice' => $cancelled,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_invoices.manage', 'accounting.manage');

        $bill = SupplierInvoice::findOrFail($id);
        $validated = $request->validate(['reason' => 'required|string|max:500']);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? "bill_rev:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['bill_id' => $id, 'reason' => $validated['reason']],
                function () use ($request, $bill, $validated) {
                    $reversed = $this->invoiceService->reverse($bill, $request->user(), $validated['reason']);
                    return response()->json([
                        'message' => "Supplier Invoice {$reversed->invoice_number} reversed cleanly.",
                        'supplier_invoice' => $reversed,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function validateBillPayload(Request $request): array
    {
        return $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'vendor_invoice_number' => 'required|string|max:100',
            'bill_type' => 'nullable|in:grn_matched,freight_only,direct_service',
            'invoice_date' => 'required|date',
            'due_date' => 'nullable|date|after_or_equal:invoice_date',
            'received_date' => 'nullable|date',
            'shipping_amount' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
            'items' => 'nullable|array',
            'items.*.goods_receipt_item_id' => 'nullable|integer|exists:goods_receipt_items,id',
            'items.*.expense_coa_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_cost' => 'required|numeric|min:0',
        ]);
    }
}
