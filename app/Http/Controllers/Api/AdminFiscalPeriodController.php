<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Services\FiscalPeriodService;
use App\Services\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminFiscalPeriodController extends Controller
{
    public function __construct(private readonly FiscalPeriodService $fiscalPeriodService)
    {
    }

    /**
     * List all fiscal years, their 12 monthly periods, readiness checks, and year-end close preview.
     */
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.view', 'accounting.manage', 'accounting.fiscal_close');

        return response()->json([
            'success' => true,
            ...$this->fiscalPeriodService->getOverview(),
        ]);
    }

    /**
     * Create a new fiscal year with auto-generated monthly accounting periods.
     */
    public function storeFiscalYear(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'accounting.fiscal_close');

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
        ]);

        try {
            $fy = $this->fiscalPeriodService->createFiscalYear($validated, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Created {$fy->name} with {$fy->periods->count()} monthly periods.",
                'fiscal_year' => $fy,
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Soft-lock a month ('closing') for month-end review.
     */
    public function softLockPeriod(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'accounting.fiscal_close');

        $validated = $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $period = $this->fiscalPeriodService->softLockPeriod($id, $request->user(), $validated['notes'] ?? null);

            return response()->json([
                'success' => true,
                'message' => "{$period->period_name} is now soft-locked for review.",
                'period' => $period,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Close a monthly accounting period ('closed').
     */
    public function closePeriod(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'accounting.fiscal_close');

        $validated = $request->validate([
            'notes' => 'nullable|string|max:500',
        ]);

        try {
            $period = $this->fiscalPeriodService->closePeriod($id, $request->user(), $validated['notes'] ?? null);

            return response()->json([
                'success' => true,
                'message' => "{$period->period_name} is now closed.",
                'period' => $period,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Reopen a soft-locked or closed monthly period (requires admin/super_admin or accounting.fiscal_close).
     */
    public function reopenPeriod(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.fiscal_close');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        try {
            $period = $this->fiscalPeriodService->reopenPeriod($id, $request->user(), $validated['reason']);

            return response()->json([
                'success' => true,
                'message' => "{$period->period_name} has been reopened.",
                'period' => $period,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Execute Year-End Close into 3020 Retained Earnings (requires admin/super_admin or accounting.fiscal_close).
     */
    public function closeFiscalYear(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.fiscal_close');

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedKey = !empty($rawIdemKey) ? "fy_close:{$id}:" . trim((string) $rawIdemKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['fiscal_year_id' => $id],
                function () use ($request, $id) {
                    $result = $this->fiscalPeriodService->closeFiscalYear($id, $request->user());
                    $fy = $result['fiscal_year'];

                    return response()->json([
                        'success' => true,
                        'already_closed' => $result['already_closed'],
                        'message' => $result['already_closed']
                            ? "{$fy->name} is already closed."
                            : "{$fy->name} has been closed and profit moved to Retained Earnings (3020).",
                        'fiscal_year' => $fy,
                        'journal_entry' => $result['journal_entry'],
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
     * Reopen a closed Fiscal Year by reversing its closing JE (requires admin/super_admin or accounting.fiscal_close).
     */
    public function reopenFiscalYear(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.fiscal_close');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ]);

        try {
            $fy = $this->fiscalPeriodService->reopenFiscalYear($id, $request->user(), $validated['reason']);

            return response()->json([
                'success' => true,
                'message' => "{$fy->name} has been reopened.",
                'fiscal_year' => $fy,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
