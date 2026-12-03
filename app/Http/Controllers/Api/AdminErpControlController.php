<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountingExceptionMonitorService;
use App\Services\ErpControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminErpControlController extends Controller
{
    public function __construct(
        protected ErpControlService $controlService,
        protected AccountingExceptionMonitorService $exceptionMonitor
    ) {
    }

    /**
     * Unified Pending Approvals Queue across GL, Stocktakes & P2P.
     */
    public function pendingApprovals(Request $request): JsonResponse
    {
        $this->checkPermission(
            $request,
            'accounting.view',
            'accounting.manage',
            'accounting.approve',
            'accounting.fiscal_close',
            'finance.approve_payments',
            'inventory.approve',
            'procurement.approve'
        );

        return response()->json([
            'success' => true,
            'approvals' => $this->controlService->getPendingApprovals(),
        ]);
    }

    /**
     * Checker approval of a pending Manual Journal Entry (Maker != Checker SoD).
     */
    public function approveManualJe(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.approve', 'accounting.fiscal_close', 'finance.approve_payments');

        try {
            $je = $this->controlService->approveManualJournalEntry($id, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Journal Entry {$je->entry_number} approved and posted.",
                'entry' => $je,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Checker rejection/voiding of a pending Manual Journal Entry.
     */
    public function rejectManualJe(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.approve', 'accounting.fiscal_close', 'finance.approve_payments');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        try {
            $je = $this->controlService->rejectManualJournalEntry($id, $validated['reason'], $request->user());
            return response()->json([
                'success' => true,
                'message' => "Journal Entry {$je->entry_number} rejected.",
                'entry' => $je,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Scan staff permissions for Segregation of Duties conflicts.
     */
    public function sodConflicts(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'accounting.fiscal_close', 'staff.manage');

        return response()->json([
            'success' => true,
            'sod' => $this->controlService->scanRbacAndSodConflicts(),
        ]);
    }

    /**
     * Immutable Financial & ERP Audit Feed.
     */
    public function auditFeed(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'audit_logs.view');

        return response()->json([
            'success' => true,
            'audit' => $this->controlService->getFinancialAuditFeed($request->input('search'), (int) $request->input('limit', 40)),
        ]);
    }

    /**
     * Automated Accounting & Reconciliation Exception Health Scan.
     */
    public function exceptions(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'accounting.fiscal_close', 'finance.reports_view');

        $dispatch = $request->boolean('dispatch_alerts', false);
        return response()->json([
            'success' => true,
            'health' => $this->exceptionMonitor->runHealthScan($dispatch),
        ]);
    }
}
