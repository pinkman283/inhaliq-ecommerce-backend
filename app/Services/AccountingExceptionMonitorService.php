<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AdminNotification;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\ReconciliationSession;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AccountingExceptionMonitorService
{
    public function __construct(protected InventoryReconciliationDiagnosticService $inventoryDiagnostic)
    {
    }

    /**
     * Scan core ERP integrity invariants and return structured exception health report.
     * Optionally dispatches deduplicated AdminNotification alerts (max once per exception code / 24h).
     */
    public function runHealthScan(bool $dispatchNotifications = false): array
    {
        $exceptions = [];

        // 1. Imbalanced posted Journal Entries (Critical GAAP invariant)
        $imbalanced = DB::table('journal_entries as je')
            ->join('journal_entry_lines as jel', 'je.id', '=', 'jel.journal_entry_id')
            ->where('je.status', 'posted')
            ->groupBy('je.id', 'je.entry_number')
            ->havingRaw('ABS(SUM(jel.debit) - SUM(jel.credit)) > 0.01')
            ->select('je.id', 'je.entry_number', DB::raw('ROUND(SUM(jel.debit) - SUM(jel.credit), 2) as variance'))
            ->get();

        if ($imbalanced->isNotEmpty()) {
            $exceptions[] = [
                'code' => 'UNBALANCED_POSTED_JES',
                'severity' => 'critical',
                'title' => 'Imbalanced Posted Journal Entries Detected',
                'message' => $imbalanced->count() . ' posted JE(s) fail Dr == Cr: ' . $imbalanced->pluck('entry_number')->take(5)->implode(', '),
                'count' => $imbalanced->count(),
                'action_url' => '/admin/accounting/ledger',
            ];
        }

        // Fetch posted GL control balances in 1 single query
        $glRows = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('chart_of_accounts', 'journal_entry_lines.chart_of_account_id', '=', 'chart_of_accounts.id')
            ->where('journal_entries.status', 'posted')
            ->whereIn('chart_of_accounts.account_code', ['1100', '2010', '2015', '1150'])
            ->select('chart_of_accounts.account_code')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as deb, COALESCE(SUM(journal_entry_lines.credit), 0) as cred')
            ->groupBy('chart_of_accounts.account_code')
            ->get()
            ->keyBy('account_code');

        $getGl = static function (string $code, bool $normalDebit) use ($glRows): float {
            $row = $glRows->get($code);
            $deb = (float) ($row->deb ?? 0);
            $cred = (float) ($row->cred ?? 0);
            return $normalDebit ? round($deb - $cred, 2) : round($cred - $deb, 2);
        };

        // 2. AR 1100, AP 2010, GRNI 2015, Advances 1150 drift checks
        $arSubledger = (float) Order::where('order_status', '!=', 'cancelled')
            ->whereNotIn('payment_status', ['paid', 'refunded'])
            ->whereNotIn('payment_method', ['cash_on_delivery', 'cod'])
            ->with(['payments'])
            ->get()
            ->sum(fn ($o) => $o->outstanding_balance);
        $arDiff = round(abs($getGl('1100', true) - $arSubledger), 2);

        if ($arDiff > 0.05) {
            $exceptions[] = [
                'code' => 'AR_1100_DRIFT',
                'severity' => 'warning',
                'title' => 'Accounts Receivable (1100) Subledger Drift',
                'message' => "GL 1100 differs from non-COD open customer receivables by ৳{$arDiff}.",
                'variance' => $arDiff,
                'action_url' => '/admin/accounting/receivables',
            ];
        }

        $apSubledger = (float) SupplierInvoice::whereIn('status', ['posted', 'partially_paid'])
            ->selectRaw('COALESCE(SUM(GREATEST(0, total_amount + COALESCE(debit_adjustment_amount, 0) - paid_amount - credited_amount)), 0) as due')
            ->value('due');
        $apDiff = round(abs($getGl('2010', false) - $apSubledger), 2);

        if ($apDiff > 0.05) {
            $exceptions[] = [
                'code' => 'AP_2010_DRIFT',
                'severity' => 'warning',
                'title' => 'Accounts Payable (2010) Subledger Drift',
                'message' => "GL 2010 differs from open posted supplier bills by ৳{$apDiff}.",
                'variance' => $apDiff,
                'action_url' => '/admin/accounting/payables',
            ];
        }

        $grniDiff = round(abs($getGl('2015', false) - (float) GoodsReceipt::where('status', 'posted')
            ->with('items')->get()->sum(fn ($r) => $r->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost))), 2);

        if ($grniDiff > 0.05) {
            $exceptions[] = [
                'code' => 'GRNI_2015_DRIFT',
                'severity' => 'warning',
                'title' => 'GRNI (2015) Unbilled Receipts Drift',
                'message' => "GL 2015 differs from unbilled goods receipts by ৳{$grniDiff}.",
                'variance' => $grniDiff,
                'action_url' => '/admin/accounting/p2p-workbench',
            ];
        }

        $advSubledger = (float) SupplierPayment::where('payment_type', 'advance')
            ->where('status', 'posted')
            ->selectRaw('COALESCE(SUM(GREATEST(0, amount - COALESCE(applied_amount, 0) - COALESCE(refunded_amount, 0))), 0) as unapplied')
            ->value('unapplied');
        $advDiff = round(abs($getGl('1150', true) - $advSubledger), 2);

        if ($advDiff > 0.05) {
            $exceptions[] = [
                'code' => 'SUPPLIER_ADVANCES_1150_DRIFT',
                'severity' => 'warning',
                'title' => 'Supplier Advances (1150) Subledger Drift',
                'message' => "GL 1150 differs from unapplied supplier advances by ৳{$advDiff}.",
                'variance' => $advDiff,
                'action_url' => '/admin/accounting/payables',
            ];
        }

        // 3. Inventory FIFO vs GL 1200 diagnostic
        $invDiag = $this->inventoryDiagnostic->getDiagnosticReport();
        $fifoDiff = abs((float) ($invDiag['balances']['gl_vs_fifo_difference'] ?? 0));
        if ($fifoDiff > 0.05) {
            $exceptions[] = [
                'code' => 'INVENTORY_1200_FIFO_DRIFT',
                'severity' => 'warning',
                'title' => 'Inventory FIFO Subledger vs GL 1200 Variance',
                'message' => "GL 1200 differs from active FIFO layers by ৳" . number_format($fifoDiff, 2) . " (unlayered physical units: " . ($invDiag['units']['unlayered_units'] ?? 0) . ").",
                'variance' => round($fifoDiff, 2),
                'action_url' => '/admin/accounting/stocktakes',
            ];
        }

        // 4. Stale open/draft bank reconciliations (> 14 days old)
        $staleReconCount = ReconciliationSession::whereIn('status', ['draft', 'in_progress'])
            ->where('created_at', '<', Carbon::now()->subDays(14))
            ->count();

        if ($staleReconCount > 0) {
            $exceptions[] = [
                'code' => 'STALE_OPEN_RECONCILIATION',
                'severity' => 'warning',
                'title' => 'Stale Open Reconciliation Session(s)',
                'message' => "{$staleReconCount} reconciliation session(s) have remained uncompleted for over 14 days.",
                'count' => $staleReconCount,
                'action_url' => '/admin/accounting/reconciliation',
            ];
        }

        // 5. Overdue open monthly accounting periods (ended > 15 days ago)
        $overduePeriodsCount = AccountingPeriod::where('status', 'open')
            ->where('end_date', '<', Carbon::now()->subDays(15)->toDateString())
            ->count();

        if ($overduePeriodsCount > 0) {
            $exceptions[] = [
                'code' => 'OVERDUE_OPEN_PERIOD',
                'severity' => 'info',
                'title' => 'Past Month Accounting Period(s) Still Open',
                'message' => "{$overduePeriodsCount} past monthly accounting period(s) ended more than 15 days ago and remain open.",
                'count' => $overduePeriodsCount,
                'action_url' => '/admin/accounting/periods',
            ];
        }

        // Deduplicated alert dispatch
        $notificationsSent = 0;
        if ($dispatchNotifications) {
            foreach ($exceptions as $ex) {
                $alreadySent = AdminNotification::where('category', 'erp_exception')
                    ->where('created_at', '>=', Carbon::now()->subDay())
                    ->where('metadata->exception_code', $ex['code'])
                    ->exists();

                if (!$alreadySent) {
                    $sent = AdminNotificationService::send(
                        'erp_exception',
                        $ex['title'],
                        $ex['message'],
                        $ex['action_url'] ?? '/admin/accounting/controls',
                        ['exception_code' => $ex['code'], 'severity' => $ex['severity']],
                        $ex['severity'] === 'critical' ? 'critical' : ($ex['severity'] === 'warning' ? 'warning' : 'info'),
                        'accounting.view'
                    );
                    if ($sent > 0) {
                        $notificationsSent++;
                    }
                }
            }
        }

        $criticalCount = collect($exceptions)->where('severity', 'critical')->count();
        $warningCount = collect($exceptions)->where('severity', 'warning')->count();

        return [
            'scanned_at' => now()->toIso8601String(),
            'overall_status' => $criticalCount > 0 ? 'critical' : ($warningCount > 0 ? 'attention_required' : 'healthy'),
            'summary' => [
                'total_exceptions' => count($exceptions),
                'critical' => $criticalCount,
                'warning' => $warningCount,
                'info' => collect($exceptions)->where('severity', 'info')->count(),
                'notifications_dispatched' => $notificationsSent,
            ],
            'exceptions' => $exceptions,
        ];
    }
}
