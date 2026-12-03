<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\PurchaseReturn;
use App\Models\Setting;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\IdempotencyService;
use App\Services\SupplierAdjustmentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class AdminSupplierAdjustmentController extends Controller
{
    public function __construct(private SupplierAdjustmentService $adjService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.view', 'supplier_adjustments.manage', 'accounting.view', 'accounting.manage');

        $query = SupplierAdjustment::with([
            'vendor',
            'purchaseOrder',
            'supplierInvoice',
            'purchaseReturn',
            'relatedSupplierPayment',
            'relatedAdjustment',
            'bankAccount',
            'journalEntry',
            'createdByUser',
        ])->orderByDesc('adjustment_date')->orderByDesc('id');

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', (int) $request->input('vendor_id'));
        }
        if ($request->filled('adjustment_type') && $request->input('adjustment_type') !== 'all') {
            $query->where('adjustment_type', $request->input('adjustment_type'));
        }
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('adjustment_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$search}%"))
                    ->orWhereHas('purchaseReturn', fn ($rq) => $rq->where('return_number', 'like', "%{$search}%"))
                    ->orWhereHas('relatedSupplierPayment', fn ($pq) => $pq->where('payment_number', 'like', "%{$search}%"))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', "%{$search}%")->orWhere('company_name', 'like', "%{$search}%")->orWhere('vendor_code', 'like', "%{$search}%"));
            });
        }

        $perPage = min(100, max(5, (int) $request->input('per_page', 20)));
        $adjustments = $query->paginate($perPage);

        $openClaims = round(
            (float) PurchaseReturn::whereIn('status', ['dispatched', 'settled'])->sum('unsettled_claim_amount')
            + (float) SupplierAdjustment::where('status', 'posted')->where('adjustment_type', 'debit_note')->sum('unsettled_claim_amount'),
            2
        );

        $totalRefunds = round(
            (float) SupplierAdjustment::where('status', 'posted')->where('adjustment_type', 'refund_receipt')->sum('amount'),
            2
        );

        return response()->json([
            'supplier_adjustments' => $adjustments,
            'stats' => [
                'total_adjustments' => SupplierAdjustment::count(),
                'open_vendor_claims_1155' => $openClaims,
                'pending_approval_count' => SupplierAdjustment::where('status', 'pending_approval')->count(),
                'total_refunds_received' => $totalRefunds,
            ],
        ]);
    }

    public function eligibleSources(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.view', 'supplier_adjustments.manage', 'accounting.view', 'accounting.manage');

        $vendorId = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;

        $bills = SupplierInvoice::with('vendor')
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->orderByDesc('id')
            ->get();

        $advances = SupplierPayment::with('vendor')
            ->where('payment_type', 'advance')
            ->where('status', 'posted')
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->get()
            ->filter(fn (SupplierPayment $p) => $p->unapplied_amount > 0)
            ->values();

        $returnClaims = PurchaseReturn::with('vendor')
            ->where('status', 'dispatched')
            ->where('unsettled_claim_amount', '>', 0)
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->get();

        $adjClaims = SupplierAdjustment::with('vendor')
            ->where('status', 'posted')
            ->where('adjustment_type', 'debit_note')
            ->where('unsettled_claim_amount', '>', 0)
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->get();

        $accounts = ChartOfAccount::whereIn('account_type', ['cogs', 'expense'])
            ->where('is_active', true)
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'account_name', 'account_type']);

        $bankAccounts = BankAccount::with('chartOfAccount')->where('is_active', true)->orderBy('account_name')->get();

        return response()->json([
            'bills' => $bills,
            'open_advances' => $advances,
            'open_return_claims' => $returnClaims,
            'open_debit_note_claims' => $adjClaims,
            'settlement_accounts' => $accounts,
            'bank_accounts' => $bankAccounts,
            'approval_threshold' => (float) Setting::get('p2p_adjustment_approval_threshold', 0.0),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.view', 'supplier_adjustments.manage', 'accounting.view', 'accounting.manage');

        $adj = SupplierAdjustment::with([
            'vendor',
            'purchaseOrder',
            'supplierInvoice',
            'purchaseReturn',
            'relatedSupplierPayment',
            'relatedAdjustment',
            'childSettlements',
            'bankAccount',
            'journalEntry.lines.account',
            'reversalJournalEntry.lines.account',
            'createdByUser',
            'approvedByUser',
            'postedByUser',
            'reversedByUser',
            'cancelledByUser',
        ])->findOrFail($id);

        $auditLogs = AuditLog::where('entity_type', 'SupplierAdjustment')
            ->where('entity_id', $adj->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'supplier_adjustment' => $adj,
            'audit_logs' => $auditLogs,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.manage', 'accounting.manage');

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'supplier_invoice_id' => 'nullable|exists:supplier_invoices,id',
            'purchase_return_id' => 'nullable|exists:purchase_returns,id',
            'related_supplier_payment_id' => 'nullable|exists:supplier_payments,id',
            'related_adjustment_id' => 'nullable|exists:supplier_adjustments,id',
            'adjustment_type' => 'required|in:debit_note,credit_note,refund_receipt,claim_offset',
            'category' => 'required|string|max:50',
            'adjustment_date' => 'required|date',
            'amount' => 'required|numeric|min:0.01',
            'settlement_account_code' => 'nullable|string|max:20',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'payment_method' => 'nullable|string|max:50',
            'reference_number' => 'nullable|string|max:100',
            'reason' => 'required|string|min:3|max:500',
            'notes' => 'nullable|string|max:1000',
            'auto_post' => 'nullable|boolean',
            'requires_approval' => 'nullable|boolean',
            'submit_for_approval' => 'nullable|boolean',
        ]);

        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'sadj_create:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                $validated,
                function () use ($request, $validated) {
                    $adj = $this->adjService->create($validated, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Supplier Adjustment {$adj->adjustment_number} saved ({$adj->status}).",
                        'supplier_adjustment' => $adj,
                    ], 201);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (UniqueConstraintViolationException $e) {
            return response()->json(['message' => 'Duplicate supplier adjustment reference number detected for this vendor.'], 422);
        }
    }

    public function submitForApproval(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.manage', 'accounting.manage');

        $adj = SupplierAdjustment::findOrFail($id);
        try {
            $submitted = $this->adjService->submitForApproval($adj, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$submitted->adjustment_number} submitted for approval.",
                'supplier_adjustment' => $submitted,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.approve', 'accounting.manage');

        $adj = SupplierAdjustment::findOrFail($id);
        $autoPost = (bool) $request->boolean('auto_post', true);

        try {
            $approved = $this->adjService->approve($adj, $request->user(), $autoPost);
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$approved->adjustment_number} approved ({$approved->status}).",
                'supplier_adjustment' => $approved,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function post(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.manage', 'supplier_adjustments.approve', 'accounting.manage');

        $adj = SupplierAdjustment::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'sadj_post:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['adjustment_id' => $id],
                function () use ($adj, $request) {
                    $posted = $this->adjService->post($adj, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Adjustment {$posted->adjustment_number} posted to General Ledger.",
                        'supplier_adjustment' => $posted,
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
        $this->checkPermission($request, 'supplier_adjustments.manage', 'accounting.manage');

        $validated = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $adj = SupplierAdjustment::findOrFail($id);

        try {
            $cancelled = $this->adjService->cancel($adj, $validated['reason'], $request->user());
            return response()->json([
                'success' => true,
                'message' => "Adjustment {$cancelled->adjustment_number} cancelled.",
                'supplier_adjustment' => $cancelled,
            ]);
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'supplier_adjustments.approve', 'accounting.manage');

        $validated = $request->validate(['reason' => 'required|string|min:3|max:500']);
        $adj = SupplierAdjustment::findOrFail($id);
        $rawKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawKey) ? 'sadj_rev:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['adjustment_id' => $id, 'reason' => $validated['reason']],
                function () use ($adj, $validated, $request) {
                    $reversed = $this->adjService->reverse($adj, $validated['reason'], $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Adjustment {$reversed->adjustment_number} reversed cleanly.",
                        'supplier_adjustment' => $reversed,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException|LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
