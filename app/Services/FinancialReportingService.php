<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\JournalEntryLine;
use App\Models\PurchaseReturn;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinancialReportingService
{
    /**
     * Resolve all liquid Cash & Bank Chart of Account IDs (1010/1020/1030 + bank_accounts links).
     */
    public function getCashAccountIds(): Collection
    {
        $ids = ChartOfAccount::whereIn('account_code', ['1010', '1020', '1030'])->pluck('id');

        if (Schema::hasTable('bank_accounts')) {
            $bankCoaIds = DB::table('bank_accounts')
                ->whereNotNull('chart_of_account_id')
                ->pluck('chart_of_account_id');
            $ids = $ids->merge($bankCoaIds);
        }

        return $ids->unique()->values();
    }

    /**
     * Build the four core GAAP financial statements for [startDate .. endDate],
     * optionally including period-over-period comparison ('previous_period' | 'previous_year').
     */
    public function buildStatements(Carbon $startDate, Carbon $endDate, ?string $compareMode = null): array
    {
        $statements = $this->computeCoreStatements($startDate, $endDate);

        if (in_array($compareMode, ['previous_period', 'previous_year'], true)) {
            if ($compareMode === 'previous_year') {
                $compStart = $startDate->copy()->subYear();
                $compEnd = $endDate->copy()->subYear();
            } else {
                $days = (int) $startDate->diffInDays($endDate) + 1;
                $compEnd = $startDate->copy()->subDay();
                $compStart = $compEnd->copy()->subDays($days - 1);
            }

            $prior = $this->computeCoreStatements($compStart, $compEnd);
            $curPnl = $statements['income_statement'];
            $priPnl = $prior['income_statement'];
            $curBs = $statements['balance_sheet'];
            $priBs = $prior['balance_sheet'];

            $delta = static function (float $current, float $previous): array {
                $diff = round($current - $previous, 2);
                $pct = abs($previous) >= 0.01 ? round(($diff / abs($previous)) * 100, 2) : null;
                return ['current' => $current, 'previous' => $previous, 'change' => $diff, 'change_percent' => $pct];
            };

            $statements['comparison'] = [
                'mode' => $compareMode,
                'period' => ['from' => $compStart->toDateString(), 'to' => $compEnd->toDateString()],
                'income_statement' => [
                    'total_revenue' => $delta($curPnl['total_revenue'], $priPnl['total_revenue']),
                    'total_cogs' => $delta($curPnl['total_cogs'], $priPnl['total_cogs']),
                    'gross_profit' => $delta($curPnl['gross_profit'], $priPnl['gross_profit']),
                    'total_expenses' => $delta($curPnl['total_expenses'], $priPnl['total_expenses']),
                    'net_income' => $delta($curPnl['net_income'], $priPnl['net_income']),
                ],
                'balance_sheet' => [
                    'total_assets' => $delta($curBs['total_assets'], $priBs['total_assets']),
                    'total_liabilities' => $delta($curBs['total_liabilities'], $priBs['total_liabilities']),
                    'total_equity' => $delta($curBs['total_equity'], $priBs['total_equity']),
                ],
            ];
        }

        return $statements;
    }

    /**
     * Build General Ledger Account Activity report (opening, chronological movements with running balance, closing).
     */
    public function buildAccountLedgerActivity(?string $accountCode, Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();

        // Account Summary Schedule (Opening -> Period Dr/Cr -> Closing) across all active accounts
        $openingRows = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<', $startStr)
            ->select('journal_entry_lines.chart_of_account_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as open_signed')
            ->groupBy('journal_entry_lines.chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');

        $periodRows = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.status', 'posted')
            ->whereBetween('journal_entries.entry_date', [$startStr, $endStr])
            ->select('journal_entry_lines.chart_of_account_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as p_dr, COALESCE(SUM(journal_entry_lines.credit), 0) as p_cr')
            ->groupBy('journal_entry_lines.chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');

        $accountsSummary = ChartOfAccount::orderBy('account_code')->get()->map(function ($acc) use ($openingRows, $periodRows) {
            $openSigned = (float) ($openingRows->get($acc->id)->open_signed ?? 0);
            $pDr = (float) ($periodRows->get($acc->id)->p_dr ?? 0);
            $pCr = (float) ($periodRows->get($acc->id)->p_cr ?? 0);
            $closeSigned = $openSigned + $pDr - $pCr;
            $sign = $acc->isNormalDebit() ? 1.0 : -1.0;

            return [
                'id' => $acc->id,
                'code' => $acc->account_code,
                'name' => $acc->account_name,
                'type' => $acc->account_type,
                'normal_side' => $acc->isNormalDebit() ? 'debit' : 'credit',
                'opening_balance' => round($openSigned * $sign, 2),
                'period_debit' => round($pDr, 2),
                'period_credit' => round($pCr, 2),
                'closing_balance' => round($closeSigned * $sign, 2),
            ];
        })->filter(fn ($r) => abs($r['opening_balance']) >= 0.01 || $r['period_debit'] > 0 || $r['period_credit'] > 0)->values();

        $detail = null;
        if ($accountCode && $accountCode !== 'all') {
            $acc = ChartOfAccount::where('account_code', $accountCode)->first();
            if ($acc) {
                $sign = $acc->isNormalDebit() ? 1.0 : -1.0;
                $openSigned = (float) ($openingRows->get($acc->id)->open_signed ?? 0);
                $running = $openSigned * $sign;

                $txns = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                    ->where('journal_entries.status', 'posted')
                    ->where('journal_entry_lines.chart_of_account_id', $acc->id)
                    ->whereBetween('journal_entries.entry_date', [$startStr, $endStr])
                    ->orderBy('journal_entries.entry_date')
                    ->orderBy('journal_entries.id')
                    ->orderBy('journal_entry_lines.id')
                    ->select([
                        'journal_entry_lines.id',
                        'journal_entries.entry_number',
                        'journal_entries.entry_date',
                        'journal_entries.reference_type',
                        'journal_entries.reference_number',
                        'journal_entries.narration',
                        'journal_entry_lines.debit',
                        'journal_entry_lines.credit',
                        'journal_entry_lines.memo',
                    ])
                    ->get()
                    ->map(function ($row) use (&$running, $sign) {
                        $dr = (float) $row->debit;
                        $cr = (float) $row->credit;
                        $running += ($dr - $cr) * $sign;
                        return [
                            'line_id' => $row->id,
                            'entry_number' => $row->entry_number,
                            'entry_date' => $row->entry_date,
                            'reference_type' => $row->reference_type,
                            'reference_number' => $row->reference_number,
                            'narration' => $row->narration,
                            'memo' => $row->memo,
                            'debit' => round($dr, 2),
                            'credit' => round($cr, 2),
                            'running_balance' => round($running, 2),
                        ];
                    });

                $detail = [
                    'account_code' => $acc->account_code,
                    'account_name' => $acc->account_name,
                    'account_type' => $acc->account_type,
                    'normal_side' => $acc->isNormalDebit() ? 'debit' : 'credit',
                    'opening_balance' => round($openSigned * $sign, 2),
                    'period_debit' => round((float) $txns->sum('debit'), 2),
                    'period_credit' => round((float) $txns->sum('credit'), 2),
                    'closing_balance' => round($running, 2),
                    'transactions' => $txns->values()->all(),
                ];
            }
        }

        return [
            'success' => true,
            'period' => ['from' => $startStr, 'to' => $endStr],
            'accounts_summary' => $accountsSummary->all(),
            'account_detail' => $detail,
        ];
    }

    protected function computeCoreStatements(Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();

        $periodLines = JournalEntryLine::whereHas('journalEntry', function ($q) use ($startStr, $endStr) {
            $q->where('status', 'posted')
                ->whereBetween('entry_date', [$startStr, $endStr])
                ->where(function ($sub) {
                    $sub->whereNull('source_module')
                        ->orWhere('source_module', '!=', 'FISCAL_YEAR_CLOSE');
                });
        });

        $cumulativeLines = JournalEntryLine::whereHas('journalEntry', function ($q) use ($endStr) {
            $q->where('status', 'posted')
                ->where('entry_date', '<=', $endStr);
        });

        // 1. PROFIT & LOSS (INCOME STATEMENT) — un-clamped net balances for strict GL/BS tie-out
        $revenueDetails = (clone $periodLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'revenue')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.credit) as gross_credit, SUM(journal_entry_lines.debit) as contra_debit')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->gross_credit - (float) $row->contra_debit, 2),
            ]);

        $totalOperatingRevenue = round((float) $revenueDetails->sum('amount'), 2);

        $cogsDetails = (clone $periodLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'cogs')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.debit - journal_entry_lines.credit) as net_cogs')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->net_cogs, 2),
            ]);

        $totalCogs = round((float) $cogsDetails->sum('amount'), 2);
        $grossProfit = round($totalOperatingRevenue - $totalCogs, 2);
        $grossProfitMargin = $totalOperatingRevenue > 0 ? round(($grossProfit / $totalOperatingRevenue) * 100, 2) : 0.0;

        $expenseDetails = (clone $periodLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'expense')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.debit - journal_entry_lines.credit) as net_expense')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->net_expense, 2),
            ]);

        $totalOperatingExpenses = round((float) $expenseDetails->sum('amount'), 2);
        $netIncome = round($grossProfit - $totalOperatingExpenses, 2);
        $netIncomeMargin = $totalOperatingRevenue > 0 ? round(($netIncome / $totalOperatingRevenue) * 100, 2) : 0.0;

        $incomeStatement = [
            'revenue_lines' => $revenueDetails->values()->all(),
            'total_revenue' => $totalOperatingRevenue,
            'cogs_lines' => $cogsDetails->values()->all(),
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'gross_margin_percent' => $grossProfitMargin,
            'expense_lines' => $expenseDetails->values()->all(),
            'total_expenses' => $totalOperatingExpenses,
            'net_income' => $netIncome,
            'net_margin_percent' => $netIncomeMargin,
        ];

        // 2. BALANCE SHEET (AS OF END DATE)
        $assetDetails = (clone $cumulativeLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'asset')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.debit - journal_entry_lines.credit) as net_balance')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->net_balance, 2),
            ]);
        $totalAssets = round((float) $assetDetails->sum('amount'), 2);

        $liabilityDetails = (clone $cumulativeLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'liability')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.credit - journal_entry_lines.debit) as net_balance')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->net_balance, 2),
            ]);
        $totalLiabilities = round((float) $liabilityDetails->sum('amount'), 2);

        $equityAccounts = (clone $cumulativeLines)
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('chart_of_accounts.account_type', 'equity')
            ->select('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->selectRaw('SUM(journal_entry_lines.credit - journal_entry_lines.debit) as net_balance')
            ->groupBy('chart_of_accounts.account_code', 'chart_of_accounts.account_name')
            ->orderBy('chart_of_accounts.account_code')
            ->get()
            ->map(fn ($row) => [
                'code' => $row->account_code,
                'name' => $row->account_name,
                'amount' => round((float) $row->net_balance, 2),
            ]);

        $historicalRev = (float) (clone $cumulativeLines)->whereHas('account', fn ($q) => $q->where('account_type', 'revenue'))->selectRaw('COALESCE(SUM(credit - debit), 0) as net')->value('net');
        $historicalCogs = (float) (clone $cumulativeLines)->whereHas('account', fn ($q) => $q->where('account_type', 'cogs'))->selectRaw('COALESCE(SUM(debit - credit), 0) as net')->value('net');
        $historicalExp = (float) (clone $cumulativeLines)->whereHas('account', fn ($q) => $q->where('account_type', 'expense'))->selectRaw('COALESCE(SUM(debit - credit), 0) as net')->value('net');
        $unclosedEarnings = round($historicalRev - $historicalCogs - $historicalExp, 2);

        $equityLines = $equityAccounts->values()->all();
        $hasPosted3020 = collect($equityLines)->contains(fn ($l) => ($l['code'] ?? '') === '3020');
        if (!$hasPosted3020 || abs($unclosedEarnings) >= 0.01) {
            $equityLines[] = [
                'code' => $hasPosted3020 ? '3099' : '3020',
                'name' => $hasPosted3020 ? 'Current Year Net Profit (Unclosed)' : 'Current Net Profit (Unclosed)',
                'amount' => $unclosedEarnings,
            ];
        }

        $totalEquity = round(array_sum(array_column($equityLines, 'amount')), 2);
        $totalLiabAndEq = round($totalLiabilities + $totalEquity, 2);

        $balanceSheet = [
            'as_of_date' => $endStr,
            'assets' => $assetDetails->values()->all(),
            'total_assets' => $totalAssets,
            'liabilities' => $liabilityDetails->values()->all(),
            'total_liabilities' => $totalLiabilities,
            'equity' => $equityLines,
            'total_equity' => $totalEquity,
            'total_liabilities_and_equity' => $totalLiabAndEq,
            'is_balanced' => abs($totalAssets - $totalLiabAndEq) < 0.01,
        ];

        // 3. CASH FLOW STATEMENT (COMPLETE DIRECT METHOD WITH GL CASH TIE-OUT)
        $cashAccountIds = $this->getCashAccountIds();
        $cashFlowStatement = $this->buildCashFlow($cashAccountIds, $startStr, $endStr);

        // 4. TRIAL BALANCE (CUMULATIVE THROUGH END DATE)
        $tbAggregates = (clone $cumulativeLines)
            ->select('chart_of_account_id')
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->groupBy('chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');

        $trialBalanceAccounts = ChartOfAccount::orderBy('account_code', 'asc')->get()->map(function ($account) use ($tbAggregates) {
            $agg = $tbAggregates->get($account->id);
            $debit = (float) ($agg->total_debit ?? 0);
            $credit = (float) ($agg->total_credit ?? 0);

            $netDebit = 0.0;
            $netCredit = 0.0;

            if ($account->isNormalDebit()) {
                $bal = $debit - $credit;
                if ($bal >= 0) {
                    $netDebit = $bal;
                } else {
                    $netCredit = abs($bal);
                }
            } else {
                $bal = $credit - $debit;
                if ($bal >= 0) {
                    $netCredit = $bal;
                } else {
                    $netDebit = abs($bal);
                }
            }

            return [
                'code' => $account->account_code,
                'name' => $account->account_name,
                'type' => $account->account_type,
                'total_debit' => round($debit, 2),
                'total_credit' => round($credit, 2),
                'ending_debit' => round($netDebit, 2),
                'ending_credit' => round($netCredit, 2),
            ];
        })->filter(fn ($a) => $a['total_debit'] > 0 || $a['total_credit'] > 0)->values();

        $totalTbDebit = round((float) $trialBalanceAccounts->sum('ending_debit'), 2);
        $totalTbCredit = round((float) $trialBalanceAccounts->sum('ending_credit'), 2);

        $trialBalance = [
            'accounts' => $trialBalanceAccounts->all(),
            'total_debit' => $totalTbDebit,
            'total_credit' => $totalTbCredit,
            'is_balanced' => abs($totalTbDebit - $totalTbCredit) < 0.01,
        ];

        return [
            'success' => true,
            'period' => [
                'from' => $startStr,
                'to' => $endStr,
            ],
            'income_statement' => $incomeStatement,
            'balance_sheet' => $balanceSheet,
            'cash_flow' => $cashFlowStatement,
            'trial_balance' => $trialBalance,
        ];
    }

    /**
     * Classify every posted cash/bank JE line in the period so Closing Cash == GL Cash Balance.
     */
    protected function buildCashFlow(Collection $cashAccountIds, string $startStr, string $endStr): array
    {
        if ($cashAccountIds->isEmpty()) {
            return [
                'cash_from_customers' => 0.0,
                'cash_from_courier_settlements' => 0.0,
                'cash_customer_refunds' => 0.0,
                'cash_paid_suppliers' => 0.0,
                'cash_supplier_refunds' => 0.0,
                'cash_paid_expenses' => 0.0,
                'cash_bank_adjustments_net' => 0.0,
                'cash_other_operating_net' => 0.0,
                'cash_financing_net' => 0.0,
                'cash_transfers_net' => 0.0,
                'net_operating_cash_flow' => 0.0,
                'net_cash_change' => 0.0,
                'opening_cash_balance' => 0.0,
                'closing_cash_balance' => 0.0,
                'gl_cash_balance' => 0.0,
                'cash_tie_difference' => 0.0,
                'is_cash_tied' => true,
            ];
        }

        $openingCash = (float) JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<', $startStr)
            ->whereIn('journal_entry_lines.chart_of_account_id', $cashAccountIds)
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as bal')
            ->value('bal');

        $periodCashLines = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.status', 'posted')
            ->whereBetween('journal_entries.entry_date', [$startStr, $endStr])
            ->whereIn('journal_entry_lines.chart_of_account_id', $cashAccountIds)
            ->select([
                'journal_entry_lines.journal_entry_id',
                'journal_entry_lines.debit',
                'journal_entry_lines.credit',
                'journal_entries.reference_type',
                'journal_entries.source_module',
            ])
            ->get();

        // Preload whether unclassified/manual JEs touch any Equity COA so capital flows separate cleanly
        $knownOperationalRefs = [
            'Order',
            'OrderPayment',
            'CustomerPayment',
            'CourierSettlement',
            'OrderReturn',
            'OrderRefund',
            'RefundAdjustment',
            'SupplierPayment',
            'PurchaseReturn',
            'SupplierAdjustment',
            'Expense',
            'BankAdjustment',
            'BankReconciliation',
            'BankReconciliationItem',
            'BankReconciliationSession',
            'BankTransfer',
        ];

        $otherJeIds = $periodCashLines
            ->filter(fn ($l) => !in_array((string) $l->reference_type, $knownOperationalRefs, true))
            ->pluck('journal_entry_id')
            ->unique()
            ->values();

        $equityJeIds = $otherJeIds->isEmpty()
            ? collect()
            : JournalEntryLine::join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
                ->whereIn('journal_entry_lines.journal_entry_id', $otherJeIds)
                ->where('chart_of_accounts.account_type', 'equity')
                ->pluck('journal_entry_lines.journal_entry_id')
                ->unique()
                ->flip();

        $cashFromCustomers = 0.0;
        $cashFromCourierSettlements = 0.0;
        $cashCustomerRefunds = 0.0;
        $cashPaidSuppliers = 0.0;
        $cashSupplierRefunds = 0.0;
        $cashPaidExpenses = 0.0;
        $cashBankAdjustmentsNet = 0.0;
        $cashOtherOperatingNet = 0.0;
        $cashFinancingNet = 0.0;
        $cashTransfersNet = 0.0;

        foreach ($periodCashLines as $line) {
            $dr = (float) $line->debit;
            $cr = (float) $line->credit;
            $net = $dr - $cr;
            $refType = (string) ($line->reference_type ?? '');

            switch ($refType) {
                case 'Order':
                case 'OrderPayment':
                case 'CustomerPayment':
                    $cashFromCustomers += $dr;
                    $cashCustomerRefunds += $cr;
                    break;

                case 'CourierSettlement':
                    $cashFromCustomers += $dr;
                    $cashFromCourierSettlements += $dr;
                    $cashCustomerRefunds += $cr;
                    break;

                case 'OrderReturn':
                case 'OrderRefund':
                case 'RefundAdjustment':
                    $cashCustomerRefunds += ($cr - $dr);
                    break;

                case 'SupplierPayment':
                    $cashPaidSuppliers += ($cr - $dr);
                    break;

                case 'PurchaseReturn':
                case 'SupplierAdjustment':
                    $cashSupplierRefunds += ($dr - $cr);
                    break;

                case 'Expense':
                    $cashPaidExpenses += ($cr - $dr);
                    break;

                case 'BankAdjustment':
                case 'BankReconciliation':
                case 'BankReconciliationItem':
                case 'BankReconciliationSession':
                    $cashBankAdjustmentsNet += $net;
                    break;

                case 'BankTransfer':
                    $cashTransfersNet += $net;
                    break;

                default:
                    if ($equityJeIds->has($line->journal_entry_id)) {
                        $cashFinancingNet += $net;
                    } else {
                        $cashOtherOperatingNet += $net;
                    }
                    break;
            }
        }

        $netOperating = round(
            $cashFromCustomers
            - $cashCustomerRefunds
            - $cashPaidSuppliers
            + $cashSupplierRefunds
            - $cashPaidExpenses
            + $cashBankAdjustmentsNet
            + $cashOtherOperatingNet,
            2
        );
        $netCashChange = round($netOperating + $cashFinancingNet + $cashTransfersNet, 2);
        $closingCash = round($openingCash + $netCashChange, 2);

        $glCashBalance = round((float) JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<=', $endStr)
            ->whereIn('journal_entry_lines.chart_of_account_id', $cashAccountIds)
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as bal')
            ->value('bal'), 2);

        $cashTieDiff = round($closingCash - $glCashBalance, 2);

        return [
            'cash_from_customers' => round($cashFromCustomers, 2),
            'cash_from_courier_settlements' => round($cashFromCourierSettlements, 2),
            'cash_customer_refunds' => round($cashCustomerRefunds, 2),
            'cash_paid_suppliers' => round($cashPaidSuppliers, 2),
            'cash_supplier_refunds' => round($cashSupplierRefunds, 2),
            'cash_paid_expenses' => round($cashPaidExpenses, 2),
            'cash_bank_adjustments_net' => round($cashBankAdjustmentsNet, 2),
            'cash_other_operating_net' => round($cashOtherOperatingNet, 2),
            'cash_financing_net' => round($cashFinancingNet, 2),
            'cash_transfers_net' => round($cashTransfersNet, 2),
            'net_operating_cash_flow' => $netOperating,
            'net_cash_change' => $netCashChange,
            'opening_cash_balance' => round($openingCash, 2),
            'closing_cash_balance' => $closingCash,
            'gl_cash_balance' => $glCashBalance,
            'cash_tie_difference' => $cashTieDiff,
            'is_cash_tied' => abs($cashTieDiff) < 0.01,
        ];
    }

    /**
     * Build Inventory Valuation, Stock Aging & FIFO Product Profitability report (no estimated 50% fabrication).
     */
    public function buildInventoryValuationAndProfitability(Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->toDateTimeString();
        $endStr = $endDate->toDateTimeString();

        // Active FIFO valuation grouped by product
        $fifoByProduct = DB::table('inventory_cost_layers')
            ->where('is_depleted', false)
            ->where('remaining_quantity', '>', 0)
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as fifo_units, COALESCE(SUM(remaining_quantity * unit_cost), 0) as fifo_value, MIN(created_at) as oldest_layer_at')
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // Sales & COGS inside reporting window (excluding cancelled/refunded orders)
        $salesByProduct = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereBetween('orders.created_at', [$startStr, $endStr])
            ->whereNotIn('orders.order_status', ['cancelled', 'refunded'])
            ->select('order_items.product_id')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as units_sold')
            ->selectRaw('COALESCE(SUM(GREATEST(0, order_items.total_price - COALESCE(order_items.discount_amount, 0))), 0) as net_revenue')
            ->selectRaw('COALESCE(SUM(COALESCE(order_items.cogs_total, 0)), 0) as fifo_cogs')
            ->groupBy('order_items.product_id')
            ->get()
            ->keyBy('product_id');

        $products = DB::table('products')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->select('products.id', 'products.sku', 'products.name', 'products.stock_quantity', 'products.cost_price', 'products.price', 'categories.name as category_name')
            ->get();

        $totalFifoValue = 0.0;
        $totalRetailValue = 0.0;
        $totalUnits = 0;
        $uncostedSkus = 0;
        $agingBuckets = ['0_30_days' => 0.0, '31_90_days' => 0.0, '90_plus_days' => 0.0];
        $rows = [];
        $now = Carbon::now();

        foreach ($products as $p) {
            $layer = $fifoByProduct->get($p->id);
            $sale = $salesByProduct->get($p->id);
            $stock = (int) $p->stock_quantity;
            $fifoVal = round((float) ($layer->fifo_value ?? 0), 2);
            $fifoUnits = (int) ($layer->fifo_units ?? 0);
            $unitsSold = (int) ($sale->units_sold ?? 0);
            $netRev = round((float) ($sale->net_revenue ?? 0), 2);
            $cogs = round((float) ($sale->fifo_cogs ?? 0), 2);

            if ($stock <= 0 && $unitsSold <= 0 && $fifoVal <= 0) {
                continue;
            }

            if ($stock > 0 && $fifoUnits === 0 && (float) ($p->cost_price ?? 0) <= 0) {
                $uncostedSkus++;
            }

            $totalFifoValue += $fifoVal;
            $totalUnits += max(0, $stock);
            $totalRetailValue += max(0, $stock) * (float) $p->price;

            if ($layer && $fifoVal > 0 && $layer->oldest_layer_at) {
                $ageDays = (int) Carbon::parse($layer->oldest_layer_at)->diffInDays($now);
                if ($ageDays <= 30) {
                    $agingBuckets['0_30_days'] += $fifoVal;
                } elseif ($ageDays <= 90) {
                    $agingBuckets['31_90_days'] += $fifoVal;
                } else {
                    $agingBuckets['90_plus_days'] += $fifoVal;
                }
            }

            $grossProfit = round($netRev - $cogs, 2);
            $marginPct = $netRev > 0 ? round(($grossProfit / $netRev) * 100, 2) : 0.0;

            $rows[] = [
                'product_id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'category' => $p->category_name ?? 'General',
                'stock_quantity' => $stock,
                'fifo_layered_units' => $fifoUnits,
                'fifo_valuation' => $fifoVal,
                'retail_value' => round(max(0, $stock) * (float) $p->price, 2),
                'units_sold' => $unitsSold,
                'net_revenue' => $netRev,
                'fifo_cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'gross_margin_percent' => $marginPct,
            ];
        }

        usort($rows, fn ($a, $b) => $b['gross_profit'] <=> $a['gross_profit'] ?: $b['fifo_valuation'] <=> $a['fifo_valuation']);

        $coa1200 = ChartOfAccount::where('account_code', '1200')->value('id');
        $gl1200 = $coa1200 ? round((float) JournalEntryLine::where('chart_of_account_id', $coa1200)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted')->where('entry_date', '<=', $endDate->toDateString()))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')
            ->value('bal'), 2) : 0.0;

        $totalRevAll = round(array_sum(array_column($rows, 'net_revenue')), 2);
        $totalCogsAll = round(array_sum(array_column($rows, 'fifo_cogs')), 2);
        $totalGpAll = round($totalRevAll - $totalCogsAll, 2);

        return [
            'success' => true,
            'period' => ['from' => $startDate->toDateString(), 'to' => $endDate->toDateString()],
            'summary' => [
                'total_stock_units' => $totalUnits,
                'total_fifo_valuation' => round($totalFifoValue, 2),
                'total_potential_retail_value' => round($totalRetailValue, 2),
                'gl_1200_balance' => $gl1200,
                'fifo_vs_gl_variance' => round($gl1200 - $totalFifoValue, 2),
                'uncosted_positive_skus' => $uncostedSkus,
                'period_net_revenue' => $totalRevAll,
                'period_fifo_cogs' => $totalCogsAll,
                'period_gross_profit' => $totalGpAll,
                'period_gross_margin_percent' => $totalRevAll > 0 ? round(($totalGpAll / $totalRevAll) * 100, 2) : 0.0,
            ],
            'layer_aging' => [
                '0_30_days' => round($agingBuckets['0_30_days'], 2),
                '31_90_days' => round($agingBuckets['31_90_days'], 2),
                '90_plus_days' => round($agingBuckets['90_plus_days'], 2),
            ],
            'skus' => array_slice($rows, 0, 200),
        ];
    }

    /**
     * Build Operating Expense Analytics grouped by mapped Expense Category COA, Bank/Cash Account, and month.
     * Excludes draft/cancelled/reversed expenses so subledger matches GL postings.
     */
    public function buildExpenseAnalytics(Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();

        $allInRange = Expense::with(['category.chartOfAccount', 'bankAccount.chartOfAccount'])
            ->whereBetween('expense_date', [$startStr, $endStr])
            ->get();

        $posted = $allInRange->whereIn('status', ['recorded', 'approved'])->values();
        $excluded = $allInRange->whereIn('status', ['draft', 'cancelled'])->values();

        $byCategoryCoa = $posted->groupBy('expense_category_id')->map(function ($group) {
            $first = $group->first();
            $cat = $first?->category;
            $coa = $cat?->chartOfAccount;
            return [
                'expense_category_id' => $first?->expense_category_id,
                'category_name' => $cat?->name ?? 'Uncategorized',
                'coa_code' => $coa?->account_code ?? '6090',
                'coa_name' => $coa?->account_name ?? 'General & Miscellaneous Expenses',
                'count' => $group->count(),
                'total_amount' => round((float) $group->sum('amount'), 2),
            ];
        })->sortByDesc('total_amount')->values()->all();

        $byBankAccount = $posted->groupBy(fn ($e) => $e->bank_account_id ?: ('method:' . ($e->payment_method ?: 'cash')))
            ->map(function ($group) {
                $first = $group->first();
                $bank = $first?->bankAccount;
                return [
                    'bank_account_id' => $first?->bank_account_id,
                    'account_label' => $bank?->account_name ?? ucfirst((string) ($first?->payment_method ?? 'Cash')),
                    'coa_code' => $bank?->chartOfAccount?->account_code ?? null,
                    'count' => $group->count(),
                    'total_amount' => round((float) $group->sum('amount'), 2),
                ];
            })->sortByDesc('total_amount')->values()->all();

        $monthlyTrend = $posted->groupBy(fn ($e) => substr((string) $e->expense_date, 0, 7))
            ->map(fn ($group, $month) => [
                'month' => $month,
                'count' => $group->count(),
                'total_amount' => round((float) $group->sum('amount'), 2),
            ])->sortBy('month')->values()->all();

        $postedTotal = round((float) $posted->sum('amount'), 2);

        return [
            'success' => true,
            'period' => ['from' => $startStr, 'to' => $endStr],
            'summary' => [
                'posted_count' => $posted->count(),
                'posted_total' => $postedTotal,
                'excluded_count' => $excluded->count(),
                'excluded_total' => round((float) $excluded->sum('amount'), 2),
                'average_expense' => $posted->count() > 0 ? round($postedTotal / $posted->count(), 2) : 0.0,
            ],
            'by_category_coa' => $byCategoryCoa,
            'by_bank_account' => $byBankAccount,
            'monthly_trend' => $monthlyTrend,
        ];
    }

    /**
     * Build Supplier P2P & AP Aging Analytics using posted Supplier Bills, Payments, and Purchase Returns.
     */
    public function buildSupplierAnalytics(Carbon $startDate, Carbon $endDate): array
    {
        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();
        $now = Carbon::now();

        $postedBills = SupplierInvoice::with('vendor:id,company_name,vendor_code,status')
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->get();

        $periodBills = $postedBills->filter(fn ($b) => (string) $b->invoice_date >= $startStr && (string) $b->invoice_date <= $endStr);
        $periodPayments = SupplierPayment::where('status', 'posted')
            ->whereBetween('payment_date', [$startStr, $endStr])
            ->get();
        $periodReturns = PurchaseReturn::whereIn('status', ['dispatched', 'settled'])
            ->whereBetween('return_date', [$startStr, $endStr])
            ->get();

        $aging = ['0_30_days' => 0.0, '31_60_days' => 0.0, '61_90_days' => 0.0, '90_plus_days' => 0.0];
        $vendorBuckets = [];

        foreach ($postedBills as $bill) {
            $vId = $bill->vendor_id;
            if (!isset($vendorBuckets[$vId])) {
                $vendorBuckets[$vId] = [
                    'vendor_id' => $vId,
                    'vendor_name' => $bill->vendor?->company_name ?? "Vendor #{$vId}",
                    'vendor_code' => $bill->vendor?->vendor_code ?? '',
                    'period_billed' => 0.0,
                    'period_bill_count' => 0,
                    'period_paid' => 0.0,
                    'period_returns' => 0.0,
                    'open_ap_balance' => 0.0,
                    'variance_bills_count' => 0,
                ];
            }

            if ((string) $bill->invoice_date >= $startStr && (string) $bill->invoice_date <= $endStr) {
                $vendorBuckets[$vId]['period_billed'] += (float) $bill->total_amount + (float) ($bill->debit_adjustment_amount ?? 0);
                $vendorBuckets[$vId]['period_bill_count']++;
                if ((bool) $bill->variance_exceeds_tolerance) {
                    $vendorBuckets[$vId]['variance_bills_count']++;
                }
            }

            $due = (float) $bill->due_amount;
            if ($due > 0.009) {
                $vendorBuckets[$vId]['open_ap_balance'] += $due;
                $invDate = Carbon::parse($bill->invoice_date ?: $bill->created_at);
                $daysOpen = (int) $invDate->diffInDays($now);
                if ($daysOpen <= 30) {
                    $aging['0_30_days'] += $due;
                } elseif ($daysOpen <= 60) {
                    $aging['31_60_days'] += $due;
                } elseif ($daysOpen <= 90) {
                    $aging['61_90_days'] += $due;
                } else {
                    $aging['90_plus_days'] += $due;
                }
            }
        }

        foreach ($periodPayments as $p) {
            $vId = $p->vendor_id;
            if (!isset($vendorBuckets[$vId])) {
                $vendorBuckets[$vId] = [
                    'vendor_id' => $vId,
                    'vendor_name' => $p->vendor?->company_name ?? "Vendor #{$vId}",
                    'vendor_code' => $p->vendor?->vendor_code ?? '',
                    'period_billed' => 0.0,
                    'period_bill_count' => 0,
                    'period_paid' => 0.0,
                    'period_returns' => 0.0,
                    'open_ap_balance' => 0.0,
                    'variance_bills_count' => 0,
                ];
            }
            $vendorBuckets[$vId]['period_paid'] += (float) $p->amount;
        }

        foreach ($periodReturns as $ret) {
            $vId = $ret->vendor_id;
            if (isset($vendorBuckets[$vId])) {
                $vendorBuckets[$vId]['period_returns'] += (float) $ret->total_vendor_credit;
            }
        }

        $vendorRows = collect($vendorBuckets)->map(function ($row) {
            $row['period_billed'] = round($row['period_billed'], 2);
            $row['period_paid'] = round($row['period_paid'], 2);
            $row['period_returns'] = round($row['period_returns'], 2);
            $row['open_ap_balance'] = round($row['open_ap_balance'], 2);
            return $row;
        })->sortByDesc('open_ap_balance')->values()->all();

        $subledgerApTotal = round((float) $postedBills->sum('due_amount'), 2);
        $coa2010 = ChartOfAccount::where('account_code', '2010')->value('id');
        $gl2010 = $coa2010 ? round((float) JournalEntryLine::where('chart_of_account_id', $coa2010)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('COALESCE(SUM(credit - debit), 0) as bal')
            ->value('bal'), 2) : 0.0;

        $coa1150 = ChartOfAccount::where('account_code', '1150')->value('id');
        $gl1150 = $coa1150 ? round((float) JournalEntryLine::where('chart_of_account_id', $coa1150)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')
            ->value('bal'), 2) : 0.0;

        return [
            'success' => true,
            'period' => ['from' => $startStr, 'to' => $endStr],
            'summary' => [
                'period_billed_total' => round((float) $periodBills->sum(fn ($b) => (float) $b->total_amount + (float) ($b->debit_adjustment_amount ?? 0)), 2),
                'period_payments_total' => round((float) $periodPayments->sum('amount'), 2),
                'period_purchase_returns_total' => round((float) $periodReturns->sum('total_vendor_credit'), 2),
                'subledger_ap_open_total' => $subledgerApTotal,
                'gl_2010_balance' => $gl2010,
                'ap_vs_gl_variance' => round($gl2010 - $subledgerApTotal, 2),
                'gl_1150_advances_balance' => $gl1150,
                'three_way_variance_bills' => $periodBills->where('variance_exceeds_tolerance', true)->count(),
            ],
            'ap_aging' => [
                '0_30_days' => round($aging['0_30_days'], 2),
                '31_60_days' => round($aging['31_60_days'], 2),
                '61_90_days' => round($aging['61_90_days'], 2),
                '90_plus_days' => round($aging['90_plus_days'], 2),
            ],
            'vendors' => $vendorRows,
        ];
    }

    /**
     * Build consolidated Executive Management Intelligence Dashboard combining GAAP, Cash, Inventory, OPEX & AP.
     */
    public function buildExecutiveDashboard(Carbon $startDate, Carbon $endDate): array
    {
        $statements = $this->buildStatements($startDate, $endDate, 'previous_period');
        $inventory = $this->buildInventoryValuationAndProfitability($startDate, $endDate);
        $expenses = $this->buildExpenseAnalytics($startDate, $endDate);
        $suppliers = $this->buildSupplierAnalytics($startDate, $endDate);

        // Quick GL control balances (AR 1100, COD 1120)
        $controlBalances = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '<=', $endDate->toDateString())
            ->whereIn('chart_of_accounts.account_code', ['1100', '1120'])
            ->select('chart_of_accounts.account_code')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as bal')
            ->groupBy('chart_of_accounts.account_code')
            ->pluck('bal', 'account_code');

        return [
            'success' => true,
            'period' => $statements['period'],
            'comparison' => $statements['comparison'] ?? null,
            'kpis' => [
                'revenue' => $statements['income_statement']['total_revenue'],
                'gross_profit' => $statements['income_statement']['gross_profit'],
                'gross_margin_percent' => $statements['income_statement']['gross_margin_percent'],
                'operating_expenses' => $statements['income_statement']['total_expenses'],
                'net_income' => $statements['income_statement']['net_income'],
                'net_margin_percent' => $statements['income_statement']['net_margin_percent'],
                'closing_cash_balance' => $statements['cash_flow']['closing_cash_balance'],
                'is_cash_tied' => $statements['cash_flow']['is_cash_tied'],
                'is_trial_balance_balanced' => $statements['trial_balance']['is_balanced'],
                'is_balance_sheet_balanced' => $statements['balance_sheet']['is_balanced'],
                'fifo_inventory_value' => $inventory['summary']['total_fifo_valuation'],
                'gl_1200_inventory' => $inventory['summary']['gl_1200_balance'],
                'ar_1100_balance' => round((float) ($controlBalances['1100'] ?? 0), 2),
                'cod_1120_clearing' => round((float) ($controlBalances['1120'] ?? 0), 2),
                'ap_2010_balance' => $suppliers['summary']['gl_2010_balance'],
                'subledger_ap_open' => $suppliers['summary']['subledger_ap_open_total'],
            ],
            'top_expense_categories' => array_slice($expenses['by_category_coa'], 0, 5),
            'ap_aging' => $suppliers['ap_aging'],
            'inventory_aging' => $inventory['layer_aging'],
        ];
    }
}
