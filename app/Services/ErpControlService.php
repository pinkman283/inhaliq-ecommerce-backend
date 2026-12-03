<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Stocktake;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ErpControlService
{
    public const MANUAL_JE_APPROVAL_THRESHOLD = 50000.00;

    /**
     * Collect all ERP records awaiting approval across GL, Inventory, and P2P modules.
     */
    public function getPendingApprovals(): array
    {
        $items = [];

        // 1. High-value / Maker-Checker Manual Journal Entries
        $pendingJes = JournalEntry::with(['createdByUser:id,name,email', 'lines'])
            ->where('status', 'draft')
            ->where('source_module', 'MANUAL_PENDING_APPROVAL')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        foreach ($pendingJes as $je) {
            $items[] = [
                'entity_type' => 'ManualJournalEntry',
                'id' => $je->id,
                'document_number' => $je->entry_number,
                'date' => optional($je->entry_date)->toDateString() ?? (string) $je->entry_date,
                'summary' => $je->narration,
                'amount' => round((float) $je->lines->sum('debit'), 2),
                'status' => 'pending_approval',
                'created_by_id' => $je->created_by_user_id,
                'created_by_name' => $je->createdByUser?->name ?? 'System',
                'action_url' => '/admin/accounting/controls',
            ];
        }

        // 2. Stocktakes awaiting approval
        $stocktakes = Stocktake::with('createdByUser:id,name')
            ->where('status', 'review')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($stocktakes as $stk) {
            $items[] = [
                'entity_type' => 'Stocktake',
                'id' => $stk->id,
                'document_number' => $stk->stocktake_number,
                'date' => optional($stk->count_date)->toDateString() ?? (string) $stk->count_date,
                'summary' => $stk->title,
                'amount' => round((float) $stk->net_variance_value, 2),
                'status' => $stk->status,
                'created_by_id' => $stk->created_by_user_id,
                'created_by_name' => $stk->createdByUser?->name ?? 'Staff',
                'action_url' => '/admin/accounting/stocktakes',
            ];
        }

        // 3. Supplier Invoices (Pending or 3-Way Match Variance)
        $bills = SupplierInvoice::with(['vendor:id,company_name', 'createdByUser:id,name'])
            ->where(function ($q) {
                $q->where('status', 'pending_approval')
                    ->orWhere('match_status', 'variance_pending_approval');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($bills as $b) {
            $items[] = [
                'entity_type' => 'SupplierInvoice',
                'id' => $b->id,
                'document_number' => $b->invoice_number,
                'date' => (string) $b->invoice_date,
                'summary' => ($b->vendor?->company_name ?? 'Vendor') . ' (' . $b->match_status . ')',
                'amount' => round((float) $b->total_amount, 2),
                'status' => $b->match_status === 'variance_pending_approval' ? 'variance_pending_approval' : $b->status,
                'created_by_id' => $b->created_by_user_id,
                'created_by_name' => $b->createdByUser?->name ?? 'Staff',
                'action_url' => "/admin/supplier-invoices/{$b->id}",
            ];
        }

        // 4. Supplier Payments pending approval
        $payments = SupplierPayment::with(['vendor:id,company_name', 'createdByUser:id,name'])
            ->where('status', 'pending_approval')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($payments as $p) {
            $items[] = [
                'entity_type' => 'SupplierPayment',
                'id' => $p->id,
                'document_number' => $p->payment_number,
                'date' => (string) $p->payment_date,
                'summary' => ($p->vendor?->company_name ?? 'Vendor') . " ({$p->payment_type})",
                'amount' => round((float) $p->amount, 2),
                'status' => $p->status,
                'created_by_id' => $p->created_by_user_id,
                'created_by_name' => $p->createdByUser?->name ?? 'Staff',
                'action_url' => "/admin/supplier-payments/{$p->id}",
            ];
        }

        // 5. Supplier Adjustments pending approval
        $adjustments = SupplierAdjustment::with(['vendor:id,company_name', 'createdByUser:id,name'])
            ->where('status', 'pending_approval')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($adjustments as $adj) {
            $items[] = [
                'entity_type' => 'SupplierAdjustment',
                'id' => $adj->id,
                'document_number' => $adj->adjustment_number,
                'date' => (string) $adj->adjustment_date,
                'summary' => ($adj->vendor?->company_name ?? 'Vendor') . " ({$adj->adjustment_type})",
                'amount' => round((float) $adj->amount, 2),
                'status' => $adj->status,
                'created_by_id' => $adj->created_by_user_id,
                'created_by_name' => $adj->createdByUser?->name ?? 'Staff',
                'action_url' => "/admin/supplier-adjustments/{$adj->id}",
            ];
        }

        // 6. Purchase Orders pending approval
        $pos = PurchaseOrder::with(['vendor:id,company_name'])
            ->where('status', 'pending_approval')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($pos as $po) {
            $items[] = [
                'entity_type' => 'PurchaseOrder',
                'id' => $po->id,
                'document_number' => $po->po_number,
                'date' => optional($po->order_date)->toDateString() ?? (string) $po->created_at?->toDateString(),
                'summary' => ($po->vendor?->company_name ?? 'Vendor') . ' PO',
                'amount' => round((float) $po->total_amount, 2),
                'status' => $po->status,
                'created_by_id' => $po->created_by ?? null,
                'created_by_name' => 'Procurement',
                'action_url' => '/admin/purchase-orders',
            ];
        }

        // 7. Purchase Returns awaiting approval
        $returns = PurchaseReturn::with(['vendor:id,company_name', 'createdByUser:id,name'])
            ->where('status', 'draft')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
        foreach ($returns as $ret) {
            $items[] = [
                'entity_type' => 'PurchaseReturn',
                'id' => $ret->id,
                'document_number' => $ret->return_number,
                'date' => (string) $ret->return_date,
                'summary' => ($ret->vendor?->company_name ?? 'Vendor') . " Return",
                'amount' => round((float) $ret->total_vendor_credit, 2),
                'status' => 'pending_approval',
                'created_by_id' => $ret->created_by_user_id,
                'created_by_name' => $ret->createdByUser?->name ?? 'Staff',
                'action_url' => "/admin/purchase-returns/{$ret->id}",
            ];
        }

        return [
            'threshold_manual_je' => self::MANUAL_JE_APPROVAL_THRESHOLD,
            'total_pending' => count($items),
            'items' => $items,
        ];
    }

    /**
     * Checker approval of a draft high-value Manual JE (enforces Maker != Checker SoD & Period Lock).
     */
    public function approveManualJournalEntry(int $jeId, User $approver): JournalEntry
    {
        return DB::transaction(function () use ($jeId, $approver) {
            $je = JournalEntry::where('id', $jeId)->lockForUpdate()->with('lines')->firstOrFail();

            if ($je->status !== 'draft' || $je->source_module !== 'MANUAL_PENDING_APPROVAL') {
                throw new InvalidArgumentException("Journal entry {$je->entry_number} is not awaiting approval.");
            }

            if ($je->created_by_user_id && (int) $je->created_by_user_id === (int) $approver->id) {
                throw new InvalidArgumentException("Segregation of Duties violation: the creator of {$je->entry_number} cannot approve it.");
            }

            PeriodLockGuard::assertOpen($je->entry_date);

            $je->update([
                'status' => 'posted',
                'source_module' => 'MANUAL',
                'posted_by_user_id' => $approver->id,
                'posted_at' => now(),
            ]);

            AccountingService::syncBankBalances();

            AuditLog::log(
                $approver,
                'accounting.manual_je_approved',
                'JournalEntry',
                $je->id,
                "Approved and posted manual journal entry {$je->entry_number} (৳" . number_format((float) $je->lines->sum('debit'), 2) . ").",
                ['status' => 'draft'],
                ['status' => 'posted', 'approved_by_user_id' => $approver->id]
            );

            return $je->fresh(['lines.account', 'createdByUser', 'postedByUser']);
        });
    }

    /**
     * Checker rejection/voiding of a pending Manual JE (enforces Maker != Checker SoD).
     */
    public function rejectManualJournalEntry(int $jeId, string $reason, User $approver): JournalEntry
    {
        return DB::transaction(function () use ($jeId, $reason, $approver) {
            $je = JournalEntry::where('id', $jeId)->lockForUpdate()->firstOrFail();

            if ($je->status !== 'draft' || $je->source_module !== 'MANUAL_PENDING_APPROVAL') {
                throw new InvalidArgumentException("Journal entry {$je->entry_number} is not awaiting approval.");
            }

            if ($je->created_by_user_id && (int) $je->created_by_user_id === (int) $approver->id) {
                throw new InvalidArgumentException("Segregation of Duties violation: the creator of {$je->entry_number} cannot reject it as checker.");
            }

            $je->update([
                'status' => 'void',
                'source_module' => 'MANUAL_REJECTED',
            ]);

            AuditLog::log(
                $approver,
                'accounting.manual_je_rejected',
                'JournalEntry',
                $je->id,
                "Rejected pending manual journal entry {$je->entry_number}: {$reason}",
                ['status' => 'draft'],
                ['status' => 'void', 'reason' => $reason]
            );

            return $je->fresh(['lines.account']);
        });
    }

    /**
     * Scan active staff/admin accounts for Segregation of Duties permission conflicts.
     */
    public function scanRbacAndSodConflicts(): array
    {
        $rules = [
            [
                'code' => 'SOD-INV',
                'title' => 'Inventory Maker & Stocktake Approver Conflict',
                'severity' => 'high',
                'maker' => ['inventory.manage', 'inventory.adjust'],
                'checker' => ['inventory.approve'],
                'recommendation' => 'Separate physical counting/stock adjustment access from stocktake approval.',
            ],
            [
                'code' => 'SOD-FIN-JE',
                'title' => 'GL Preparer & Journal/Period Approver Conflict',
                'severity' => 'high',
                'maker' => ['accounting.manage'],
                'checker' => ['accounting.approve', 'accounting.fiscal_close'],
                'recommendation' => 'Separate routine GL/bank entry posting from high-value JE approval & fiscal close.',
            ],
            [
                'code' => 'SOD-P2P',
                'title' => 'Procurement Requester & Payment/PO Approver Conflict',
                'severity' => 'high',
                'maker' => ['procurement.manage', 'goods_receipts.manage'],
                'checker' => ['procurement.approve', 'finance.approve_payments'],
                'recommendation' => 'Separate PO/GRN/Bill creation from supplier payment & variance approval.',
            ],
        ];

        $users = User::whereIn('role', ['super_admin', 'admin', 'staff'])
            ->where('status', 'active')
            ->orderBy('role')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'permissions']);

        $conflicts = [];
        $staffEvaluated = 0;
        $supervisoryAdmins = 0;

        foreach ($users as $user) {
            if ($user->isSuperAdmin() || $user->isAdmin()) {
                $supervisoryAdmins++;
                continue;
            }

            $staffEvaluated++;
            $perms = is_array($user->permissions) ? $user->permissions : [];

            foreach ($rules as $rule) {
                $matchedMaker = array_values(array_intersect($rule['maker'], $perms));
                $matchedChecker = array_values(array_intersect($rule['checker'], $perms));
                if (!empty($matchedMaker) && !empty($matchedChecker)) {
                    $conflicts[] = [
                        'rule_code' => $rule['code'],
                        'title' => $rule['title'],
                        'severity' => $rule['severity'],
                        'user_id' => $user->id,
                        'user_name' => $user->name,
                        'user_email' => $user->email,
                        'maker_permissions' => $matchedMaker,
                        'checker_permissions' => $matchedChecker,
                        'recommendation' => $rule['recommendation'],
                    ];
                }
            }
        }

        return [
            'staff_evaluated' => $staffEvaluated,
            'supervisory_admin_count' => $supervisoryAdmins,
            'conflict_count' => count($conflicts),
            'conflicts' => $conflicts,
            'rules_checked' => count($rules),
        ];
    }

    /**
     * Return recent immutable financial, GL, stocktake, reconciliation & P2P audit logs.
     */
    public function getFinancialAuditFeed(?string $search = null, int $limit = 40): array
    {
        $query = AuditLog::query()->where(function ($q) {
            $q->whereIn('entity_type', [
                'JournalEntry',
                'FiscalYear',
                'AccountingPeriod',
                'Stocktake',
                'ReconciliationSession',
                'Expense',
                'SupplierInvoice',
                'SupplierPayment',
                'SupplierAdjustment',
                'PurchaseReturn',
                'GoodsReceipt',
                'CourierSettlement',
                'OrderReturn',
                'RefundAdjustment',
            ])->orWhere('action', 'like', 'accounting.%')
              ->orWhere('action', 'like', 'fiscal.%')
              ->orWhere('action', 'like', 'stocktake.%')
              ->orWhere('action', 'like', 'bank_reconciliation.%')
              ->orWhere('action', 'like', 'expense.%')
              ->orWhere('action', 'like', 'inventory.%');
        });

        if ($search !== null && trim($search) !== '') {
            $s = trim($search);
            $query->where(function ($q) use ($s) {
                $q->where('description', 'like', "%{$s}%")
                  ->orWhere('action', 'like', "%{$s}%")
                  ->orWhere('user_name', 'like', "%{$s}%");
            });
        }

        $logs = $query->orderByDesc('id')->limit(min(100, max(10, $limit)))->get();

        return [
            'count' => $logs->count(),
            'logs' => $logs->values()->all(),
        ];
    }
}
