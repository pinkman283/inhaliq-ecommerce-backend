<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\CustomerPayment;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\Vendor;
use App\Services\AccountingService;
use App\Services\AdminNotificationService;
use App\Services\CsvSanitizer;
use App\Services\ErpControlService;
use App\Services\FinancialReportingService;
use App\Services\IdempotencyService;
use App\Services\SupplierPaymentService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAccountingController extends Controller
{
    /**
     * Helper to resolve standardized date ranges.
     */
    private function getDateRange(Request $request): array
    {
        $period = $request->input('period', 'this_month');
        $now = Carbon::now();

        switch ($period) {
            case 'today':
                $start = $now->copy()->startOfDay();
                $end = $now->copy()->endOfDay();
                break;
            case 'yesterday':
                $start = $now->copy()->subDay()->startOfDay();
                $end = $now->copy()->subDay()->endOfDay();
                break;
            case 'this_week':
                $start = $now->copy()->startOfWeek();
                $end = $now->copy()->endOfWeek();
                break;
            case 'last_week':
                $start = $now->copy()->subWeek()->startOfWeek();
                $end = $now->copy()->subWeek()->endOfWeek();
                break;
            case 'this_month':
                $start = $now->copy()->startOfMonth();
                $end = $now->copy()->endOfMonth();
                break;
            case 'last_month':
                $start = $now->copy()->subMonth()->startOfMonth();
                $end = $now->copy()->subMonth()->endOfMonth();
                break;
            case 'this_quarter':
                $start = $now->copy()->firstOfQuarter();
                $end = $now->copy()->lastOfQuarter();
                break;
            case 'this_year':
                $start = $now->copy()->startOfYear();
                $end = $now->copy()->endOfYear();
                break;
            case 'custom':
                $start = $request->filled('date_from') ? Carbon::parse($request->input('date_from'))->startOfDay() : $now->copy()->startOfMonth();
                $end = $request->filled('date_to') ? Carbon::parse($request->input('date_to'))->endOfDay() : $now->copy()->endOfDay();
                break;
            case 'all':
            default:
                $start = Carbon::parse('2020-01-01')->startOfDay();
                $end = $now->copy()->endOfDay();
                break;
        }

        return [$start, $end];
    }

    /**
     * 1. Overview & Financial Dashboard
     */
    public function overview(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');
        [$startDate, $endDate] = $this->getDateRange($request);

        // Subquery for operational journal entry lines within date range (exclude Year-End Closing entries)
        $periodLineQuery = JournalEntryLine::whereHas('journalEntry', function ($q) use ($startDate, $endDate) {
            $q->where('status', 'posted')
              ->whereBetween('entry_date', [$startDate->toDateString(), $endDate->toDateString()])
              ->where(function ($sub) {
                  $sub->whereNull('source_module')
                      ->orWhere('source_module', '!=', 'FISCAL_YEAR_CLOSE');
              });
        });

        // 1. Revenue: 4000-series
        $revenueAccounts = ChartOfAccount::where('account_type', 'revenue')->pluck('id');
        $grossSalesLines = (clone $periodLineQuery)
            ->whereIn('chart_of_account_id', $revenueAccounts)
            ->selectRaw('SUM(credit) as total_credit, SUM(debit) as total_debit')
            ->first();

        $grossRevenue = (float) ($grossSalesLines->total_credit ?? 0);
        $revenueDiscounts = (float) ($grossSalesLines->total_debit ?? 0);
        $netRevenue = $grossRevenue - $revenueDiscounts;

        // 2. COGS: 5000-series
        $cogsAccounts = ChartOfAccount::where('account_type', 'cogs')->pluck('id');
        $cogsLines = (clone $periodLineQuery)
            ->whereIn('chart_of_account_id', $cogsAccounts)
            ->selectRaw('SUM(debit) - SUM(credit) as net_cogs')
            ->first();
        $totalCogs = max(0, (float) ($cogsLines->net_cogs ?? 0));

        // 3. Gross Profit & Margin
        $grossProfit = $netRevenue - $totalCogs;
        $grossMargin = $netRevenue > 0 ? round(($grossProfit / $netRevenue) * 100, 2) : 0;

        // 4. OPEX: 6000-series
        $expenseAccounts = ChartOfAccount::where('account_type', 'expense')->pluck('id');
        $expenseLines = (clone $periodLineQuery)
            ->whereIn('chart_of_account_id', $expenseAccounts)
            ->selectRaw('SUM(debit) - SUM(credit) as net_expense')
            ->first();
        $totalOpex = max(0, (float) ($expenseLines->net_expense ?? 0));

        // 5. Net Operating Profit & Margin
        $netProfit = $grossProfit - $totalOpex;
        $netMargin = $netRevenue > 0 ? round(($netProfit / $netRevenue) * 100, 2) : 0;

        // 6. Balance Sheet Position (Cumulative as of endDate)
        $cumulativeQuery = JournalEntryLine::whereHas('journalEntry', function ($q) use ($endDate) {
            $q->where('status', 'posted')
              ->where('entry_date', '<=', $endDate->toDateString());
        });

        // Accounts Receivable (1100 direct + 1120 Courier COD Clearing)
        $arDirectCoa = ChartOfAccount::where('account_code', '1100')->first();
        $arDirectBal = 0.00;
        if ($arDirectCoa) {
            $arLine = (clone $cumulativeQuery)->where('chart_of_account_id', $arDirectCoa->id)
                ->selectRaw('SUM(debit) - SUM(credit) as bal')->first();
            $arDirectBal = max(0, (float) ($arLine->bal ?? 0));
        }

        $codClearingCoa = ChartOfAccount::where('account_code', '1120')->first();
        $codClearingBal = 0.00;
        if ($codClearingCoa) {
            $codLine = (clone $cumulativeQuery)->where('chart_of_account_id', $codClearingCoa->id)
                ->selectRaw('SUM(debit) - SUM(credit) as bal')->first();
            $codClearingBal = max(0, (float) ($codLine->bal ?? 0));
        }

        $arBal = round($arDirectBal + $codClearingBal, 2);

        // Accounts Payable (2010)
        $apCoa = ChartOfAccount::where('account_code', '2010')->first();
        $apBal = 0.00;
        if ($apCoa) {
            $apLine = (clone $cumulativeQuery)->where('chart_of_account_id', $apCoa->id)
                ->selectRaw('SUM(credit) - SUM(debit) as bal')->first();
            $apBal = max(0, (float) ($apLine->bal ?? 0));
        }

        // Cash & Liquid Assets (1010, 1020, 1030)
        $liquidCoas = ChartOfAccount::whereIn('account_code', ['1010', '1020', '1030'])->pluck('id');
        $liquidLine = (clone $cumulativeQuery)->whereIn('chart_of_account_id', $liquidCoas)
            ->selectRaw('SUM(debit) - SUM(credit) as bal')->first();
        $totalLiquidCash = max(0, (float) ($liquidLine->bal ?? 0));

        // Merchandise Inventory (1200)
        $invCoa = ChartOfAccount::where('account_code', '1200')->first();
        $inventoryAssetVal = 0.00;
        if ($invCoa) {
            $invLine = (clone $cumulativeQuery)->where('chart_of_account_id', $invCoa->id)
                ->selectRaw('SUM(debit) - SUM(credit) as bal')->first();
            $inventoryAssetVal = max(0, (float) ($invLine->bal ?? 0));
        }

        // 7. Expense Breakdown by Category
        $expenseBreakdown = (clone $periodLineQuery)
            ->whereIn('chart_of_account_id', $expenseAccounts)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->select('chart_of_accounts.account_name', 'chart_of_accounts.account_code')
            ->selectRaw('SUM(journal_entry_lines.debit - journal_entry_lines.credit) as total_amount')
            ->groupBy('chart_of_accounts.account_name', 'chart_of_accounts.account_code')
            ->orderByDesc('total_amount')
            ->get();

        // 7b. Revenue Breakdown by Channel / Source (4010, 4020, 4030, 4090, 4095)
        $onlineRevLine = (clone $periodLineQuery)->whereHas('account', fn($q) => $q->where('account_code', '4010'))->selectRaw('SUM(credit - debit) as amt')->first();
        $posRevLine = (clone $periodLineQuery)->whereHas('account', fn($q) => $q->where('account_code', '4020'))->selectRaw('SUM(credit - debit) as amt')->first();
        $shippingRevLine = (clone $periodLineQuery)->whereHas('account', fn($q) => $q->where('account_code', '4030'))->selectRaw('SUM(credit - debit) as amt')->first();
        $discountLine = (clone $periodLineQuery)->whereHas('account', fn($q) => $q->where('account_code', '4090'))->selectRaw('SUM(debit - credit) as amt')->first();
        $returnLine = (clone $periodLineQuery)->whereHas('account', fn($q) => $q->where('account_code', '4095'))->selectRaw('SUM(debit - credit) as amt')->first();

        $revenueBreakdown = [
            'online_sales' => max(0, round((float) ($onlineRevLine->amt ?? 0), 2)),
            'pos_sales' => max(0, round((float) ($posRevLine->amt ?? 0), 2)),
            'shipping_income' => max(0, round((float) ($shippingRevLine->amt ?? 0), 2)),
            'discounts' => max(0, round((float) ($discountLine->amt ?? 0), 2)),
            'returns' => max(0, round((float) ($returnLine->amt ?? 0), 2)),
        ];

        // 7c. Receivables & Payables Snapshot in Period
        $collectedInPeriod = (float) CustomerPayment::whereBetween('payment_date', [$startDate->toDateString(), $endDate->toDateString()])->sum('amount');
        $disbursedInPeriod = (float) SupplierPayment::whereBetween('payment_date', [$startDate->toDateString(), $endDate->toDateString()])->sum('amount');

        // 8. Trend data (Grouped by date)
        $dailyTrends = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('journal_entries.status', 'posted')
            ->whereBetween('journal_entries.entry_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->where(function ($sub) {
                $sub->whereNull('journal_entries.source_module')
                    ->orWhere('journal_entries.source_module', '!=', 'FISCAL_YEAR_CLOSE');
            })
            ->select('journal_entries.entry_date')
            ->selectRaw("SUM(CASE WHEN chart_of_accounts.account_type = 'revenue' THEN (journal_entry_lines.credit - journal_entry_lines.debit) ELSE 0 END) as daily_revenue")
            ->selectRaw("SUM(CASE WHEN chart_of_accounts.account_type = 'cogs' THEN (journal_entry_lines.debit - journal_entry_lines.credit) ELSE 0 END) as daily_cogs")
            ->selectRaw("SUM(CASE WHEN chart_of_accounts.account_type = 'expense' THEN (journal_entry_lines.debit - journal_entry_lines.credit) ELSE 0 END) as daily_expense")
            ->groupBy('journal_entries.entry_date')
            ->orderBy('journal_entries.entry_date', 'asc')
            ->get()
            ->map(function ($row) {
                $rev = (float) $row->daily_revenue;
                $cogs = (float) $row->daily_cogs;
                $exp = (float) $row->daily_expense;
                $gross = $rev - $cogs;
                $net = $gross - $exp;
                return [
                    'date' => $row->entry_date,
                    'revenue' => round($rev, 2),
                    'cogs' => round($cogs, 2),
                    'expense' => round($exp, 2),
                    'total_cost' => round($cogs + $exp, 2),
                    'gross_profit' => round($gross, 2),
                    'net_profit' => round($net, 2),
                ];
            });

        // 9. Bank Accounts snapshot
        $bankAccounts = BankAccount::with('chartOfAccount')->where('is_active', true)->get();

        // 10. Recent Journal Entries (8)
        $recentEntries = JournalEntry::with('lines.account')
            ->orderBy('entry_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(8)
            ->get();

        return response()->json([
            'success' => true,
            'period' => [
                'from' => $startDate->toDateString(),
                'to' => $endDate->toDateString(),
            ],
            'kpis' => [
                'gross_revenue' => round($grossRevenue, 2),
                'discounts' => round($revenueDiscounts, 2),
                'net_revenue' => round($netRevenue, 2),
                'cogs' => round($totalCogs, 2),
                'gross_profit' => round($grossProfit, 2),
                'gross_margin_percent' => $grossMargin,
                'operating_expenses' => round($totalOpex, 2),
                'net_profit' => round($netProfit, 2),
                'net_margin_percent' => $netMargin,
                'accounts_receivable' => round($arBal, 2),
                'accounts_receivable_direct' => round($arDirectBal, 2),
                'courier_cod_clearing' => round($codClearingBal, 2),
                'accounts_payable' => round($apBal, 2),
                'liquid_cash_and_bank' => round($totalLiquidCash, 2),
                'inventory_valuation' => round($inventoryAssetVal, 2),
                'collected_in_period' => round($collectedInPeriod, 2),
                'disbursed_in_period' => round($disbursedInPeriod, 2),
            ],
            'revenue_breakdown' => $revenueBreakdown,
            'expense_breakdown' => $expenseBreakdown,
            'daily_trends' => $dailyTrends,
            'bank_accounts' => $bankAccounts,
            'recent_entries' => $recentEntries,
        ]);
    }

    /**
     * 2. Chart of Accounts Tree & Balances
     */
    public function accounts(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        $query = ChartOfAccount::query();

        if ($request->filled('account_type')) {
            $query->where('account_type', $request->input('account_type'));
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $accounts = $query->orderBy('account_code', 'asc')->get();

        // Compute balances for all accounts
        $accountsWithBalance = $accounts->map(function ($account) {
            return [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'account_name' => $account->account_name,
                'account_type' => $account->account_type,
                'parent_id' => $account->parent_id,
                'is_system' => $account->is_system,
                'is_active' => $account->is_active,
                'description' => $account->description,
                'balance' => round($account->balance, 2),
                'normal_balance' => $account->isNormalDebit() ? 'Debit' : 'Credit',
            ];
        });

        return response()->json([
            'success' => true,
            'accounts' => $accountsWithBalance,
        ]);
    }

    /**
     * 3. Create Custom Chart of Account
     */
    public function storeAccount(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'account_code' => 'required|string|max:20|unique:chart_of_accounts,account_code',
            'account_name' => 'required|string|max:150',
            'account_type' => 'required|in:asset,liability,equity,revenue,cogs,expense',
            'parent_id' => 'nullable|exists:chart_of_accounts,id',
            'description' => 'nullable|string|max:255',
        ]);

        $account = ChartOfAccount::create([
            'account_code' => $validated['account_code'],
            'account_name' => $validated['account_name'],
            'account_type' => $validated['account_type'],
            'parent_id' => $validated['parent_id'] ?? null,
            'description' => $validated['description'] ?? null,
            'is_system' => false,
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Account created successfully.',
            'account' => $account,
        ], 201);
    }

    /**
     * 4. General Ledger with Filterable Entries
     */
    public function ledger(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        $query = JournalEntry::with([
            'lines.account',
            'createdByUser',
            'reversalEntry:id,entry_number,entry_date,reference_number',
            'reversedByEntry:id,entry_number,entry_date,reference_number',
        ]);

        // Reference type filter
        if ($request->filled('reference_type') && $request->input('reference_type') !== 'all') {
            $query->where('reference_type', $request->input('reference_type'));
        }

        // Search
        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('entry_number', 'LIKE', "%{$search}%")
                  ->orWhere('narration', 'LIKE', "%{$search}%")
                  ->orWhere('reference_number', 'LIKE', "%{$search}%")
                  ->orWhereHas('lines', function ($lineQuery) use ($search) {
                      $lineQuery->where('memo', 'LIKE', "%{$search}%");
                  });
            });
        }

        // Account filter
        if ($request->filled('chart_of_account_id')) {
            $coaId = (int) $request->input('chart_of_account_id');
            $query->whereHas('lines', function ($lineQ) use ($coaId) {
                $lineQ->where('chart_of_account_id', $coaId);
            });
        } elseif ($request->filled('account_code')) {
            $code = $request->input('account_code');
            $query->whereHas('lines.account', function ($lineQ) use ($code) {
                $lineQ->where('account_code', $code);
            });
        }

        // Date range
        if ($request->filled('date_from')) {
            $query->where('entry_date', '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->where('entry_date', '<=', $request->input('date_to'));
        }

        // Status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = min(100, max(10, (int) $request->input('per_page', 20)));
        $entries = $query->orderBy('entry_date', 'desc')->orderBy('id', 'desc')->paginate($perPage);

        // Calculate total debits and credits across entire filtered set
        $unpaginatedQuery = clone $query;
        $unpaginatedQuery->getQuery()->orders = null;
        $filteredEntryIds = $unpaginatedQuery->pluck('id');
        $totalDebit = (float) JournalEntryLine::whereIn('journal_entry_id', $filteredEntryIds)->sum('debit');
        $totalCredit = (float) JournalEntryLine::whereIn('journal_entry_id', $filteredEntryIds)->sum('credit');

        return response()->json([
            'success' => true,
            'entries' => $entries,
            'summary' => [
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'is_balanced' => round($totalDebit, 2) === round($totalCredit, 2),
            ],
        ]);
    }

    /**
     * 5. Post Manual Journal Entry
     */
    public function createJournalEntry(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'entry_date' => 'required|date',
            'narration' => 'required|string|max:500',
            'reference_number' => 'nullable|string|max:100',
            'lines' => 'required|array|min:2',
            'lines.*.chart_of_account_id' => 'nullable|exists:chart_of_accounts,id',
            'lines.*.account_code' => 'nullable|string|exists:chart_of_accounts,account_code',
            'lines.*.debit' => 'required|numeric|min:0',
            'lines.*.credit' => 'required|numeric|min:0',
            'lines.*.memo' => 'nullable|string|max:255',
        ]);

        try {
            $totalAmount = round(collect($validated['lines'])->sum(fn ($l) => (float) ($l['debit'] ?? 0)), 2);
            $requiresApproval = $request->boolean('submit_for_approval')
                || $totalAmount >= ErpControlService::MANUAL_JE_APPROVAL_THRESHOLD;

            $header = [
                'entry_date' => $validated['entry_date'],
                'narration' => $validated['narration'],
                'reference_type' => 'Manual',
                'reference_number' => $validated['reference_number'] ?? null,
                'source_module' => $requiresApproval ? 'MANUAL_PENDING_APPROVAL' : 'MANUAL',
                'created_by_user_id' => $request->user()?->id,
                'status' => $requiresApproval ? 'draft' : 'posted',
            ];

            $journalEntry = AccountingService::postJournalEntry($header, $validated['lines']);

            if ($requiresApproval) {
                \App\Models\AuditLog::log(
                    $request->user(),
                    'accounting.manual_je_submitted_for_approval',
                    'JournalEntry',
                    $journalEntry->id,
                    "Manual Journal Entry {$journalEntry->entry_number} (৳" . number_format($totalAmount, 2) . ") queued for checker approval."
                );
                AdminNotificationService::send(
                    'erp_approval',
                    "Manual JE Pending Approval: {$journalEntry->entry_number}",
                    "Amount ৳" . number_format($totalAmount, 2) . " exceeds auto-post threshold and requires checker sign-off.",
                    '/admin/accounting/controls',
                    ['journal_entry_id' => $journalEntry->id, 'amount' => $totalAmount],
                    'warning',
                    'accounting.approve'
                );

                return response()->json([
                    'success' => true,
                    'requires_approval' => true,
                    'message' => "Journal Entry {$journalEntry->entry_number} queued for checker approval (≥ ৳" . number_format(ErpControlService::MANUAL_JE_APPROVAL_THRESHOLD, 0) . ").",
                    'entry' => $journalEntry,
                ], 202);
            }

            return response()->json([
                'success' => true,
                'requires_approval' => false,
                'message' => "Journal Entry {$journalEntry->entry_number} posted successfully.",
                'entry' => $journalEntry,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 5b. Reverse an eligible posted Manual Journal Entry
     */
    public function reverseJournalEntry(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? "rev_manual_je:{$id}:" . trim((string) $rawIdemKey) : null;

        try {
            return IdempotencyService::run(
                $scopedIdemKey,
                ['journal_entry_id' => $id, ...$validated],
                function () use ($request, $id, $validated) {
                    $entry = JournalEntry::findOrFail($id);
                    $reversal = AccountingService::reverseManualJournalEntry(
                        $entry,
                        $validated['reason'],
                        $request->user()->id,
                        $validated['reversal_date'] ?? null
                    );

                    return response()->json([
                        'success' => true,
                        'message' => "Entry {$entry->entry_number} reversed via {$reversal->entry_number}.",
                        'reversal_entry' => $reversal,
                        'original_entry' => $entry->fresh(['lines.account', 'reversalEntry:id,entry_number,entry_date']),
                    ], 201);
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
     * 6. Accounts Receivable (Customer Dues & Aging)
     */
    public function receivables(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        // Orders with potential unpaid receivable balances (exclude cancelled and fully refunded orders;
        // partially refunded orders with positive outstanding balances remain eligible).
        $orders = Order::whereNotIn('order_status', ['cancelled', 'refunded'])
            ->whereNotIn('payment_status', ['paid', 'refunded'])
            ->with(['user', 'items'])
            ->orderBy('created_at', 'desc')
            ->get();

        $now = Carbon::now();
        $aging = [
            'current' => 0.00,  // 0 - 30 days
            'days_31_60' => 0.00,
            'days_61_90' => 0.00,
            'days_90_plus' => 0.00,
            'total_receivable' => 0.00,
        ];

        $activeDues = $orders->map(function ($order) use ($now) {
            $grossTotal = round((float) $order->total_amount, 2);
            $nonCashCredited = round((float) ($order->non_cash_credited_amount ?? 0), 2);
            $effectiveCollectible = (float) $order->effective_collectible_total;
            $paidAmount = round((float) $order->paid_amount, 2);
            $dueAmount = (float) $order->outstanding_balance;
            $daysOverdue = (int) $order->created_at->diffInDays($now);

            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'customer_phone' => $order->customer_phone,
                'order_date' => $order->created_at->toDateString(),
                'days_open' => $daysOverdue,
                'total_amount' => $grossTotal,
                'non_cash_credited_amount' => $nonCashCredited,
                'effective_collectible_total' => $effectiveCollectible,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'payment_status' => $order->payment_status,
                'order_status' => $order->order_status,
            ];
        })->filter(fn ($o) => $o['due_amount'] > 0)->values();

        foreach ($activeDues as $dueOrder) {
            $dueAmount = (float) $dueOrder['due_amount'];
            $daysOverdue = (int) $dueOrder['days_open'];

            if ($daysOverdue <= 30) {
                $aging['current'] += $dueAmount;
            } elseif ($daysOverdue <= 60) {
                $aging['days_31_60'] += $dueAmount;
            } elseif ($daysOverdue <= 90) {
                $aging['days_61_90'] += $dueAmount;
            } else {
                $aging['days_90_plus'] += $dueAmount;
            }
            $aging['total_receivable'] += $dueAmount;
        }

        $totalInvoiced = round((float) $activeDues->sum('effective_collectible_total'), 2);
        $totalCollected = round((float) $activeDues->sum('paid_amount'), 2);
        $totalDue = round($aging['total_receivable'], 2);
        $collectionRate = ($totalInvoiced > 0) ? round(($totalCollected / $totalInvoiced) * 100, 1) : 0;
        $dueSoon = round($aging['current'], 2);
        $overdue = round($aging['days_31_60'] + $aging['days_61_90'] + $aging['days_90_plus'], 2);

        // Recent customer payments
        $recentPayments = CustomerPayment::with(['order', 'bankAccount', 'createdByUser'])
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(15)
            ->get();

        return response()->json([
            'success' => true,
            'summary' => [
                'total_invoiced' => $totalInvoiced,
                'total_collected' => $totalCollected,
                'total_due' => $totalDue,
                'collection_rate_percent' => $collectionRate,
                'due_soon' => $dueSoon,
                'overdue' => $overdue,
            ],
            'aging' => [
                'current' => round($aging['current'], 2),
                'days_31_60' => round($aging['days_31_60'], 2),
                'days_61_90' => round($aging['days_61_90'], 2),
                'days_90_plus' => round($aging['days_90_plus'], 2),
                'total' => round($aging['total_receivable'], 2),
            ],
            'receivables' => $activeDues,
            'recent_payments' => $recentPayments,
        ]);
    }

    /**
     * 7. Record Customer Payment Settlement
     */
    public function recordCustomerPayment(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'order_id' => 'required|exists:orders,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|max:50',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'payment_date' => 'required|date',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? 'custpay:' . trim((string) $rawIdemKey) : null;

        try {
            return \App\Services\IdempotencyService::run(
                $scopedIdemKey,
                $validated,
                function () use ($request, $validated) {
                    return DB::transaction(function () use ($request, $validated) {
                        \App\Services\PeriodLockGuard::assertOpen($validated['payment_date']);
                        $order = Order::where('id', $validated['order_id'])->lockForUpdate()->firstOrFail();
                    $requestedAmount = round((float) $validated['amount'], 2);
                    $outstanding = round((float) $order->outstanding_balance, 2);

                    if ($order->order_status === 'cancelled' || $order->payment_status === 'refunded') {
                        return response()->json([
                            'message' => "Cannot record customer payment for a {$order->order_status} or refunded order.",
                        ], 422);
                    }

                    if ((float) $order->total_amount > 0 && ($outstanding <= 0 || $requestedAmount > ($outstanding + 0.01))) {
                        return response()->json([
                            'message' => $outstanding <= 0
                                ? "Order #{$order->order_number} is already fully paid."
                                : "Payment amount (৳{$requestedAmount}) exceeds remaining outstanding balance (৳{$outstanding}).",
                        ], 422);
                    }

                    $paymentNumber = \App\Services\DocumentSequenceService::nextCustomerPaymentNumber();

                    $payment = CustomerPayment::create([
                        'payment_number' => $paymentNumber,
                        'order_id' => $order->id,
                        'user_id' => $order->user_id,
                        'amount' => $requestedAmount,
                        'payment_method' => $validated['payment_method'],
                        'bank_account_id' => $validated['bank_account_id'] ?? null,
                        'payment_date' => $validated['payment_date'],
                        'reference_number' => $validated['reference_number'] ?? null,
                        'notes' => $validated['notes'] ?? null,
                        'created_by_user_id' => $request->user()?->id,
                    ]);

                    $ledgerNote = trim((!empty($validated['notes']) ? $validated['notes'] . ' ' : '') . "[Voucher: {$paymentNumber}]");

                    // Record in normalized payment ledger without firing OrderPaymentObserver
                    // so postCustomerPayment() posts the single authoritative GL journal entry.
                    \App\Models\OrderPayment::withoutEvents(function () use ($order, $validated, $requestedAmount, $paymentNumber, $ledgerNote, $request) {
                        $type = ((float) $order->paid_amount + $requestedAmount >= (float) $order->total_amount)
                            ? 'full_payment'
                            : 'partial_payment';

                        $order->payments()->create([
                            'payment_number' => \App\Models\OrderPayment::generatePaymentNumber(),
                            'payment_method' => $validated['payment_method'],
                            'provider' => 'manual',
                            'transaction_id' => !empty($validated['reference_number']) ? $validated['reference_number'] : $paymentNumber,
                            'amount' => $requestedAmount,
                            'currency' => 'BDT',
                            'status' => 'completed',
                            'type' => $type,
                            'collected_at' => $validated['payment_date'] ?? now(),
                            'notes' => $ledgerNote,
                            'created_by_user_id' => $request->user()?->id,
                        ]);
                    });

                    $journalEntry = AccountingService::postCustomerPayment($payment);
                    $order->refresh();

                    return response()->json([
                        'success' => true,
                        'message' => "Payment of ৳{$payment->amount} recorded for Order #{$order->order_number}.",
                        'payment' => $payment->load('bankAccount'),
                        'order' => $order->load('salesInvoice'),
                        'journal_entry' => $journalEntry,
                    ], 201);
                });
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
     * 8. Accounts Payable (Authoritative Supplier Bills, Advances & Aging)
     */
    public function payables(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        $bills = SupplierInvoice::with(['purchaseOrder', 'vendor', 'items.goodsReceipt'])
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->orderBy('due_date', 'asc')
            ->orderBy('id', 'desc')
            ->get();

        $now = Carbon::now();
        $aging = [
            'current' => 0.00,
            'days_31_60' => 0.00,
            'days_61_90' => 0.00,
            'days_90_plus' => 0.00,
            'total_payable' => 0.00,
        ];

        $openPayables = $bills->filter(fn (SupplierInvoice $bill) => $bill->due_amount > 0)
            ->map(function (SupplierInvoice $bill) use ($now, &$aging) {
                $dueAmount = $bill->due_amount;
                $invDate = Carbon::parse($bill->invoice_date ?: $bill->created_at);
                $dueDate = Carbon::parse($bill->due_date ?: $invDate);
                $daysOpen = (int) $invDate->diffInDays($now);
                $daysPastDue = $dueDate->isPast() ? (int) $dueDate->diffInDays($now) : 0;

                if ($daysOpen <= 30) {
                    $aging['current'] += $dueAmount;
                } elseif ($daysOpen <= 60) {
                    $aging['days_31_60'] += $dueAmount;
                } elseif ($daysOpen <= 90) {
                    $aging['days_61_90'] += $dueAmount;
                } else {
                    $aging['days_90_plus'] += $dueAmount;
                }
                $aging['total_payable'] += $dueAmount;

                $grnRefs = $bill->items->pluck('goodsReceipt.receipt_number')->filter()->unique()->values()->implode(', ');

                return [
                    'id' => $bill->id,
                    'invoice_number' => $bill->invoice_number,
                    'vendor_invoice_number' => $bill->vendor_invoice_number,
                    'receipt_number' => $grnRefs ?: $bill->invoice_number,
                    'po_number' => $bill->purchaseOrder?->po_number,
                    'purchase_order_id' => $bill->purchase_order_id,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $bill->vendor?->company_name ?: $bill->vendor?->name,
                    'bill_type' => $bill->bill_type,
                    'status' => $bill->status,
                    'invoice_date' => $invDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'received_date' => $invDate->toDateString(),
                    'days_open' => $daysOpen,
                    'days_past_due' => $daysPastDue,
                    'total_amount' => round((float) $bill->total_amount, 2),
                    'paid_amount' => round((float) $bill->paid_amount, 2),
                    'credited_amount' => round((float) $bill->credited_amount, 2),
                    'due_amount' => $dueAmount,
                ];
            })
            ->values();

        $totalBilled = round((float) $bills->sum(fn (SupplierInvoice $b) => (float) $b->total_amount + (float) ($b->debit_adjustment_amount ?? 0)), 2);
        $totalPaid = round((float) $bills->sum('paid_amount'), 2);
        $totalDue = round($aging['total_payable'], 2);
        $disbursementRate = ($totalBilled > 0) ? round(($totalPaid / $totalBilled) * 100, 1) : 0;
        $dueSoon = round((float) $openPayables->where('days_past_due', 0)->sum('due_amount'), 2);
        $overdue = round((float) $openPayables->where('days_past_due', '>', 0)->sum('due_amount'), 2);

        $allPostedAdvances = SupplierPayment::where('payment_type', 'advance')
            ->where('status', 'posted')
            ->get();

        $advances = SupplierPayment::with(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'createdByUser'])
            ->where('payment_type', 'advance')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $unappliedAdvances = round((float) $allPostedAdvances->sum('unapplied_amount'), 2);

        $openGrni = round((float) GoodsReceipt::where('status', 'posted')
            ->with('items')
            ->get()
            ->sum(fn (GoodsReceipt $g) => $g->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost)), 2);

        $glApBalance = $this->computeCoaNetBalance('2010', false);
        $glAdvanceBalance = $this->computeCoaNetBalance('1150', true);
        $glVendorClaimsBalance = $this->computeCoaNetBalance('1155', true);

        $openReturnClaims = \App\Models\PurchaseReturn::whereIn('status', ['dispatched', 'settled'])
            ->where('unsettled_claim_amount', '>', 0)
            ->get(['vendor_id', 'unsettled_claim_amount']);
        $openAdjClaims = \App\Models\SupplierAdjustment::where('status', 'posted')
            ->where('adjustment_type', 'debit_note')
            ->where('unsettled_claim_amount', '>', 0)
            ->get(['vendor_id', 'unsettled_claim_amount']);

        $openVendorClaims = round(
            (float) $openReturnClaims->sum('unsettled_claim_amount')
            + (float) $openAdjClaims->sum('unsettled_claim_amount'),
            2
        );

        $recentPayments = SupplierPayment::with(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry', 'createdByUser'])
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(30)
            ->get();

        $vendors = Vendor::select('id', 'name', 'company_name', 'vendor_code', 'email', 'phone', 'status')
            ->orderBy('company_name')
            ->get()
            ->map(function (Vendor $v) use ($openPayables, $allPostedAdvances, $openReturnClaims, $openAdjClaims) {
                $apDue = round((float) $openPayables->where('vendor_id', $v->id)->sum('due_amount'), 2);
                $unappliedAdv = round((float) $allPostedAdvances->where('vendor_id', $v->id)->sum('unapplied_amount'), 2);
                $vendorClaims = round(
                    (float) $openReturnClaims->where('vendor_id', $v->id)->sum('unsettled_claim_amount')
                    + (float) $openAdjClaims->where('vendor_id', $v->id)->sum('unsettled_claim_amount'),
                    2
                );
                return [
                    'id' => $v->id,
                    'name' => $v->name,
                    'company_name' => $v->company_name,
                    'vendor_code' => $v->vendor_code,
                    'email' => $v->email,
                    'phone' => $v->phone,
                    'status' => $v->status,
                    'open_ap_due' => $apDue,
                    'unapplied_advances' => $unappliedAdv,
                    'open_vendor_claims' => $vendorClaims,
                    'net_supplier_position' => round($apDue - $unappliedAdv - $vendorClaims, 2),
                ];
            });

        return response()->json([
            'success' => true,
            'summary' => [
                'total_billed' => $totalBilled,
                'total_paid' => $totalPaid,
                'total_due' => $totalDue,
                'disbursement_rate_percent' => $disbursementRate,
                'due_soon' => $dueSoon,
                'overdue' => $overdue,
                'unapplied_advances' => $unappliedAdvances,
                'open_grni' => $openGrni,
                'open_vendor_claims' => $openVendorClaims,
                'gl_ap_balance' => $glApBalance,
                'gl_advance_balance' => $glAdvanceBalance,
                'gl_vendor_claims_balance' => $glVendorClaimsBalance,
                'ap_variance' => round(abs($glApBalance - $totalDue), 2),
            ],
            'aging' => [
                'current' => round($aging['current'], 2),
                'days_31_60' => round($aging['days_31_60'], 2),
                'days_61_90' => round($aging['days_61_90'], 2),
                'days_90_plus' => round($aging['days_90_plus'], 2),
                'total' => round($aging['total_payable'], 2),
            ],
            'payables' => $openPayables,
            'advances' => $advances,
            'recent_payments' => $recentPayments,
            'vendors' => $vendors,
        ]);
    }

    /**
     * 8b. P2P End-to-End Workbench, Reconciliation & Exception Audit (Stage 5.5)
     */
    public function p2pWorkbench(Request $request, \App\Services\P2PWorkbenchService $workbenchService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        $vendorId = $request->filled('vendor_id') ? (int) $request->input('vendor_id') : null;
        $search = $request->filled('search') ? (string) $request->input('search') : null;

        return response()->json($workbenchService->build($vendorId, $search));
    }

    /**
     * 9. Record Supplier Payment Settle or Advance (Authoritative Stage 5.3 Wrapper)
     */
    public function recordSupplierPayment(Request $request, SupplierPaymentService $paymentService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'payment_type' => 'nullable|in:bill_settlement,advance',
            'supplier_invoice_id' => 'nullable|exists:supplier_invoices,id',
            'purchase_order_id' => 'nullable|exists:purchase_orders,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|max:50',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'payment_date' => 'required|date',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
            'auto_post' => 'nullable|boolean',
            'requires_approval' => 'nullable|boolean',
            'allocations' => 'nullable|array',
            'allocations.*.supplier_invoice_id' => 'required|exists:supplier_invoices,id',
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        if (empty($validated['allocations']) && !empty($validated['supplier_invoice_id'])) {
            $validated['allocations'] = [[
                'supplier_invoice_id' => (int) $validated['supplier_invoice_id'],
                'amount' => round((float) $validated['amount'], 2),
            ]];
        }

        $paymentType = $validated['payment_type'] ?? (!empty($validated['allocations']) ? 'bill_settlement' : null);
        if ($paymentType === null) {
            return response()->json([
                'message' => "Bill allocations are required to settle Accounts Payable (2010), or set payment_type='advance' to record a Supplier Advance (1150).",
            ], 422);
        }
        $validated['payment_type'] = $paymentType;

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? 'suppay:' . trim((string) $rawIdemKey) : null;

        try {
            return IdempotencyService::run(
                $scopedIdemKey,
                $validated,
                function () use ($request, $validated, $paymentService) {
                    $payment = $paymentService->create($validated, $request->user());
                    return response()->json([
                        'success' => true,
                        'message' => "Payment {$payment->payment_number} (৳{$payment->amount}) recorded successfully.",
                        'payment' => $payment,
                        'supplier_payment' => $payment,
                        'journal_entry' => $payment->journalEntry,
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

    private function computeCoaNetBalance(string $accountCode, bool $normalDebit = true): float
    {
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
    }

    /**
     * 10. Bank & Cash Accounts Register
     */
    public function banking(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage');

        // Always sync balances before viewing
        AccountingService::syncBankBalances();

        $bankAccounts = BankAccount::with('chartOfAccount')->get();

        $totalCash = $bankAccounts->where('account_type', 'cash')->sum('current_balance');
        $totalBank = $bankAccounts->where('account_type', 'bank')->sum('current_balance');
        $totalMfs = $bankAccounts->where('account_type', 'mfs')->sum('current_balance');

        // Recent cash & bank ledger movements
        $coaIds = $bankAccounts->pluck('chart_of_account_id')->filter()->values();
        $recentTransactions = JournalEntryLine::with(['journalEntry', 'account'])
            ->whereIn('chart_of_account_id', $coaIds)
            ->whereHas('journalEntry', function ($q) {
                $q->where('status', 'posted');
            })
            ->orderBy('id', 'desc')
            ->limit(25)
            ->get();

        return response()->json([
            'success' => true,
            'accounts' => $bankAccounts,
            'summary' => [
                'total_cash' => round((float) $totalCash, 2),
                'total_bank' => round((float) $totalBank, 2),
                'total_mfs' => round((float) $totalMfs, 2),
                'total_liquidity' => round((float) ($totalCash + $totalBank + $totalMfs), 2),
            ],
            'recent_transactions' => $recentTransactions,
        ]);
    }

    /**
     * 11. Internal Bank/Cash Transfer
     */
    public function transfer(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage');

        $validated = $request->validate([
            'from_bank_account_id' => 'required|exists:bank_accounts,id',
            'to_bank_account_id' => 'required|exists:bank_accounts,id|different:from_bank_account_id',
            'amount' => 'required|numeric|min:0.01',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $from = BankAccount::findOrFail($validated['from_bank_account_id']);
        $to = BankAccount::findOrFail($validated['to_bank_account_id']);

        try {
            $journalEntry = AccountingService::postFundTransfer(
                $from,
                $to,
                (float) $validated['amount'],
                $validated['reference_number'] ?? '',
                $validated['notes'] ?? '',
                $request->user()
            );

            return response()->json([
                'success' => true,
                'message' => "Transferred \${$validated['amount']} from {$from->account_name} to {$to->account_name}.",
                'journal_entry' => $journalEntry,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * 12. Formal Financial Statements (P&L, Balance Sheet, Cash Flow, Trial Balance)
     */
    public function reports(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');
        [$startDate, $endDate] = $this->getDateRange($request);
        $compare = $request->input('compare');

        return response()->json($reportingService->buildStatements($startDate, $endDate, $compare));
    }

    /**
     * 12b. General Ledger Account Activity Report (Opening -> Activity -> Running Closing Balance)
     */
    public function accountLedger(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');
        [$startDate, $endDate] = $this->getDateRange($request);
        $accountCode = $request->input('account_code');

        return response()->json($reportingService->buildAccountLedgerActivity($accountCode, $startDate, $endDate));
    }

    /**
     * 12c. Inventory Valuation & FIFO Profitability Report
     */
    public function inventoryProfitability(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view', 'inventory.valuation');
        [$startDate, $endDate] = $this->getDateRange($request);

        return response()->json($reportingService->buildInventoryValuationAndProfitability($startDate, $endDate));
    }

    /**
     * 12d. Expense Analytics Report (COA + Bank Attribution)
     */
    public function expenseAnalytics(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view', 'expenses.view');
        [$startDate, $endDate] = $this->getDateRange($request);

        return response()->json($reportingService->buildExpenseAnalytics($startDate, $endDate));
    }

    /**
     * 12e. Supplier P2P & AP Aging Analytics Report
     */
    public function supplierAnalytics(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view', 'procurement.view');
        [$startDate, $endDate] = $this->getDateRange($request);

        return response()->json($reportingService->buildSupplierAnalytics($startDate, $endDate));
    }

    /**
     * 12f. Executive Management Intelligence Dashboard
     */
    public function executiveDashboard(Request $request, FinancialReportingService $reportingService): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');
        [$startDate, $endDate] = $this->getDateRange($request);

        return response()->json($reportingService->buildExecutiveDashboard($startDate, $endDate));
    }

    /**
     * 13. Export Financial Statement or Ledger to CSV
     */
    public function export(Request $request, FinancialReportingService $reportingService): StreamedResponse
    {
        $this->checkPermission($request, 'accounting.view', 'finance.reports_view');

        $reportType = $request->input('type', 'trial_balance');
        [$startDate, $endDate] = $this->getDateRange($request);
        $fileName = "accounting-{$reportType}-" . date('Y-m-d') . ".csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($reportType, $startDate, $endDate, $reportingService) {
            $handle = fopen('php://output', 'w');
            // Write UTF-8 BOM for Excel compatibility
            fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

            if ($reportType === 'ledger') {
                fputcsv($handle, ['Entry #', 'Date', 'Type', 'Reference #', 'Narration', 'Account Code', 'Account Name', 'Debit', 'Credit', 'Memo']);
                JournalEntryLine::with(['journalEntry', 'account'])
                    ->whereHas('journalEntry', function ($q) use ($startDate, $endDate) {
                        $q->where('status', 'posted')
                            ->whereBetween('entry_date', [$startDate->toDateString(), $endDate->toDateString()]);
                    })
                    ->orderBy('id')
                    ->chunk(200, function ($lines) use ($handle) {
                        foreach ($lines as $line) {
                            fputcsv($handle, [
                                CsvSanitizer::sanitize($line->journalEntry?->entry_number),
                                CsvSanitizer::sanitize($line->journalEntry?->entry_date?->toDateString()),
                                CsvSanitizer::sanitize($line->journalEntry?->reference_type),
                                CsvSanitizer::sanitize($line->journalEntry?->reference_number),
                                CsvSanitizer::sanitize($line->journalEntry?->narration),
                                CsvSanitizer::sanitize($line->account?->account_code),
                                CsvSanitizer::sanitize($line->account?->account_name),
                                number_format((float) $line->debit, 2, '.', ''),
                                number_format((float) $line->credit, 2, '.', ''),
                                CsvSanitizer::sanitize($line->memo),
                            ]);
                        }
                    });
            } elseif ($reportType === 'account_ledger') {
                $ledgerData = $reportingService->buildAccountLedgerActivity($request->input('account_code'), $startDate, $endDate);
                if (!empty($ledgerData['account_detail'])) {
                    $detail = $ledgerData['account_detail'];
                    fputcsv($handle, ['Account', "{$detail['account_code']} - {$detail['account_name']}", 'Opening Balance', number_format((float) $detail['opening_balance'], 2, '.', ''), 'Closing Balance', number_format((float) $detail['closing_balance'], 2, '.', '')]);
                    fputcsv($handle, ['Date', 'Entry #', 'Ref Type', 'Ref #', 'Narration', 'Debit', 'Credit', 'Running Balance']);
                    foreach ($detail['transactions'] as $txn) {
                        fputcsv($handle, [
                            CsvSanitizer::sanitize($txn['entry_date']),
                            CsvSanitizer::sanitize($txn['entry_number']),
                            CsvSanitizer::sanitize($txn['reference_type']),
                            CsvSanitizer::sanitize($txn['reference_number']),
                            CsvSanitizer::sanitize($txn['narration']),
                            number_format((float) $txn['debit'], 2, '.', ''),
                            number_format((float) $txn['credit'], 2, '.', ''),
                            number_format((float) $txn['running_balance'], 2, '.', ''),
                        ]);
                    }
                } else {
                    fputcsv($handle, ['Code', 'Account Name', 'Type', 'Opening', 'Period Debit', 'Period Credit', 'Closing']);
                    foreach ($ledgerData['accounts_summary'] as $row) {
                        fputcsv($handle, [
                            CsvSanitizer::sanitize($row['code']),
                            CsvSanitizer::sanitize($row['name']),
                            CsvSanitizer::sanitize(ucfirst((string) $row['type'])),
                            number_format((float) $row['opening_balance'], 2, '.', ''),
                            number_format((float) $row['period_debit'], 2, '.', ''),
                            number_format((float) $row['period_credit'], 2, '.', ''),
                            number_format((float) $row['closing_balance'], 2, '.', ''),
                        ]);
                    }
                }
            } elseif ($reportType === 'income_statement') {
                $pnl = $reportingService->buildStatements($startDate, $endDate)['income_statement'];
                fputcsv($handle, ['Section', 'Code', 'Account Name', 'Amount']);
                foreach ($pnl['revenue_lines'] as $r) {
                    fputcsv($handle, ['Revenue', CsvSanitizer::sanitize($r['code']), CsvSanitizer::sanitize($r['name']), number_format((float) $r['amount'], 2, '.', '')]);
                }
                foreach ($pnl['cogs_lines'] as $c) {
                    fputcsv($handle, ['COGS', CsvSanitizer::sanitize($c['code']), CsvSanitizer::sanitize($c['name']), number_format((float) $c['amount'], 2, '.', '')]);
                }
                foreach ($pnl['expense_lines'] as $e) {
                    fputcsv($handle, ['Expense', CsvSanitizer::sanitize($e['code']), CsvSanitizer::sanitize($e['name']), number_format((float) $e['amount'], 2, '.', '')]);
                }
                fputcsv($handle, ['Net Income', '', '', number_format((float) $pnl['net_income'], 2, '.', '')]);
            } else {
                $statements = $reportingService->buildStatements($startDate, $endDate);
                $tb = $statements['trial_balance'];
                fputcsv($handle, ['Account Code', 'Account Name', 'Classification', 'Debit', 'Credit']);
                foreach ($tb['accounts'] as $acc) {
                    fputcsv($handle, [
                        CsvSanitizer::sanitize($acc['code']),
                        CsvSanitizer::sanitize($acc['name']),
                        CsvSanitizer::sanitize(ucfirst((string) $acc['type'])),
                        number_format((float) $acc['ending_debit'], 2, '.', ''),
                        number_format((float) $acc['ending_credit'], 2, '.', ''),
                    ]);
                }
                fputcsv($handle, [
                    'TOTAL',
                    '',
                    '',
                    number_format((float) $tb['total_debit'], 2, '.', ''),
                    number_format((float) $tb['total_credit'], 2, '.', ''),
                ]);
            }

            fclose($handle);
        }, 200, $headers);
    }
}
