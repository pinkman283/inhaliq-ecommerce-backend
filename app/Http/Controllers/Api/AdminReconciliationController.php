<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationSession;
use App\Models\Shipment;
use App\Services\BankReconciliationService;
use App\Services\CourierSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminReconciliationController extends Controller
{
    protected CourierSettlementService $courierSettlementService;
    protected BankReconciliationService $bankReconciliationService;

    public function __construct(
        CourierSettlementService $courierSettlementService,
        BankReconciliationService $bankReconciliationService
    ) {
        $this->courierSettlementService = $courierSettlementService;
        $this->bankReconciliationService = $bankReconciliationService;
    }

    /**
     * 1. Multi-Channel Subledger-to-GL Parity Verification
     */
    public function status(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');

        // Helper to get GL net balance
        $getGlBalance = function (string $accountCode, bool $normalDebit = true): float {
            $coa = ChartOfAccount::where('account_code', $accountCode)->first();
            if (!$coa) return 0.00;

            $lines = JournalEntryLine::where('chart_of_account_id', $coa->id)
                ->whereHas('journalEntry', fn($q) => $q->where('status', 'posted'))
                ->selectRaw('SUM(debit) as deb, SUM(credit) as cred')
                ->first();

            $deb = (float) ($lines->deb ?? 0);
            $cred = (float) ($lines->cred ?? 0);

            return $normalDebit ? round($deb - $cred, 2) : round($cred - $deb, 2);
        };

        // 1. Accounts Receivable: Unpaid orders vs GL 1100
        $arGl = $getGlBalance('1100', true);
        $arSubledger = round((float) Order::where('order_status', '!=', 'cancelled')
            ->whereIn('payment_status', ['pending', 'partially_paid', 'unpaid'])
            ->selectRaw('SUM(total_amount - COALESCE(amount_collected_courier, 0)) as due')
            ->value('due') ?? 0, 2);
        $arDiff = round(abs($arGl - $arSubledger), 2);

        // 2. Accounts Payable: Open Goods Receipts vs GL 2010
        $apGl = $getGlBalance('2010', false);
        $receipts = GoodsReceipt::with('items')->get();
        $apSubledger = 0.00;
        foreach ($receipts as $r) {
            $apSubledger += (float) ($r->total_amount ?? $r->items->sum(fn($i) => (float)$i->received_quantity * (float)$i->unit_cost));
        }
        $apSubledger = round($apSubledger, 2);
        $apDiff = round(abs($apGl - $apSubledger), 2);

        // 3. Physical Inventory: Stock on hand * Cost vs GL 1200
        $invGl = $getGlBalance('1200', true);
        $variantVal = (float) ProductVariant::where('product_variants.stock_quantity', '>', 0)
            ->join('products', 'product_variants.product_id', '=', 'products.id')
            ->selectRaw('SUM(product_variants.stock_quantity * COALESCE(NULLIF(product_variants.cost_price, 0), products.cost_price, 0)) as val')
            ->value('val');
        $variantsWithProd = ProductVariant::pluck('product_id')->unique()->toArray();
        $simpleVal = (float) Product::whereNotIn('id', $variantsWithProd)
            ->where('stock_quantity', '>', 0)
            ->selectRaw('SUM(stock_quantity * cost_price) as val')
            ->value('val');
        $invSubledger = round($variantVal + $simpleVal, 2);
        $invDiff = round(abs($invGl - $invSubledger), 2);

        // 4. Courier COD Clearing: Delivered COD orders pending remittance vs GL 1120
        $courierGl = $getGlBalance('1120', true);
        $courierSubledger = round((float) Shipment::where('status', 'delivered')
            ->where(function ($q) {
                $q->whereNull('remitted_amount')->orWhere('settlement_status', '!=', 'settled');
            })
            ->sum('cod_amount'), 2);
        $courierDiff = round(abs($courierGl - $courierSubledger), 2);

        // 5. Cash & Bank Accounts Parity
        $bankAccounts = BankAccount::with('chartOfAccount')->get()->map(function ($acc) {
            $gl = 0.00;
            if ($acc->chartOfAccount) {
                $lines = JournalEntryLine::where('chart_of_account_id', $acc->chartOfAccount->id)
                    ->whereHas('journalEntry', fn($q) => $q->where('status', 'posted'))
                    ->selectRaw('SUM(debit - credit) as bal')
                    ->first();
                $gl = round((float) ($lines->bal ?? 0), 2);
            }
            $sub = round((float) $acc->current_balance, 2);
            $diff = round(abs($gl - $sub), 2);

            return [
                'id' => $acc->id,
                'name' => $acc->account_name,
                'account_number' => $acc->account_number,
                'type' => $acc->account_type,
                'gl_account_code' => $acc->chartOfAccount?->account_code,
                'ledger_balance' => $gl,
                'account_balance' => $sub,
                'difference' => $diff,
                'is_synced' => $diff < 0.01,
            ];
        });

        return response()->json([
            'success' => true,
            'channels' => [
                'accounts_receivable' => [
                    'title' => 'Accounts Receivable (Customer Dues)',
                    'account_code' => '1100',
                    'gl_balance' => $arGl,
                    'subledger_balance' => $arSubledger,
                    'difference' => $arDiff,
                    'is_synced' => $arDiff < 1.00, // within normal rounding threshold
                ],
                'accounts_payable' => [
                    'title' => 'Accounts Payable (Supplier Bills)',
                    'account_code' => '2010',
                    'gl_balance' => $apGl,
                    'subledger_balance' => $apSubledger,
                    'difference' => $apDiff,
                    'is_synced' => $apDiff < 1.00,
                ],
                'merchandise_inventory' => [
                    'title' => 'Merchandise Inventory Asset',
                    'account_code' => '1200',
                    'gl_balance' => $invGl,
                    'subledger_balance' => $invSubledger,
                    'difference' => $invDiff,
                    'is_synced' => $invDiff < 1.00,
                ],
                'courier_cod_clearing' => [
                    'title' => 'Courier COD In-Transit Cash',
                    'account_code' => '1120',
                    'gl_balance' => $courierGl,
                    'subledger_balance' => $courierSubledger,
                    'difference' => $courierDiff,
                    'is_synced' => $courierDiff < 1.00,
                ],
            ],
            'bank_accounts' => $bankAccounts,
            'summary' => [
                'total_reconciled_channels' => 4,
                'all_in_sync' => ($invDiff < 1.00) && ($courierDiff < 1.00),
            ],
        ]);
    }

    /**
     * 2. List Reconciliation Sessions
     */
    public function sessions(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');

        $type = $request->query('type');
        $query = ReconciliationSession::with(['bankAccount', 'createdByUser'])
            ->withCount('items')
            ->orderBy('id', 'desc');

        if ($type) {
            $query->where('reconciliation_type', $type);
        }

        $sessions = $query->paginate(20);

        return response()->json([
            'success' => true,
            'sessions' => $sessions,
        ]);
    }

    /**
     * 3. Submit Courier COD Settlement
     */
    public function courierSettlement(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'courier' => 'required|string|max:50',
            'settlement_date' => 'required|date',
            'reference_number' => 'required|string|max:100',
            'bank_account_code' => 'nullable|string|max:20',
            'items' => 'required|array|min:1',
            'items.*.tracking_code' => 'nullable|string|max:100',
            'items.*.consignment_id' => 'nullable|string|max:100',
            'items.*.order_number' => 'nullable|string|max:100',
            'items.*.cod_amount' => 'required|numeric|min:0',
            'items.*.courier_charge' => 'required|numeric|min:0',
            'items.*.net_remitted' => 'nullable|numeric|min:0',
        ]);

        $result = $this->courierSettlementService->processSettlement($validated, $request->user());

        return response()->json($result, 201);
    }

    /**
     * 4. Create or Retrieve Bank Reconciliation Session
     */
    public function bankSession(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'statement_date' => 'required|date',
            'statement_ending_balance' => 'required|numeric',
        ]);

        $session = $this->bankReconciliationService->getOrCreateSession(
            (int) $validated['bank_account_id'],
            $validated['statement_date'],
            (float) $validated['statement_ending_balance'],
            $request->user()
        );

        return response()->json([
            'success' => true,
            'session' => $session->load(['items.journalEntryLine.journalEntry', 'bankAccount']),
        ]);
    }

    /**
     * 5. Match Bank Item
     */
    public function bankMatch(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'journal_entry_line_id' => 'required|exists:journal_entry_lines,id',
            'statement_amount' => 'required|numeric',
            'notes' => 'nullable|string|max:255',
        ]);

        $item = $this->bankReconciliationService->matchItem(
            (int) $validated['session_id'],
            (int) $validated['journal_entry_line_id'],
            (float) $validated['statement_amount'],
            $validated['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'item' => $item,
        ]);
    }
}
