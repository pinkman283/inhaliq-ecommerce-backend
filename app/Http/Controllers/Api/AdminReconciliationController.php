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
use App\Models\PurchaseReturn;
use App\Models\ReconciliationSession;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\BankReconciliationService;
use App\Services\CourierSettlementService;
use App\Services\IdempotencyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminReconciliationController extends Controller
{
    public function __construct(
        protected CourierSettlementService $courierSettlementService,
        protected BankReconciliationService $bankReconciliationService
    ) {
    }

    /**
     * 1. Multi-Channel Subledger-to-GL Control Center
     */
    public function status(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'finance.reports_view');

        $getGlBalance = function (string $accountCode, bool $normalDebit = true): float {
            $coa = ChartOfAccount::where('account_code', $accountCode)->first();
            if (!$coa) {
                return 0.00;
            }

            $lines = JournalEntryLine::where('chart_of_account_id', $coa->id)
                ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
                ->selectRaw('SUM(debit) as deb, SUM(credit) as cred')
                ->first();

            $deb = (float) ($lines->deb ?? 0);
            $cred = (float) ($lines->cred ?? 0);

            return $normalDebit ? round($deb - $cred, 2) : round($cred - $deb, 2);
        };

        // 1. Accounts Receivable (1100): Delivered / POS non-COD unpaid orders vs GL 1100
        // Pre-delivery non-COD advances belong exclusively in GL 2020 until delivery recognizes AR/revenue.
        $arGl = $getGlBalance('1100', true);
        $arSubledger = round((float) Order::where('order_status', '!=', 'cancelled')
            ->where(function ($q) {
                $q->where('order_status', 'delivered')
                    ->orWhere('order_source', 'pos');
            })
            ->whereNotIn('payment_status', ['paid', 'refunded'])
            ->whereNotIn('payment_method', ['cash_on_delivery', 'cod'])
            ->with('payments')
            ->get()
            ->sum(fn ($o) => $o->outstanding_balance), 2);
        $arDiff = round(abs($arGl - $arSubledger), 2);

        // 2. Accounts Payable (2010): Open Posted Supplier Bills vs GL 2010
        $apGl = $getGlBalance('2010', false);
        $apSubledger = round((float) SupplierInvoice::whereIn('status', ['posted', 'partially_paid'])
            ->get()
            ->sum(fn ($bill) => $bill->due_amount), 2);
        $apDiff = round(abs($apGl - $apSubledger), 2);

        // 2b. Goods Received Not Invoiced (2015 GRNI)
        $grniGl = $getGlBalance('2015', false);
        $grniSubledger = round((float) GoodsReceipt::where('status', 'posted')
            ->with('items')
            ->get()
            ->sum(fn ($r) => $r->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost)), 2);
        $grniDiff = round(abs($grniGl - $grniSubledger), 2);

        // 2c. Supplier Advances / Prepayments (1150)
        $advGl = $getGlBalance('1150', true);
        $advSubledger = round((float) SupplierPayment::where('payment_type', 'advance')
            ->where('status', 'posted')
            ->get()
            ->sum(fn ($p) => $p->unapplied_amount), 2);
        $advDiff = round(abs($advGl - $advSubledger), 2);

        // 2d. Vendor Receivables & Debit Claims (1155)
        $vrGl = $getGlBalance('1155', true);
        $vrSubledger = round(
            (float) PurchaseReturn::whereIn('status', ['dispatched', 'settled'])->sum('unsettled_claim_amount')
            + (float) SupplierAdjustment::where('status', 'posted')
                ->where('adjustment_type', 'debit_note')
                ->sum('unsettled_claim_amount'),
            2
        );
        $vrDiff = round(abs($vrGl - $vrSubledger), 2);

        // 3. Merchandise Inventory (1200): Stock on hand * Cost vs GL 1200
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

        // 4. Courier COD Clearing (1120): Unsettled delivered shipments + delivered unpaid COD orders without active shipment COD
        $courierGl = $getGlBalance('1120', true);
        $unsettledShipments = Shipment::where('status', 'delivered')
            ->where(function ($q) {
                $q->whereNull('remitted_amount')
                    ->orWhereNull('settlement_status')
                    ->orWhere('settlement_status', '!=', 'settled');
            })
            ->where('cod_amount', '>', 0)
            ->with('order.payments')
            ->get(['id', 'order_id', 'cod_amount']);

        $shipmentCodTotal = round((float) $unsettledShipments->sum(function ($s) {
            if ($s->order) {
                return min((float) $s->cod_amount, $s->order->outstanding_balance);
            }
            return (float) $s->cod_amount;
        }), 2);
        $coveredOrderIds = $unsettledShipments->pluck('order_id')->filter()->unique()->all();

        // Also count delivered COD orders without a settled shipment or paid payment record (common for manual deliveries)
        $deliveredOrderCodTotal = round((float) Order::where('order_status', 'delivered')
            ->whereIn('payment_method', ['cash_on_delivery', 'cod'])
            ->whereNotIn('payment_status', ['paid', 'refunded'])
            ->when(!empty($coveredOrderIds), fn ($q) => $q->whereNotIn('id', $coveredOrderIds))
            ->whereDoesntHave('shipments', fn ($q) => $q->where('settlement_status', 'settled'))
            ->with('payments')
            ->get()
            ->sum(fn ($o) => $o->outstanding_balance), 2);

        $courierSubledger = round($shipmentCodTotal + $deliveredOrderCodTotal, 2);
        $courierDiff = round(abs($courierGl - $courierSubledger), 2);

        // 5. Customer Store Credit & Advances (2020): Wallet balances + unearned pre-delivery order advances
        $custAdvGl = $getGlBalance('2020', false);
        $storeCreditWallets = round((float) StoreCreditAccount::sum('balance'), 2);
        $preDeliveryCollected = (float) \App\Models\OrderPayment::where('status', 'completed')
            ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
            ->where(function ($q) {
                $q->whereNull('notes')->orWhere('notes', 'not like', '%[Voucher: CPAY-%');
            })
            ->whereHas('order', function ($q) {
                $q->where('order_source', '!=', 'pos')
                    ->whereNotIn('order_status', ['delivered', 'cancelled', 'refunded'])
                    ->where('payment_status', '!=', 'refunded');
            })
            ->sum('amount');
        $preDeliveryRefunded = (float) \App\Models\OrderPayment::where('status', 'completed')
            ->where('type', 'refund')
            ->whereHas('order', function ($q) {
                $q->where('order_source', '!=', 'pos')
                    ->whereNotIn('order_status', ['delivered', 'cancelled', 'refunded'])
                    ->where('payment_status', '!=', 'refunded');
            })
            ->sum('amount');
        $unearnedOrderAdvances = round(max(0.00, $preDeliveryCollected - $preDeliveryRefunded), 2);
        $custAdvSubledger = round($storeCreditWallets + $unearnedOrderAdvances, 2);
        $custAdvDiff = round(abs($custAdvGl - $custAdvSubledger), 2);

        // 6. Cash & Bank Accounts Parity + Latest Statement Reconciliation Session
        $latestSessionsByBank = ReconciliationSession::where('type', 'bank')
            ->whereNotNull('bank_account_id')
            ->orderByDesc('statement_end_date')
            ->orderByDesc('id')
            ->get()
            ->unique('bank_account_id')
            ->keyBy('bank_account_id');

        $bankAccounts = BankAccount::with('chartOfAccount')->get()->map(function ($acc) use ($latestSessionsByBank) {
            $gl = round((float) $acc->opening_balance, 2);
            if ($acc->chartOfAccount) {
                $lines = JournalEntryLine::where('chart_of_account_id', $acc->chartOfAccount->id)
                    ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
                    ->selectRaw('SUM(debit - credit) as bal')
                    ->first();
                $gl = round((float) $acc->opening_balance + (float) ($lines->bal ?? 0), 2);
            }
            $sub = round((float) $acc->current_balance, 2);
            $diff = round(abs($gl - $sub), 2);
            $latest = $latestSessionsByBank->get($acc->id);

            return [
                'id' => $acc->id,
                'name' => $acc->account_name,
                'bank_name' => $acc->bank_name,
                'account_number' => $acc->account_number,
                'type' => $acc->account_type,
                'gl_account_code' => $acc->chartOfAccount?->account_code,
                'ledger_balance' => $gl,
                'account_balance' => $sub,
                'difference' => $diff,
                'is_synced' => $diff < 0.01,
                'latest_session' => $latest ? [
                    'id' => $latest->id,
                    'session_number' => $latest->session_number,
                    'status' => $latest->status,
                    'statement_start_date' => $latest->statement_start_date?->toDateString(),
                    'statement_end_date' => $latest->statement_end_date?->toDateString(),
                    'closing_balance' => (float) $latest->closing_balance,
                    'reconciled_balance' => (float) $latest->reconciled_balance,
                    'difference_amount' => (float) $latest->difference_amount,
                    'reconciled_at' => $latest->reconciled_at?->toIso8601String(),
                ] : null,
            ];
        });

        $channels = [
            'accounts_receivable' => [
                'title' => 'Customer Dues (AR)',
                'account_code' => '1100',
                'gl_balance' => $arGl,
                'subledger_balance' => $arSubledger,
                'difference' => $arDiff,
                'is_synced' => $arDiff < 1.00,
                'href' => '/admin/accounting/receivables',
            ],
            'accounts_payable' => [
                'title' => 'Supplier Bills Payable',
                'account_code' => '2010',
                'gl_balance' => $apGl,
                'subledger_balance' => $apSubledger,
                'difference' => $apDiff,
                'is_synced' => $apDiff < 0.01,
                'href' => '/admin/accounting/payables',
            ],
            'goods_received_not_invoiced' => [
                'title' => 'Received Goods Not Billed',
                'account_code' => '2015',
                'gl_balance' => $grniGl,
                'subledger_balance' => $grniSubledger,
                'difference' => $grniDiff,
                'is_synced' => $grniDiff < 0.01,
                'href' => '/admin/accounting/p2p-workbench',
            ],
            'supplier_advances' => [
                'title' => 'Supplier Advance Payments',
                'account_code' => '1150',
                'gl_balance' => $advGl,
                'subledger_balance' => $advSubledger,
                'difference' => $advDiff,
                'is_synced' => $advDiff < 0.01,
                'href' => '/admin/accounting/p2p-workbench',
            ],
            'vendor_receivables' => [
                'title' => 'Supplier Claims & Returns',
                'account_code' => '1155',
                'gl_balance' => $vrGl,
                'subledger_balance' => $vrSubledger,
                'difference' => $vrDiff,
                'is_synced' => $vrDiff < 0.01,
                'href' => '/admin/accounting/p2p-workbench',
            ],
            'merchandise_inventory' => [
                'title' => 'Stock Value vs Books',
                'account_code' => '1200',
                'gl_balance' => $invGl,
                'subledger_balance' => $invSubledger,
                'difference' => $invDiff,
                'is_synced' => $invDiff < 1.00,
                'href' => '/admin/accounting/stocktakes',
            ],
            'courier_cod_clearing' => [
                'title' => 'Courier COD Cash on Way',
                'account_code' => '1120',
                'gl_balance' => $courierGl,
                'subledger_balance' => $courierSubledger,
                'difference' => $courierDiff,
                'is_synced' => $courierDiff < 1.00,
                'href' => '/admin/accounting/settlements',
            ],
            'customer_advances' => [
                'title' => 'Customer Wallet & Advances',
                'account_code' => '2020',
                'gl_balance' => $custAdvGl,
                'subledger_balance' => $custAdvSubledger,
                'difference' => $custAdvDiff,
                'is_synced' => $custAdvDiff < 1.00,
                'href' => '/admin/customers',
            ],
        ];

        $inSyncCount = collect($channels)->where('is_synced', true)->count();

        return response()->json([
            'success' => true,
            'channels' => $channels,
            'bank_accounts' => $bankAccounts,
            'summary' => [
                'total_reconciled_channels' => count($channels),
                'channels_in_sync' => $inSyncCount,
                'channels_with_difference' => count($channels) - $inSyncCount,
                'all_in_sync' => ($arDiff < 1.00)
                    && ($invDiff < 1.00)
                    && ($courierDiff < 1.00)
                    && ($custAdvDiff < 1.00)
                    && ($apDiff < 0.01)
                    && ($grniDiff < 0.01)
                    && ($advDiff < 0.01)
                    && ($vrDiff < 0.01)
                    && $bankAccounts->every(fn ($b) => $b['is_synced']),
            ],
        ]);
    }

    /**
     * 2. List Reconciliation Sessions
     */
    public function sessions(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'finance.reports_view');

        $type = $request->query('type');
        $bankAccountId = $request->query('bank_account_id');
        $status = $request->query('status');

        $query = ReconciliationSession::with([
            'bankAccount.chartOfAccount',
            'createdByUser:id,name',
            'reconciledByUser:id,name',
            'reopenedByUser:id,name',
        ])
            ->withCount('items')
            ->orderByDesc('id');

        if ($type) {
            $query->where('type', $type);
        }
        if ($bankAccountId) {
            $query->where('bank_account_id', (int) $bankAccountId);
        }
        if ($status) {
            $query->where('status', $status);
        }

        return response()->json([
            'success' => true,
            'sessions' => $query->paginate(20),
        ]);
    }

    /**
     * 3. Get Full Bank Reconciliation Session Detail
     */
    public function showSession(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'finance.reports_view');

        $session = $this->bankReconciliationService->getSessionDetail($id);
        if ($session->status !== 'reconciled') {
            $this->bankReconciliationService->syncLedgerLinesForSession($session);
            $this->bankReconciliationService->recalculateSession($session);
            $session = $this->bankReconciliationService->getSessionDetail($id);
        }

        return response()->json([
            'success' => true,
            'session' => $session,
        ]);
    }

    /**
     * 4. Submit Courier COD Settlement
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
     * 5. Create or Resume Bank Reconciliation Session
     */
    public function bankSession(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'statement_start_date' => 'nullable|date|required_without:statement_date',
            'statement_end_date' => 'nullable|date|required_without:statement_date',
            'statement_date' => 'nullable|date',
            'opening_balance' => 'nullable|numeric',
            'closing_balance' => 'nullable|numeric|required_without:statement_ending_balance',
            'statement_ending_balance' => 'nullable|numeric',
            'notes' => 'nullable|string|max:500',
        ]);

        $endDate = $validated['statement_end_date'] ?? $validated['statement_date'];
        $startDate = $validated['statement_start_date']
            ?? Carbon::parse($endDate)->startOfMonth()->toDateString();
        $openingBalance = (float) ($validated['opening_balance'] ?? 0);
        $closingBalance = (float) ($validated['closing_balance'] ?? $validated['statement_ending_balance']);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? 'bank_recon_session:' . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                [
                    'bank_account_id' => (int) $validated['bank_account_id'],
                    'start' => $startDate,
                    'end' => $endDate,
                    'opening' => $openingBalance,
                    'closing' => $closingBalance,
                ],
                function () use ($validated, $startDate, $endDate, $openingBalance, $closingBalance, $request) {
                    $session = $this->bankReconciliationService->createOrLoadSession(
                        (int) $validated['bank_account_id'],
                        $startDate,
                        $endDate,
                        $openingBalance,
                        $closingBalance,
                        $request->user(),
                        $validated['notes'] ?? null
                    );

                    return response()->json([
                        'success' => true,
                        'message' => "Bank check {$session->session_number} ready.",
                        'session' => $session,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 6. Import Manual Statement Lines into a Bank Reconciliation Session
     */
    public function importStatement(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'lines' => 'required|array|min:1|max:500',
            'lines.*.date' => 'required|date',
            'lines.*.description' => 'nullable|string|max:255',
            'lines.*.reference' => 'nullable|string|max:100',
            'lines.*.direction' => 'nullable|in:debit,credit,in,out,deposit,withdrawal',
            'lines.*.amount' => 'nullable|numeric|min:0',
            'lines.*.money_in' => 'nullable|numeric|min:0',
            'lines.*.money_out' => 'nullable|numeric|min:0',
        ]);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "bank_recon_import:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['session_id' => $id, 'lines_hash' => sha1(json_encode($validated['lines']))],
                function () use ($id, $validated, $request) {
                    $result = $this->bankReconciliationService->importStatementLines(
                        $id,
                        $validated['lines'],
                        $request->user()
                    );

                    $imported = (int) ($result['imported_count'] ?? 0);
                    $skipped = (int) ($result['skipped_duplicate_count'] ?? 0);

                    return response()->json([
                        'success' => true,
                        'message' => "Added {$imported} bank line(s)" . ($skipped > 0 ? " ({$skipped} duplicate skipped)." : '.'),
                        'imported' => $imported,
                        'skipped' => $skipped,
                        ...$result,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 7. Import CSV Statement File or Text into a Bank Reconciliation Session
     */
    public function importCsv(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $request->validate([
            'file' => 'nullable|file|mimes:csv,txt|max:5120|required_without:csv_content',
            'csv_content' => 'nullable|string|required_without:file',
        ]);

        $csvContent = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : (string) $request->input('csv_content', '');

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "bank_recon_csv:{$id}:" . trim((string) $rawKey) : null;

        try {
            $parsed = $this->bankReconciliationService->parseStatementCsv($csvContent);

            return IdempotencyService::run(
                $scopedKey,
                ['session_id' => $id, 'hash' => $parsed['hash']],
                function () use ($id, $parsed, $request) {
                    $result = $this->bankReconciliationService->importStatementLines(
                        $id,
                        $parsed['rows'],
                        $request->user(),
                        $parsed['hash']
                    );

                    $imported = (int) ($result['imported_count'] ?? 0);
                    $skipped = (int) ($result['skipped_duplicate_count'] ?? 0);

                    return response()->json([
                        'success' => true,
                        'message' => "Imported {$imported} line(s)" . ($skipped > 0 ? " ({$skipped} duplicate skipped)." : '.'),
                        'imported' => $imported,
                        'skipped' => $skipped,
                        ...$result,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 8. Match a Bank Statement Line with a Book Ledger Line (Full or Partial)
     */
    public function bankMatch(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'statement_item_id' => 'required|exists:reconciliation_items,id',
            'ledger_item_id' => 'required|exists:reconciliation_items,id',
            'amount' => 'nullable|numeric|min:0.01',
            'notes' => 'nullable|string|max:255',
        ]);

        try {
            $session = $this->bankReconciliationService->matchItems(
                (int) $validated['session_id'],
                (int) $validated['statement_item_id'],
                (int) $validated['ledger_item_id'],
                isset($validated['amount']) ? (float) $validated['amount'] : null,
                $request->user(),
                $validated['notes'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Matched bank line with book entry.',
                'session' => $session,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 9. Remove a Match Pair
     */
    public function bankUnmatch(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'match_id' => 'required|exists:reconciliation_matches,id',
        ]);

        try {
            $session = $this->bankReconciliationService->unmatch(
                (int) $validated['session_id'],
                (int) $validated['match_id'],
                $request->user()
            );

            return response()->json([
                'success' => true,
                'message' => 'Match removed.',
                'session' => $session,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 10. Flag / Unflag a Statement Line as Disputed
     */
    public function disputeItem(Request $request, int $itemId): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'disputed' => 'required|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        try {
            $session = $this->bankReconciliationService->setDisputedStatus(
                (int) $validated['session_id'],
                $itemId,
                (bool) $validated['disputed'],
                $validated['notes'] ?? null,
                $request->user()
            );

            return response()->json([
                'success' => true,
                'message' => $validated['disputed'] ? 'Line flagged for review.' : 'Flag cleared.',
                'session' => $session,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 11. Post Bank Fee, Interest Earned, or Legitimate Adjustment JE for an Unmatched Bank Line
     */
    public function adjustItem(Request $request, int $itemId): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'adjustment_type' => 'required|in:bank_fee,interest_income,other_adjustment,other_expense,other_income',
            'offset_coa_id' => 'nullable|exists:chart_of_accounts,id',
            'entry_date' => 'nullable|date',
            'memo' => 'nullable|string|max:255',
        ]);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "bank_recon_adj:{$itemId}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                [
                    'session_id' => (int) $validated['session_id'],
                    'item_id' => $itemId,
                    'type' => $validated['adjustment_type'],
                    'offset_coa_id' => $validated['offset_coa_id'] ?? null,
                    'entry_date' => $validated['entry_date'] ?? null,
                ],
                function () use ($validated, $itemId, $request) {
                    $session = $this->bankReconciliationService->postAdjustmentForItem(
                        (int) $validated['session_id'],
                        $itemId,
                        $validated['adjustment_type'],
                        isset($validated['offset_coa_id']) ? (int) $validated['offset_coa_id'] : null,
                        $validated['entry_date'] ?? null,
                        $validated['memo'] ?? null,
                        $request->user()
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Recorded adjustment in accounting books.',
                        'session' => $session,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 12. Reverse a Bank Reconciliation Adjustment JE cleanly
     */
    public function reverseAdjustment(Request $request, int $itemId): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'session_id' => 'required|exists:reconciliation_sessions,id',
            'reason' => 'required|string|min:3|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "bank_recon_rev:{$itemId}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['session_id' => (int) $validated['session_id'], 'item_id' => $itemId, 'reason' => $validated['reason']],
                function () use ($validated, $itemId, $request) {
                    $session = $this->bankReconciliationService->reverseAdjustmentForItem(
                        (int) $validated['session_id'],
                        $itemId,
                        $validated['reason'],
                        $validated['reversal_date'] ?? null,
                        $request->user()
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Reversed bank adjustment entry.',
                        'session' => $session,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 13. Finish & Lock a Bank Reconciliation Session (Strict ৳0.00 Difference Check)
     */
    public function completeSession(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "bank_recon_complete:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['session_id' => $id],
                function () use ($id, $request) {
                    $result = $this->bankReconciliationService->completeSession($id, $request->user());
                    $session = $result['session'];

                    return response()->json([
                        'success' => true,
                        'already_completed' => $result['already_completed'],
                        'message' => $result['already_completed']
                            ? "Bank check {$session->session_number} is already finished."
                            : "Bank check {$session->session_number} finished and locked.",
                        'session' => $session,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 14. Reopen a Finished Bank Reconciliation Session with Mandatory Reason
     */
    public function reopenSession(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'accounting.fiscal_close');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        try {
            $session = $this->bankReconciliationService->reopenSession($id, $validated['reason'], $request->user());

            return response()->json([
                'success' => true,
                'message' => "Bank check {$session->session_number} reopened for editing.",
                'session' => $session,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
