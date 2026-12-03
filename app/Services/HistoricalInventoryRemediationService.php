<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class HistoricalInventoryRemediationService
{
    public function __construct(protected InventoryReconciliationDiagnosticService $diagnosticService)
    {
    }

    /**
     * Build a dry-run preview without modifying any database records.
     */
    public function preview(): array
    {
        return $this->runInternal(null, date('Y-m-d'), false);
    }

    /**
     * Execute approved historical inventory remediation atomically & idempotently.
     *
     * @throws InvalidArgumentException when explicit approval is not set or period is closed
     */
    public function execute(User $actor, string $cutoverDate, bool $explicitApproval = false): array
    {
        if (!$explicitApproval) {
            throw new InvalidArgumentException('Historical inventory remediation requires explicit approval confirmation.');
        }

        PeriodLockGuard::assertOpen($cutoverDate);

        return DB::transaction(function () use ($actor, $cutoverDate) {
            return $this->runInternal($actor, $cutoverDate, true);
        });
    }

    protected function runInternal(?User $actor, string $cutoverDate, bool $persist): array
    {
        $dateStr = Carbon::parse($cutoverDate)->toDateString();
        $beforeDiag = $this->diagnosticService->getDiagnosticReport();

        $coa1200 = ChartOfAccount::where('account_code', '1200')->firstOrFail();
        $coa3000 = ChartOfAccount::where('account_code', '3000')->firstOrFail();
        $coa5030 = ChartOfAccount::where('account_code', '5030')->first();

        // 1. Identify legacy ManualAdjustment movements lacking GL linkage
        $hasMovJeCol = Schema::hasColumn('inventory_movements', 'journal_entry_id');
        $unpostedManualQuery = InventoryMovement::where('reference_type', 'ManualAdjustment')
            ->when($hasMovJeCol, fn ($q) => $q->whereNull('journal_entry_id'))
            ->orderBy('id');
        $unpostedManuals = $persist ? $unpostedManualQuery->lockForUpdate()->get() : $unpostedManualQuery->get();

        $manualLinkedCount = 0;
        $manualNetGl = 0.0;

        foreach ($unpostedManuals as $mov) {
            $val = round((float) $mov->total_cost, 2);
            if ($val < 0.01) {
                $val = round(abs((int) $mov->quantity) * (float) $mov->unit_cost, 2);
            }
            $manualLinkedCount++;
            $isPositive = (int) $mov->quantity >= 0;
            $manualNetGl += $isPositive ? $val : -$val;

            if ($persist && $val >= 0.01) {
                $offsetCode = $coa5030 ? '5030' : '3000';
                $je = AccountingService::postJournalEntry([
                    'entry_date' => $dateStr,
                    'narration' => "HIR Catch-up Manual Adjustment Movement #{$mov->id}",
                    'reference_type' => 'HistoricalManualBackfill',
                    'reference_id' => $mov->id,
                    'reference_number' => "HIR-ADJ-{$mov->id}",
                    'source_module' => 'HISTORICAL_INVENTORY_CUTOVER',
                    'created_by_user_id' => $actor?->id,
                    'idempotency_key' => "hir_manual_mov_{$mov->id}",
                    'status' => 'posted',
                ], $isPositive ? [
                    ['account_code' => '1200', 'debit' => $val, 'credit' => 0, 'memo' => "Backfill Manual Adjustment #{$mov->id}"],
                    ['account_code' => $offsetCode, 'debit' => 0, 'credit' => $val, 'memo' => "Catch-up offset"],
                ] : [
                    ['account_code' => $offsetCode, 'debit' => $val, 'credit' => 0, 'memo' => "Backfill Manual Adjustment #{$mov->id}"],
                    ['account_code' => '1200', 'debit' => 0, 'credit' => $val, 'memo' => "Catch-up reduction"],
                ]);

                if ($hasMovJeCol) {
                    $mov->update(['journal_entry_id' => $je->id]);
                }
            }
        }

        // 2. Seed Opening FIFO Cost Layers ONLY for unlayered physical units with documented cost_price > 0
        $variantsProductIds = ProductVariant::pluck('product_id')->unique()->toArray();
        $simpleProducts = Product::whereNotIn('id', !empty($variantsProductIds) ? $variantsProductIds : [0])
            ->where('stock_quantity', '>', 0)
            ->orderBy('id')
            ->get();
        $variants = ProductVariant::with('product:id,name,cost_price')
            ->where('stock_quantity', '>', 0)
            ->orderBy('id')
            ->get();

        $layersSeededCount = 0;
        $unitsSeeded = 0;
        $seededValuationAdded = 0.0;
        $skippedUncosted = [];
        $overLayeredAnomalies = [];

        $seedItem = function (
            int $productId,
            ?int $variantId,
            string $sku,
            string $label,
            int $physicalQty,
            float $unitCost
        ) use (
            $persist,
            $actor,
            &$layersSeededCount,
            &$unitsSeeded,
            &$seededValuationAdded,
            &$skippedUncosted,
            &$overLayeredAnomalies
        ) {
            $activeLayerUnits = (int) InventoryCostLayer::where('product_id', $productId)
                ->when($variantId !== null, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
                ->where('is_depleted', false)
                ->sum('remaining_quantity');

            if ($activeLayerUnits > $physicalQty) {
                $overLayeredAnomalies[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'sku' => $sku,
                    'physical_qty' => $physicalQty,
                    'layered_qty' => $activeLayerUnits,
                ];
                return;
            }

            $gapQty = $physicalQty - $activeLayerUnits;
            if ($gapQty <= 0) {
                return;
            }

            if ($unitCost <= 0.0) {
                $skippedUncosted[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'sku' => $sku,
                    'name' => $label,
                    'unlayered_units' => $gapQty,
                ];
                return;
            }

            $layerTotal = round($gapQty * $unitCost, 2);
            $layersSeededCount++;
            $unitsSeeded += $gapQty;
            $seededValuationAdded = round($seededValuationAdded + $layerTotal, 2);

            if ($persist) {
                InventoryCostLayer::create([
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'goods_receipt_item_id' => null,
                    'unit_cost' => $unitCost,
                    'initial_quantity' => $gapQty,
                    'remaining_quantity' => $gapQty,
                    'is_depleted' => false,
                ]);

                InventoryMovement::create([
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'user_id' => $actor?->id,
                    'movement_type' => 'opening_balance',
                    'quantity' => $gapQty,
                    'balance_after' => $physicalQty,
                    'unit_cost' => $unitCost,
                    'total_cost' => $layerTotal,
                    'reference_type' => 'HistoricalRemediation',
                    'reference_id' => $variantId ?? $productId,
                    'notes' => "HIR-4 Opening FIFO backfill ({$gapQty} units @ ৳{$unitCost})",
                ]);
            }
        };

        foreach ($simpleProducts as $p) {
            $seedItem(
                $p->id,
                null,
                (string) ($p->sku ?? "PROD-{$p->id}"),
                $p->name,
                (int) $p->stock_quantity,
                round((float) ($p->cost_price ?? 0), 2)
            );
        }

        foreach ($variants as $v) {
            $docCost = (float) ($v->cost_price ?: ($v->product?->cost_price ?? 0));
            $seedItem(
                $v->product_id,
                $v->id,
                (string) ($v->sku ?? "VAR-{$v->id}"),
                ($v->product?->name ?? 'Product') . " ({$v->name})",
                (int) $v->stock_quantity,
                round($docCost, 2)
            );
        }

        // 3. Reconcile GL 1200 to Post-Seed Authoritative FIFO Valuation via Opening Balance Equity (3000)
        $postSeedFifoVal = $persist
            ? round((float) InventoryCostLayer::where('is_depleted', false)->where('remaining_quantity', '>', 0)->selectRaw('COALESCE(SUM(remaining_quantity * unit_cost), 0) as val')->value('val'), 2)
            : round((float) ($beforeDiag['balances']['fifo_layer_valuation'] ?? 0) + $seededValuationAdded, 2);

        $currentGl1200 = round((float) JournalEntryLine::where('chart_of_account_id', $coa1200->id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')
            ->value('bal'), 2);

        $cutoverDelta = round($postSeedFifoVal - $currentGl1200, 2);
        $cutoverJe = null;

        if ($persist && abs($cutoverDelta) >= 0.01) {
            $absDelta = abs($cutoverDelta);
            $cutoverNumber = 'HIR-CUT-' . now()->format('YmdHis');
            $cutoverJe = AccountingService::postJournalEntry([
                'entry_date' => $dateStr,
                'narration' => "Historical Inventory Cutover Reconciliation (GL 1200 tied to Authoritative FIFO Valuation ৳{$postSeedFifoVal})",
                'reference_type' => 'HistoricalCutover',
                'reference_number' => $cutoverNumber,
                'source_module' => 'HISTORICAL_INVENTORY_CUTOVER',
                'created_by_user_id' => $actor?->id,
                'idempotency_key' => 'hir_cutover_' . md5("{$dateStr}_{$postSeedFifoVal}_{$currentGl1200}"),
                'status' => 'posted',
            ], $cutoverDelta > 0 ? [
                ['chart_of_account_id' => $coa1200->id, 'debit' => $absDelta, 'credit' => 0, 'memo' => 'Inventory historical cutover alignment'],
                ['chart_of_account_id' => $coa3000->id, 'debit' => 0, 'credit' => $absDelta, 'memo' => 'Opening Balance Equity cutover'],
            ] : [
                ['chart_of_account_id' => $coa3000->id, 'debit' => $absDelta, 'credit' => 0, 'memo' => 'Opening Balance Equity cutover'],
                ['chart_of_account_id' => $coa1200->id, 'debit' => 0, 'credit' => $absDelta, 'memo' => 'Inventory historical cutover alignment'],
            ]);
        }

        $afterDiag = $persist ? $this->diagnosticService->getDiagnosticReport() : $beforeDiag;

        if ($persist && $actor) {
            AuditLog::log(
                $actor,
                'inventory.historical_remediation_executed',
                'ChartOfAccount',
                $coa1200->id,
                "Executed HIR-4 historical inventory remediation: {$layersSeededCount} FIFO layers ({$unitsSeeded} units, ৳{$seededValuationAdded}), {$manualLinkedCount} manual movements linked, Cutover JE " . ($cutoverJe?->entry_number ?? 'NONE') . " (৳{$cutoverDelta}).",
                $beforeDiag['balances'] ?? null,
                $afterDiag['balances'] ?? null
            );
        }

        return [
            'mode' => $persist ? 'EXECUTED' : 'DRY_RUN',
            'cutover_date' => $dateStr,
            'already_clean' => $layersSeededCount === 0 && $manualLinkedCount === 0 && abs($cutoverDelta) < 0.01,
            'manual_adjustments_linked' => $manualLinkedCount,
            'manual_adjustments_net_gl' => round($manualNetGl, 2),
            'opening_layers_seeded' => $layersSeededCount,
            'opening_units_seeded' => $unitsSeeded,
            'opening_valuation_added' => $seededValuationAdded,
            'cutover_gl_1200_delta' => $cutoverDelta,
            'cutover_journal_entry_number' => $cutoverJe?->entry_number,
            'skipped_zero_cost_sku_count' => count($skippedUncosted),
            'over_layered_anomalies_count' => count($overLayeredAnomalies),
            'before_balances' => $beforeDiag['balances'] ?? [],
            'after_balances' => $afterDiag['balances'] ?? [],
        ];
    }
}
