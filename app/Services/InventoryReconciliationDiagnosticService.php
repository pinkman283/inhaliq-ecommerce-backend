<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InventoryReconciliationDiagnosticService
{
    /**
     * Build a STRICTLY READ-ONLY diagnostic comparison of GL 1200/5030, Product Valuation,
     * and active FIFO Cost Layers — plus a Dry-Run Backfill Proposal requiring explicit approval.
     */
    public function getDiagnosticReport(): array
    {
        $coa1200 = ChartOfAccount::where('account_code', '1200')->first();
        $coa5030 = ChartOfAccount::where('account_code', '5030')->first();

        $getNetDebit = function (?ChartOfAccount $coa): float {
            if (!$coa) {
                return 0.00;
            }
            $row = JournalEntryLine::where('chart_of_account_id', $coa->id)
                ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
                ->selectRaw('COALESCE(SUM(debit), 0) as deb, COALESCE(SUM(credit), 0) as cred')
                ->first();
            return round((float) ($row->deb ?? 0) - (float) ($row->cred ?? 0), 2);
        };

        $gl1200 = $getNetDebit($coa1200);
        $gl5030 = $getNetDebit($coa5030);

        // Subledger cost_price valuation (matching Control Center)
        $variantVal = (float) ProductVariant::where('product_variants.stock_quantity', '>', 0)
            ->join('products', 'product_variants.product_id', '=', 'products.id')
            ->selectRaw('SUM(product_variants.stock_quantity * COALESCE(NULLIF(product_variants.cost_price, 0), products.cost_price, 0)) as val')
            ->value('val');
        $variantsWithProd = ProductVariant::pluck('product_id')->unique()->toArray();
        $simpleVal = (float) Product::whereNotIn('id', !empty($variantsWithProd) ? $variantsWithProd : [0])
            ->where('stock_quantity', '>', 0)
            ->selectRaw('SUM(stock_quantity * COALESCE(cost_price, 0)) as val')
            ->value('val');
        $subledgerCostValuation = round($variantVal + $simpleVal, 2);

        // Active FIFO Layer valuation
        $fifoSummary = InventoryCostLayer::where('is_depleted', false)
            ->where('remaining_quantity', '>', 0)
            ->selectRaw('COUNT(*) as layer_count, COALESCE(SUM(remaining_quantity), 0) as layer_units, COALESCE(SUM(remaining_quantity * unit_cost), 0) as fifo_val')
            ->first();
        $fifoLayerUnits = (int) ($fifoSummary->layer_units ?? 0);
        $fifoLayerValuation = round((float) ($fifoSummary->fifo_val ?? 0), 2);

        // Physical stock & zero/null-cost items
        $simpleUnits = (int) Product::whereNotIn('id', !empty($variantsWithProd) ? $variantsWithProd : [0])
            ->where('stock_quantity', '>', 0)
            ->sum('stock_quantity');
        $variantUnits = (int) ProductVariant::where('stock_quantity', '>', 0)->sum('stock_quantity');
        $totalPhysicalUnits = $simpleUnits + $variantUnits;
        $unlayeredUnits = max(0, $totalPhysicalUnits - $fifoLayerUnits);

        $uncostedSimple = Product::whereNotIn('id', !empty($variantsWithProd) ? $variantsWithProd : [0])
            ->where('stock_quantity', '>', 0)
            ->where(fn ($q) => $q->whereNull('cost_price')->orWhere('cost_price', '<=', 0))
            ->get(['id', 'name', 'sku', 'stock_quantity', 'cost_price']);
        $uncostedVariants = ProductVariant::where('product_variants.stock_quantity', '>', 0)
            ->join('products', 'product_variants.product_id', '=', 'products.id')
            ->whereRaw('COALESCE(NULLIF(product_variants.cost_price, 0), products.cost_price, 0) <= 0')
            ->select('product_variants.id', 'product_variants.product_id', 'products.name as product_name', 'product_variants.name as variant_name', 'product_variants.sku', 'product_variants.stock_quantity', 'product_variants.cost_price')
            ->get();

        // Unposted InventoryMovements (historical manual adjustments or POS replenish prior to Stage 6.3)
        $hasMovJeCol = Schema::hasColumn('inventory_movements', 'journal_entry_id');
        $unpostedManualStats = InventoryMovement::where('reference_type', 'ManualAdjustment')
            ->when($hasMovJeCol, fn ($q) => $q->whereNull('journal_entry_id'))
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as net_qty, COALESCE(SUM(CASE WHEN quantity >= 0 THEN total_cost ELSE -total_cost END), 0) as net_gl_delta')
            ->first();

        $unpostedPosReplStats = InventoryMovement::where('reference_type', 'PosAutoReplenish')
            ->when($hasMovJeCol, fn ($q) => $q->whereNull('journal_entry_id'))
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as net_qty, COALESCE(SUM(total_cost), 0) as net_gl_delta')
            ->first();

        $netUnpostedManualGlDelta = round((float) ($unpostedManualStats->net_gl_delta ?? 0), 2);
        $netUnpostedPosReplGlDelta = round((float) ($unpostedPosReplStats->net_gl_delta ?? 0), 2);

        $glVsSubledgerDiff = round($gl1200 - $subledgerCostValuation, 2);
        $glVsFifoDiff = round($gl1200 - $fifoLayerValuation, 2);

        // Historical COGS movement vs GL 1200 comparison
        $orderMovCost = (float) InventoryMovement::where('reference_type', 'Order')
            ->whereIn('movement_type', ['online_sale', 'pos_sale'])
            ->sum('total_cost');
        $glOrderCredit = $coa1200 ? (float) JournalEntryLine::where('chart_of_account_id', $coa1200->id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted')->where('reference_type', 'Order'))
            ->sum('credit') : 0.00;
        $unpostedSaleCogsGap = round($orderMovCost - $glOrderCredit, 2);

        // Build explainable dry-run backfill proposal (NON-EXECUTING)
        $proposedActions = [];
        if ($unlayeredUnits > 0) {
            $proposedActions[] = [
                'action_type' => 'SEED_OPENING_FIFO_LAYERS',
                'summary' => "Seed opening FIFO cost layers for {$unlayeredUnits} unlayered physical units using documented cost_price (excluding zero-cost SKUs until costed).",
                'affected_units' => $unlayeredUnits,
                'estimated_gl_impact' => 0.00,
                'note' => 'Layer creation only; must not double-debit GL 1200 where HistoricalInventoryOpening already exists.',
            ];
        }
        if ($uncostedSimple->count() + $uncostedVariants->count() > 0) {
            $uncostedUnitsCount = (int) $uncostedSimple->sum('stock_quantity') + (int) $uncostedVariants->sum('stock_quantity');
            $proposedActions[] = [
                'action_type' => 'DOCUMENT_ZERO_COST_SKUS',
                'summary' => ($uncostedSimple->count() + $uncostedVariants->count()) . " SKUs ({$uncostedUnitsCount} units) have positive stock with zero/missing cost_price.",
                'affected_units' => $uncostedUnitsCount,
                'estimated_gl_impact' => null,
                'note' => 'Requires verified supplier invoice or historical purchase cost before valuation backfill.',
            ];
        }
        if ((int) ($unpostedManualStats->cnt ?? 0) > 0) {
            $proposedActions[] = [
                'action_type' => 'BACKFILL_MANUAL_ADJUSTMENT_JEs',
                'summary' => "{$unpostedManualStats->cnt} legacy manual adjustment movement(s) lacked GL entries (net ৳{$netUnpostedManualGlDelta}).",
                'affected_units' => (int) ($unpostedManualStats->net_qty ?? 0),
                'estimated_gl_impact' => $netUnpostedManualGlDelta,
                'note' => 'Requires accounting approval to post catch-up JE to 1200 vs 3000/5030.',
            ];
        }
        if (abs($unpostedSaleCogsGap) > 0.01) {
            $proposedActions[] = [
                'action_type' => 'REVIEW_LEGACY_ORDER_COGS_GAP',
                'summary' => "Order sale movements exceed posted Order GL 1200 credits by ৳{$unpostedSaleCogsGap}.",
                'affected_units' => 0,
                'estimated_gl_impact' => -$unpostedSaleCogsGap,
                'note' => 'Diagnostic variance from historical pre-Phase-4 orders; requires explicit controller sign-off before any prior-period adjustment.',
            ];
        }

        return [
            'mode' => 'READ_ONLY_DIAGNOSTIC',
            'dry_run_only' => true,
            'balances' => [
                'gl_1200_balance' => $gl1200,
                'gl_5030_balance' => $gl5030,
                'subledger_cost_valuation' => $subledgerCostValuation,
                'fifo_layer_valuation' => $fifoLayerValuation,
                'gl_vs_subledger_difference' => $glVsSubledgerDiff,
                'gl_vs_fifo_difference' => $glVsFifoDiff,
            ],
            'units' => [
                'total_physical_units' => $totalPhysicalUnits,
                'fifo_layered_units' => $fifoLayerUnits,
                'unlayered_units' => $unlayeredUnits,
                'zero_cost_sku_count' => $uncostedSimple->count() + $uncostedVariants->count(),
                'zero_cost_units' => (int) $uncostedSimple->sum('stock_quantity') + (int) $uncostedVariants->sum('stock_quantity'),
            ],
            'explainable_buckets' => [
                'unposted_manual_adjustments' => [
                    'count' => (int) ($unpostedManualStats->cnt ?? 0),
                    'net_qty' => (int) ($unpostedManualStats->net_qty ?? 0),
                    'net_value' => $netUnpostedManualGlDelta,
                ],
                'unposted_pos_replenishments' => [
                    'count' => (int) ($unpostedPosReplStats->cnt ?? 0),
                    'net_qty' => (int) ($unpostedPosReplStats->net_qty ?? 0),
                    'net_value' => $netUnpostedPosReplGlDelta,
                ],
                'legacy_order_cogs_gap' => $unpostedSaleCogsGap,
            ],
            'uncosted_skus_sample' => $uncostedSimple->take(10)->map(fn ($p) => [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'stock_quantity' => (int) $p->stock_quantity,
            ])->merge($uncostedVariants->take(10)->map(fn ($v) => [
                'product_id' => $v->product_id,
                'variant_id' => $v->id,
                'name' => "{$v->product_name} ({$v->variant_name})",
                'sku' => $v->sku,
                'stock_quantity' => (int) $v->stock_quantity,
            ]))->take(15)->values()->all(),
            'dry_run_backfill_proposal' => [
                'status' => 'DRY_RUN_PROPOSAL_ONLY',
                'executed' => false,
                'requires_explicit_approval' => true,
                'proposed_actions' => $proposedActions,
            ],
        ];
    }
}
