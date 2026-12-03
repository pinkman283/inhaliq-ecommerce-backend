<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Stocktake;
use App\Services\IdempotencyService;
use App\Services\InventoryReconciliationDiagnosticService;
use App\Services\StocktakeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminStocktakeController extends Controller
{
    public function __construct(
        protected StocktakeService $stocktakeService,
        protected InventoryReconciliationDiagnosticService $diagnosticService
    ) {
    }

    /**
     * List controlled stocktakes with filters.
     */
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'inventory.view', 'inventory.manage', 'inventory.valuation', 'accounting.view');

        $query = Stocktake::with([
            'category:id,name',
            'varianceAccount:id,account_code,account_name',
            'journalEntry:id,entry_number,entry_date',
            'createdByUser:id,name',
            'approvedByUser:id,name',
            'postedByUser:id,name',
        ])
            ->withCount('items')
            ->orderByDesc('id');

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        return response()->json([
            'success' => true,
            'stocktakes' => $query->paginate(20),
        ]);
    }

    /**
     * Read-only Inventory Subledger vs GL 1200/5030 Diagnostic & Dry-Run Backfill Proposal.
     */
    public function diagnostic(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'inventory.valuation', 'accounting.view', 'accounting.manage', 'finance.reports_view');

        return response()->json([
            'success' => true,
            'diagnostic' => $this->diagnosticService->getDiagnosticReport(),
        ]);
    }

    /**
     * Create stocktake and optionally capture initial SKU snapshot.
     */
    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'inventory.adjust');

        $validated = $request->validate([
            'title' => 'required|string|max:150',
            'scope_type' => 'nullable|in:all,category,selected',
            'category_id' => 'nullable|integer|exists:categories,id',
            'product_ids' => 'nullable|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
            'count_date' => 'required|date',
            'variance_coa_id' => 'nullable|integer|exists:chart_of_accounts,id',
            'capture_snapshot' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $stocktake = $this->stocktakeService->createStocktake($validated, $request->user());

            return response()->json([
                'success' => true,
                'message' => "Created {$stocktake->stocktake_number}.",
                'stocktake' => $stocktake,
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Load stocktake detail with live stale detection.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.view', 'inventory.manage', 'inventory.valuation', 'accounting.view');

        return response()->json([
            'success' => true,
            'stocktake' => $this->stocktakeService->getDetail($id),
        ]);
    }

    /**
     * Freeze initial SKU snapshot.
     */
    public function captureSnapshot(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'inventory.adjust');

        try {
            $stocktake = $this->stocktakeService->captureSnapshot($id, $request->user(), false);

            return response()->json([
                'success' => true,
                'message' => "Stock snapshot frozen for {$stocktake->stocktake_number}.",
                'stocktake' => $stocktake,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Refresh stale snapshot while preserving physical counts entered so far.
     */
    public function refreshSnapshot(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'inventory.adjust');

        try {
            $stocktake = $this->stocktakeService->captureSnapshot($id, $request->user(), true);

            return response()->json([
                'success' => true,
                'message' => "Snapshot refreshed cleanly while keeping your entered counts.",
                'stocktake' => $stocktake,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Save physical counts & optional unit cost overrides.
     */
    public function updateCounts(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'inventory.adjust');

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer|exists:stocktake_items,id',
            'items.*.stocktake_item_id' => 'nullable|integer|exists:stocktake_items,id',
            'items.*.counted_qty' => 'nullable|integer|min:0',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:255',
        ]);

        try {
            $stocktake = $this->stocktakeService->updateCounts($id, $validated['items'], $request->user());

            return response()->json([
                'success' => true,
                'message' => 'Saved physical counts.',
                'stocktake' => $stocktake,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Submit completed count sheet for approval.
     */
    public function submit(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'inventory.adjust');

        try {
            $stocktake = $this->stocktakeService->submitForReview($id, $request->user());

            return response()->json([
                'success' => true,
                'message' => "{$stocktake->stocktake_number} sent for approval.",
                'stocktake' => $stocktake,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Approve reviewed stocktake (enforces Segregation of Duties).
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.approve', 'accounting.manage');

        try {
            $stocktake = $this->stocktakeService->approve($id, $request->user());

            return response()->json([
                'success' => true,
                'message' => "{$stocktake->stocktake_number} approved and ready to post.",
                'stocktake' => $stocktake,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Atomically post approved stocktake to physical stock, FIFO layers, movements, and GL 1200/5030.
     */
    public function post(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'inventory.approve');

        $validated = $request->validate([
            'posting_date' => 'nullable|date',
        ]);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "stocktake_post:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['stocktake_id' => $id, 'posting_date' => $validated['posting_date'] ?? null],
                function () use ($id, $validated, $request) {
                    $result = $this->stocktakeService->post($id, $request->user(), $validated['posting_date'] ?? null);
                    $stk = $result['stocktake'];

                    return response()->json([
                        'success' => true,
                        'already_posted' => $result['already_posted'],
                        'message' => $result['already_posted']
                            ? "{$stk->stocktake_number} is already posted."
                            : "{$stk->stocktake_number} posted to stock and accounting books.",
                        'stocktake' => $stk,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Reverse a posted stocktake safely (creates compensating movements & reversal JE).
     */
    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'accounting.manage', 'accounting.fiscal_close');

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:500',
            'reversal_date' => 'nullable|date',
        ]);

        $rawKey = $request->header('X-Idempotency-Key');
        $scopedKey = !empty($rawKey) ? "stocktake_rev:{$id}:" . trim((string) $rawKey) : null;

        try {
            return IdempotencyService::run(
                $scopedKey,
                ['stocktake_id' => $id, 'reason' => $validated['reason'], 'reversal_date' => $validated['reversal_date'] ?? null],
                function () use ($id, $validated, $request) {
                    $stk = $this->stocktakeService->reverse(
                        $id,
                        $validated['reason'],
                        $request->user(),
                        $validated['reversal_date'] ?? null
                    );

                    return response()->json([
                        'success' => true,
                        'message' => "Reversed {$stk->stocktake_number}.",
                        'stocktake' => $stk,
                    ]);
                },
                $request->user()?->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Cancel an unposted stocktake.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'inventory.manage', 'accounting.manage');

        try {
            $stk = $this->stocktakeService->cancel($id, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Cancelled {$stk->stocktake_number}.",
                'stocktake' => $stk,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
