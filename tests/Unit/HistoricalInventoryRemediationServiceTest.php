<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\User;
use App\Services\HistoricalInventoryRemediationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HistoricalInventoryRemediationServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());
    }

    public function test_hir4_requires_explicit_approval_and_dry_run_makes_no_writes(): void
    {
        $service = app(HistoricalInventoryRemediationService::class);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $beforeLayers = InventoryCostLayer::count();
        $beforeJes = JournalEntry::count();

        $dryRun = $service->preview();
        $this->assertSame('DRY_RUN', $dryRun['mode']);
        $this->assertSame($beforeLayers, InventoryCostLayer::count());
        $this->assertSame($beforeJes, JournalEntry::count());

        $this->expectException(\InvalidArgumentException::class);
        $service->execute($admin, date('Y-m-d'), false);
    }

    public function test_hir4_seeds_costed_opening_layers_skips_uncosted_ties_gl_1200_and_is_idempotent(): void
    {
        $service = app(HistoricalInventoryRemediationService::class);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $cat = Category::firstOrCreate(['slug' => 'hir4-cat'], ['name' => 'HIR4 Cat', 'is_active' => true]);

        $costedUnlayered = Product::create([
            'category_id' => $cat->id,
            'name' => 'HIR4 Costed Unlayered',
            'slug' => 'hir4-costed-' . uniqid(),
            'sku' => 'HIR4-C-' . strtoupper(Str::random(5)),
            'price' => 300.00,
            'cost_price' => 120.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        $zeroCost = Product::create([
            'category_id' => $cat->id,
            'name' => 'HIR4 Zero Cost',
            'slug' => 'hir4-zero-' . uniqid(),
            'sku' => 'HIR4-Z-' . strtoupper(Str::random(5)),
            'price' => 250.00,
            'cost_price' => 0.00,
            'stock_quantity' => 7,
            'is_active' => true,
        ]);

        // Unposted legacy manual adjustment movement
        $legacyMov = InventoryMovement::create([
            'product_id' => $costedUnlayered->id,
            'user_id' => $admin->id,
            'movement_type' => 'manual_adjustment',
            'quantity' => 2,
            'balance_after' => 5,
            'unit_cost' => 120.00,
            'total_cost' => 240.00,
            'reference_type' => 'ManualAdjustment',
            'reference_id' => 999999,
        ]);

        $res1 = $service->execute($admin, date('Y-m-d'), true);
        $this->assertSame('EXECUTED', $res1['mode']);
        $this->assertGreaterThanOrEqual(1, $res1['opening_layers_seeded']);
        $this->assertGreaterThanOrEqual(5, $res1['opening_units_seeded']);
        $this->assertEqualsWithDelta(0.00, (float) $res1['after_balances']['gl_vs_fifo_difference'], 0.01);
        $this->assertEqualsWithDelta(
            (float) $res1['after_balances']['fifo_layer_valuation'],
            (float) $res1['after_balances']['gl_1200_balance'],
            0.01
        );

        // Costed unlayered SKU now has 5 units @ 120.00 in FIFO layers; zero-cost SKU has 0 layers
        $this->assertEquals(5, (int) InventoryCostLayer::where('product_id', $costedUnlayered->id)->sum('remaining_quantity'));
        $this->assertEquals(0, (int) InventoryCostLayer::where('product_id', $zeroCost->id)->count());
        $this->assertNotNull($legacyMov->fresh()->journal_entry_id);

        // Second execution is strictly idempotent (zero new layers/JEs, already_clean=true)
        $res2 = $service->execute($admin, date('Y-m-d'), true);
        $this->assertTrue($res2['already_clean']);
        $this->assertSame(0, $res2['opening_layers_seeded']);
        $this->assertSame(0, $res2['manual_adjustments_linked']);
        $this->assertNull($res2['cutover_journal_entry_number']);
        $this->assertEqualsWithDelta(0.00, (float) $res2['after_balances']['gl_vs_fifo_difference'], 0.01);
    }
}
