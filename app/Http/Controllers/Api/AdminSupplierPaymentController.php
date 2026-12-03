<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Services\IdempotencyService;
use App\Services\SupplierPaymentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class AdminSupplierPaymentController extends Controller
{
    public function __construct(private SupplierPaymentService $paymentService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'supplier_invoices.view', 'vendors.view');

        $query = SupplierPayment::with([
            'vendor',
            'purchaseOrder',
            'bankAccount.chartOfAccount',
            'allocations.supplierInvoice',
            'journalEntry',
            'createdByUser',
        ])->orderByDesc('payment_date')->orderByDesc('id');

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->input('vendor_id'));
        }

        if ($request->filled('payment_type') && in_array($request->input('payment_type'), ['bill_settlement', 'advance'], true)) {
            $query->where('payment_type', $request->input('payment_type'));
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'like', "%{$search}%"))
                    ->orWhereHas('allocations.supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$search}%")->orWhere('vendor_invoice_number', 'like', "%{$search}%"))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', "%{$search}%")->orWhere('company_name', 'like', "%{$search}%")->orWhere('vendor_code', 'like', "%{$search}%"));
            });
        }

        $perPage = min(100, max(5, (int) $request->input('per_page', 20)));
        $payments = $query->paginate($perPage);

        $postedCashSettled = (float) SupplierPayment::where('payment_type', 'bill_settlement')
            ->where('status', 'posted')
            ->sum('amount');
        $postedAdvances = SupplierPayment::where('payment_type', 'advance')
            ->where('status', 'posted')
            ->get();
        $totalAdvancesPaid = round((float) $postedAdvances->sum('amount'), 2);
        $unappliedAdvances = round((float) $postedAdvances->sum('unapplied_amount'), 2);

        return response()->json([
            'supplier_payments' => $payments,
            'stats' => [
                'total_vouchers' => SupplierPayment::count(),
                'posted_cash_settled' => round($postedCashSettled, 2),
                'total_advances_paid' => $totalAdvancesPaid,
                'unapplied_advances_balance' => $unappliedAdvances,
                'pending_approval_count' => SupplierPayment::where('status', 'pending_approval')->count(),
            ],
        ]);
    }

    public function eligibleBills(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'supplier_invoices.view');

        $billsQuery = SupplierInvoice::with(['vendor', 'purchaseOrder'])
            ->whereIn('status', ['posted', 'partially_paid'])
            ->orderBy('due_date')
            ->orderBy('id');

        if ($request->filled('vendor_id')) {
            $billsQuery->where('vendor_id', (int) $request->input('vendor_id'));
        }

        $openBills = $billsQuery->get()
            ->filter(fn (SupplierInvoice $b) => $b->due_amount > 0)
            ->values();

        $advancesQuery = SupplierPayment::with(['vendor', 'purchaseOrder', 'bankAccount'])
            ->where('payment_type', 'advance')
            ->where('status', 'posted')
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        if ($request->filled('vendor_id')) {
            $advancesQuery->where('vendor_id', (int) $request->input('vendor_id'));
        }

        $openAdvances = $advancesQuery->get()
            ->filter(fn (SupplierPayment $a) => $a->unapplied_amount > 0)
            ->values();

        $poQuery = PurchaseOrder::with('vendor')
            ->whereIn('status', ['approved', 'partially_received'])
            ->orderByDesc('id');
        if ($request->filled('vendor_id')) {
            $poQuery->where('vendor_id', (int) $request->input('vendor_id'));
        }

        $bankAccounts = BankAccount::with('chartOfAccount')
            ->where('is_active', true)
            ->orderBy('account_name')
            ->get();

        return response()->json([
            'open_bills' => $openBills,
            'open_advances' => $openAdvances,
            'eligible_purchase_orders' => $poQuery->get(['id', 'po_number', 'vendor_id', 'total_amount', 'status']),
            'bank_accounts' => $bankAccounts,
            'approval_threshold' => (float) Setting::get('p2p_payment_approval_threshold', 0.0),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'supplier_invoices.view', 'vendors.view');

        $payment = SupplierPayment::with([
            'vendor',
            'purchaseOrder',
            'bankAccount.chartOfAccount',
            'allocations.supplierInvoice.purchaseOrder',
            'allocations.journalEntry.lines.account',
            'allocations.reversalJournalEntry.lines.account',
            'allocations.createdByUser',
            'allocations.reversedByUser',
            'journalEntry.lines.account',
            'reversalJournalEntry.lines.account',
            'createdByUser',
            'approvedByUser',
            'postedByUser',
            'reversedByUser',
            'cancelledByUser',
        ])->findOrFail($id);

        $allocIds = $payment->allocations->pluck('id')->all();
        $auditLogs = AuditLog::where(function ($q) use ($payment, $allocIds) {
            $q->where(function ($sub) use ($payment) {
                $sub->where('entity_type', 'SupplierPayment')->where('entity_id', $payment->id);
            });
            if (!empty($allocIds)) {
                $q->orWhere(function ($sub) use ($allocIds) {
                    $sub->where('entity_type', 'SupplierPaymentAllocation')->whereIn('entity_id', $allocIds);
                });
            }
        })->orderByDesc('id')->get();

        return response()->json([
            'supplier_payment' => $payment,
            'audit_logs' => $auditLogs,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $this->validatePaymentPayload($request);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'suppay:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $validated) {
                    $payment = $this->paymentService->create($validated, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "{$payment->payment_number} saved ({$payment->status}).",
                        'supplier_payment' => $payment,
                        'payment' => $payment,
                    ], 201);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json([
                'message' => 'Duplicate supplier payment reference number detected for this vendor.',
            ], 422);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $payment = SupplierPayment::findOrFail($id);
        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'payment_method' => 'sometimes|string|max:50',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'payment_date' => 'sometimes|date',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'allocations' => 'sometimes|array|min:1',
            'allocations.*.supplier_invoice_id' => 'required|exists:supplier_invoices,id',
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        try {
            $updated = $this->paymentService->updateDraft($payment, $validated, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Draft {$updated->payment_number} updated.",
                'supplier_payment' => $updated,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json([
                'message' => 'Duplicate supplier payment reference number detected for this vendor.',
            ], 422);
        }
    }

    public function submitForApproval(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $payment = SupplierPayment::findOrFail($id);
        try {
            $submitted = $this->paymentService->submitForApproval($payment, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Payment {$submitted->payment_number} submitted for approval.",
                'supplier_payment' => $submitted,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $payment = SupplierPayment::findOrFail($id);
        $autoPost = (bool) $request->boolean('auto_post', true);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'suppay_approve:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['payment_id' => $id, 'auto_post' => $autoPost],
                function () use ($payment, $request, $autoPost) {
                    $approved = $this->paymentService->approve($payment, $request->user(), $autoPost);
                    return response()->json([
                        'success' => true,
                        'message' => "Payment {$approved->payment_number} approved ({$approved->status}).",
                        'supplier_payment' => $approved,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function post(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $payment = SupplierPayment::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'suppay_post:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['payment_id' => $id],
                function () use ($payment, $request) {
                    $posted = $this->paymentService->post($payment, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Payment {$posted->payment_number} posted to General Ledger.",
                        'supplier_payment' => $posted,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function applyAdvance(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'allocation_date' => 'nullable|date',
            'allocations' => 'required|array|min:1',
            'allocations.*.supplier_invoice_id' => 'required|exists:supplier_invoices,id',
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        $advance = SupplierPayment::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'spalloc:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                array_merge(['advance_id' => $id], $validated),
                function () use ($advance, $validated, $request) {
                    $res = $this->paymentService->applyAdvance(
                        $advance,
                        $validated['allocations'],
                        $validated['allocation_date'] ?? null,
                        $request->user()
                    );

                    return response()->json([
                        'success' => true,
                        'message' => "Advance {$advance->payment_number} applied cleanly.",
                        'supplier_payment' => $res['advance'],
                        'allocations' => $res['allocations'],
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function detachDraftAllocation(Request $request, int $id, int $allocationId): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $payment = SupplierPayment::findOrFail($id);
        $allocation = SupplierPaymentAllocation::findOrFail($allocationId);

        try {
            $updated = $this->paymentService->detachDraftAllocation($payment, $allocation, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Detached draft allocation.",
                'supplier_payment' => $updated,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function unallocate(Request $request, int $allocationId): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $allocation = SupplierPaymentAllocation::findOrFail($allocationId);
        try {
            $reversed = $this->paymentService->unallocate($allocation, $validated['reason'], $request->user());
            return response()->json([
                'success' => true,
                'message' => "Allocation {$reversed->allocation_number} reversed cleanly.",
                'allocation' => $reversed,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $payment = SupplierPayment::findOrFail($id);
        try {
            $cancelled = $this->paymentService->cancel($payment, $validated['reason'], $request->user());
            return response()->json([
                'success' => true,
                'message' => "Payment {$cancelled->payment_number} cancelled.",
                'supplier_payment' => $cancelled,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        $payment = SupplierPayment::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'suppay_rev:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['payment_id' => $id, 'reason' => $validated['reason']],
                function () use ($payment, $validated, $request) {
                    $reversed = $this->paymentService->reverse($payment, $validated['reason'], $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Payment {$reversed->payment_number} reversed via contra journal entry.",
                        'supplier_payment' => $reversed,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function validatePaymentPayload(Request $request): array
    {
        return $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'payment_type' => 'nullable|in:bill_settlement,advance',
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|max:50',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'payment_date' => 'required|date',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'auto_post' => 'nullable|boolean',
            'requires_approval' => 'nullable|boolean',
            'submit_for_approval' => 'nullable|boolean',
            'allocations' => 'nullable|array',
            'allocations.*.supplier_invoice_id' => 'required|exists:supplier_invoices,id',
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);
    }
}
