<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\RefundAdjustment;
use App\Services\IdempotencyService;
use App\Services\RefundAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class AdminRefundAdjustmentController extends Controller
{
    public function __construct(private RefundAdjustmentService $adjustmentService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'returns.view', 'accounting.view', 'finance.reports_view');

        $query = RefundAdjustment::with([
            'order:id,order_number,customer_name',
            'salesInvoice:id,invoice_number',
            'orderReturn:id,return_number',
            'journalEntry:id,entry_number,is_reversed',
            'createdBy:id,name',
            'issuedBy:id,name',
        ])->orderByDesc('created_at');

        if ($request->filled('order_id')) {
            $query->where('order_id', (int) $request->order_id);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        if ($request->filled('category') && $request->category !== 'all') {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $s = trim((string) $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('adjustment_number', 'like', "{$s}%")
                    ->orWhere('order_number_snapshot', 'like', "{$s}%")
                    ->orWhere('invoice_number_snapshot', 'like', "{$s}%")
                    ->orWhere('reason', 'like', "%{$s}%");
            });
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->paginate(min(50, max(1, (int) ($request->per_page ?? 20)))),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'returns.view', 'accounting.view', 'finance.reports_view');

        $query = RefundAdjustment::with([
            'items',
            'order.salesInvoice',
            'orderReturn',
            'orderPayment',
            'storeCreditTransaction',
            'journalEntry.lines.account',
            'reversalJournalEntry.lines.account',
            'customer:id,name,email,phone',
            'createdBy:id,name',
            'approvedBy:id,name',
            'issuedBy:id,name',
            'reversedBy:id,name',
        ]);

        $adjustment = ctype_digit($id)
            ? $query->findOrFail((int) $id)
            : $query->where('adjustment_number', $id)->firstOrFail();

        return response()->json([
            'status' => 'success',
            'data' => $adjustment,
        ]);
    }

    public function eligibility(Request $request, int $orderId): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage', 'returns.view', 'returns.manage', 'accounting.view', 'accounting.manage');

        $order = Order::with('salesInvoice')->findOrFail($orderId);

        return response()->json([
            'status' => 'success',
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'invoice_number' => $order->salesInvoice?->invoice_number,
            'eligibility' => $this->adjustmentService->calculateEligibility($order),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage', 'returns.manage', 'accounting.manage');

        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'order_return_id' => 'nullable|exists:order_returns,id',
            'category' => 'required|in:return_refund,direct_refund,price_adjustment,shipping_adjustment,store_credit_conversion,receivable_adjustment',
            'settlement_channel' => 'required|in:cash,bank_transfer,bkash,nagad,rocket,store_credit,receivable_credit',
            'adjustment_amount' => 'required|numeric|min:0.01',
            'reason' => 'required|string|min:3|max:255',
            'internal_notes' => 'nullable|string|max:1000',
            'restock' => 'nullable|boolean',
            'submit_for_approval' => 'nullable|boolean',
            'issue_immediately' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.order_item_id' => 'nullable|exists:order_items,id',
            'items.*.order_return_item_id' => 'nullable|exists:order_return_items,id',
            'items.*.product_name_snapshot' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|integer|min:0',
            'items.*.amount' => 'required_with:items|numeric|min:0.01',
            'items.*.memo' => 'nullable|string|max:255',
        ]);

        if (!empty($validated['issue_immediately'])) {
            if ($validated['settlement_channel'] === 'receivable_credit') {
                $this->checkPermission($request, 'accounting.manage');
            } else {
                $this->checkPermission($request, 'accounting.manage', 'finance.manage');
            }
        }

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('adjcreate:' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            collect($validated)->except(['idempotency_key'])->all(),
            function () use ($request, $validated) {
                try {
                    $order = Order::findOrFail($validated['order_id']);
                    if (!empty($validated['issue_immediately'])) {
                        $adjustment = $this->adjustmentService->createAndIssue(
                            $order,
                            $validated,
                            $request->user(),
                            ['perform_restock' => !empty($validated['restock'])]
                        );
                    } else {
                        $adjustment = $this->adjustmentService->createDraft($order, $validated, $request->user());
                    }

                    return response()->json([
                        'status' => 'success',
                        'message' => "Adjustment {$adjustment->adjustment_number} ({$adjustment->status}) saved.",
                        'data' => $adjustment,
                    ], 201);
                } catch (InvalidArgumentException|LogicException $e) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $e->getMessage(),
                    ], 422);
                }
            },
            $request->user()?->id
        );
    }

    public function issue(Request $request, int $id): JsonResponse
    {
        $adjustment = RefundAdjustment::findOrFail($id);
        if ($adjustment->settlement_channel === 'receivable_credit') {
            $this->checkPermission($request, 'accounting.manage');
        } else {
            $this->checkPermission($request, 'accounting.manage', 'finance.manage');
        }

        $validated = $request->validate([
            'restock' => 'nullable|boolean',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('adjissue:' . $id . ':' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            array_merge($validated, ['adjustment_id' => $id]),
            function () use ($request, $adjustment, $validated) {
                try {
                    $issued = $this->adjustmentService->issue(
                        $adjustment,
                        $request->user(),
                        ['perform_restock' => !empty($validated['restock']) || $adjustment->inventory_restocked]
                    );

                    return response()->json([
                        'status' => 'success',
                        'message' => "Adjustment {$issued->adjustment_number} issued and posted to General Ledger.",
                        'data' => $issued,
                    ]);
                } catch (InvalidArgumentException|LogicException $e) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $e->getMessage(),
                    ], 422);
                }
            },
            $request->user()?->id
        );
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $adjustment = RefundAdjustment::findOrFail($id);
        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('adjreverse:' . $id . ':' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            array_merge($validated, ['adjustment_id' => $id]),
            function () use ($request, $adjustment, $validated) {
                try {
                    $reversed = $this->adjustmentService->reverse($adjustment, $validated['reason'], $request->user());

                    return response()->json([
                        'status' => 'success',
                        'message' => "Adjustment {$reversed->adjustment_number} reversed cleanly.",
                        'data' => $reversed,
                    ]);
                } catch (InvalidArgumentException|LogicException $e) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $e->getMessage(),
                    ], 422);
                }
            },
            $request->user()?->id
        );
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage', 'returns.manage', 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $adjustment = RefundAdjustment::findOrFail($id);

        try {
            $cancelled = $this->adjustmentService->cancelDraft($adjustment, $validated['reason'] ?? 'Cancelled before issuance', $request->user());

            return response()->json([
                'status' => 'success',
                'message' => "Draft adjustment {$cancelled->adjustment_number} cancelled.",
                'data' => $cancelled,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
