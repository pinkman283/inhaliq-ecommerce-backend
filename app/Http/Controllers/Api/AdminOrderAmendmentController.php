<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\IdempotencyService;
use App\Services\OrderAmendmentService;
use App\Services\RefundAdjustmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AdminOrderAmendmentController extends Controller
{
    public function __construct(
        private OrderAmendmentService $amendmentService,
        private RefundAdjustmentService $refundAdjustmentService
    ) {
    }

    /**
     * List amendment history, eligibility, active/void invoice revisions, and financial summary for an order.
     */
    public function index(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $order = $this->findOrder($id)->load([
            'amendments.actor:id,name',
            'amendments.previousInvoice:id,invoice_number,revision_number,status,total_amount,issued_at',
            'amendments.newInvoice:id,invoice_number,revision_number,status,total_amount,issued_at',
            'salesInvoices:id,order_id,invoice_number,status,revision_number,previous_invoice_id,superseded_by_invoice_id,subtotal,discount_amount,promo_discount_amount,manual_discount_amount,additional_charges_total,shipping_amount,tax_amount,total_amount,pricing_breakdown,payment_status_snapshot,issued_at,cancelled_at,void_reason',
            'items.product',
            'items.variant',
            'shipments',
            'returns',
            'adjustments',
            'payments',
        ]);

        $canViewDiagnostics = $this->canViewFinancialDiagnostics($request->user());
        $eligibility = $this->amendmentService->assertEligible($order, throwOnBlock: false);
        $pricingPolicy = $this->amendmentService->getPricingPolicy($request->user(), $order);

        $amendments = $order->amendments->map(function ($amd) use ($canViewDiagnostics) {
            return $this->formatAmendment($amd, $canViewDiagnostics);
        })->values();

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'order_status' => $order->order_status,
            'payment_status' => $order->payment_status,
            'eligibility' => $eligibility,
            'pricing_policy' => $pricingPolicy,
            'financial_summary' => $this->refundAdjustmentService->buildOrderFinancialSummary($order),
            'amendments' => $amendments,
            'invoice_revisions' => $order->salesInvoices->values(),
        ]);
    }

    /**
     * Read-only amendment simulation endpoint (zero DB mutations).
     */
    public function preview(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate($this->amendmentRules(requireReason: false));
        $order = $this->findOrder($id);

        try {
            $preview = $this->amendmentService->preview($order, $validated, $request->user());
            if (!$this->canViewFinancialDiagnostics($request->user())) {
                unset($preview['after']['projected_cogs_amount'], $preview['deltas']['cogs_delta']);
                foreach ($preview['item_diffs'] as &$diff) {
                    unset($diff['cogs_delta']);
                }
            }

            return response()->json($preview);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException | LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Atomically commit an order amendment.
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate($this->amendmentRules(requireReason: true));
        $order = $this->findOrder($id);

        $rawKey = $request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? null);
        $cleanRawKey = !empty($rawKey) ? trim((string) $rawKey) : null;
        $scopedHttpKey = $cleanRawKey !== null ? ('orderamend:' . $order->id . ':' . $cleanRawKey) : null;

        $payload = array_merge(
            collect($validated)->except(['idempotency_key'])->all(),
            ['order_id' => $order->id]
        );

        return IdempotencyService::run(
            $scopedHttpKey,
            $payload,
            function () use ($request, $order, $validated, $cleanRawKey) {
                if ($cleanRawKey !== null) {
                    $validated['idempotency_key'] = $cleanRawKey;
                }

                try {
                    $result = $this->amendmentService->commit($order, $validated, $request->user());
                    $canViewDiagnostics = $this->canViewFinancialDiagnostics($request->user());
                    $status = !empty($result['idempotent_replay']) ? 200 : 201;

                    return response()->json([
                        'message' => !empty($result['idempotent_replay'])
                            ? "Order edit {$result['amendment']->amendment_number} replayed idempotently."
                            : "Order #{$result['order']->order_number} updated ({$result['amendment']->amendment_number}).",
                        'idempotent_replay' => (bool) ($result['idempotent_replay'] ?? false),
                        'amendment' => $this->formatAmendment($result['amendment'], $canViewDiagnostics),
                        'previous_invoice' => $result['previous_invoice'],
                        'current_invoice' => $result['current_invoice'],
                        'financial_summary' => $this->refundAdjustmentService->buildOrderFinancialSummary($result['order']),
                        'order' => $result['order'],
                    ], $status);
                } catch (AuthorizationException $e) {
                    return response()->json(['message' => $e->getMessage()], 403);
                } catch (ConflictHttpException $e) {
                    return response()->json(['message' => $e->getMessage()], 409);
                } catch (InvalidArgumentException | LogicException | RuntimeException $e) {
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            },
            $request->user()?->id
        );
    }

    /**
     * Record a supplemental collection on an amended order up to its remaining receivable balance.
     */
    public function collectSupplementalPayment(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|string|in:cash,cash_on_delivery,bkash,nagad,rocket,upay,mfs,bank,bank_transfer,card,sslcommerz',
            'transaction_id' => 'nullable|string|max:120',
            'reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        $order = $this->findOrder($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: ($validated['idempotency_key'] ?? null);
        $scopedKey = !empty($rawKey) ? ('orderamendpay:' . $order->id . ':' . trim((string) $rawKey)) : null;

        return IdempotencyService::run(
            $scopedKey,
            array_merge(collect($validated)->except(['idempotency_key'])->all(), ['order_id' => $order->id]),
            function () use ($request, $order, $validated) {
                try {
                    $res = $this->amendmentService->collectSupplementalPayment($order, $validated, $request->user());

                    return response()->json([
                        'message' => "Supplemental payment of ৳" . number_format((float) $res['payment']->amount, 2) . " recorded for Order #{$res['order']->order_number}.",
                        'payment' => $res['payment'],
                        'financial_summary' => $this->refundAdjustmentService->buildOrderFinancialSummary($res['order']),
                        'order' => $res['order'],
                    ], 201);
                } catch (InvalidArgumentException | LogicException $e) {
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            },
            $request->user()?->id
        );
    }

    private function findOrder(string $id): Order
    {
        return ctype_digit($id)
            ? Order::findOrFail((int) $id)
            : Order::where('order_number', $id)->firstOrFail();
    }

    private function amendmentRules(bool $requireReason): array
    {
        return [
            'reason' => $requireReason ? 'required|string|min:3|max:500' : 'nullable|string|max:500',
            'internal_notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.price_override_reason' => 'nullable|string|max:500',
            'items.*.manual_discount_type' => 'nullable|in:none,percentage,fixed',
            'items.*.manual_discount_value' => 'nullable|numeric|min:0',
            'items.*.manual_discount_reason' => 'nullable|string|max:500',
            'price_override_reason' => 'nullable|string|max:500',
            'order_manual_discount' => 'nullable|array',
            'order_manual_discount.type' => 'required_with:order_manual_discount|in:percentage,fixed',
            'order_manual_discount.value' => 'required_with:order_manual_discount|numeric|gt:0',
            'order_manual_discount.reason' => 'required_with:order_manual_discount|string|min:3|max:500',
            'additional_charges' => 'nullable|array',
            'additional_charges.*.name' => 'required|string|min:2|max:120',
            'additional_charges.*.charge_type' => 'nullable|in:other_income,shipping_surcharge,service_addon',
            'additional_charges.*.type' => 'required|in:percentage,fixed',
            'additional_charges.*.value' => 'required|numeric|gt:0',
            'additional_charges.*.calculation_basis' => 'nullable|in:subtotal,after_discounts,fixed_order',
            'additional_charges.*.is_taxable' => 'nullable|boolean',
            'additional_charges.*.reason' => 'required|string|min:3|max:500',
            'repricing_mode' => 'nullable|in:preserve_discount,proportional,recalculate_promotions,clear_discount',
            'shipping_mode' => 'nullable|in:preserve,recalculate,override',
            'shipping_amount' => 'nullable|numeric|min:0',
            'overpayment_handling' => 'nullable|in:store_credit,cash_refund,keep_advance',
            'refund_channel' => 'nullable|in:cash,bkash,nagad,rocket,upay,mfs,bank,bank_transfer,card',
            'supplemental_payment' => 'nullable|array',
            'supplemental_payment.amount' => 'required_with:supplemental_payment|numeric|min:0.01',
            'supplemental_payment.payment_method' => 'nullable|string|in:cash,cash_on_delivery,bkash,nagad,rocket,upay,mfs,bank,bank_transfer,card,sslcommerz',
            'supplemental_payment.transaction_id' => 'nullable|string|max:120',
            'supplemental_payment.reference' => 'nullable|string|max:120',
            'idempotency_key' => 'nullable|string|max:120',
        ];
    }

    private function canViewFinancialDiagnostics(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->isAdmin()
            || $user->hasPermission('finance.reports_view')
            || $user->hasPermission('finance.drilldown')
            || $user->hasPermission('accounting.view')
            || $user->hasPermission('accounting.manage');
    }

    private function formatAmendment($amd, bool $canViewDiagnostics): array
    {
        $data = $amd->toArray();
        if (!$canViewDiagnostics) {
            unset($data['cogs_delta']);
            if (isset($data['before_snapshot']['cogs_amount'])) {
                unset($data['before_snapshot']['cogs_amount']);
            }
            if (isset($data['after_snapshot']['cogs_amount'], $data['after_snapshot']['projected_cogs_amount'])) {
                unset($data['after_snapshot']['cogs_amount'], $data['after_snapshot']['projected_cogs_amount']);
            }
            if (!empty($data['item_diffs']) && is_array($data['item_diffs'])) {
                foreach ($data['item_diffs'] as &$diff) {
                    unset($diff['cogs_delta']);
                }
            }
        }

        return $data;
    }
}
