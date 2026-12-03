<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stocktake;
use App\Models\User;
use App\Services\InventoryCostingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6StocktakeAndInventoryIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    private User $warehouseCounter;
    private User $inventoryApprover;
    private User $viewOnlyUser;
    private User $noAccessUser;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());

        $this->warehouseCounter = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.view', 'inventory.manage', 'inventory.adjust'],
        ]);

        $this->inventoryApprover = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'inventory.view',
                'inventory.manage',
                'inventory.adjust',
                'inventory.approve',
                'inventory.valuation',
                'accounting.view',
                'accounting.manage',
                'pos.access',
                'pos.create_sale',
            ],
        ]);

        $this->viewOnlyUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.view', 'inventory.valuation'],
        ]);

        $this->noAccessUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase63-stocktake-cat'],
            ['name' => 'Phase 6.3 Test Category', 'is_active' => true]
        );
    }

    public function test_phase6_3_schema_migration_and_5030_exist_on_ecommerce_test(): void
    {
        $schema = DB::getSchemaBuilder();

        $this->assertTrue($schema->hasTable('stocktakes'));
        $this->assertTrue($schema->hasTable('stocktake_items'));
        $this->assertTrue($schema->hasColumn('inventory_movements', 'journal_entry_id'));

        $coa1200 = ChartOfAccount::where('account_code', '1200')->first();
        $coa5030 = ChartOfAccount::where('account_code', '5030')->first();
        $this->assertNotNull($coa1200);
        $this->assertNotNull($coa5030);
    }

    public function test_rbac_blocks_unauthorized_and_view_only_users(): void
    {
        Sanctum::actingAs($this->noAccessUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/stocktakes')->assertStatus(403);
        $this->getJson('/api/admin/accounting/stocktakes/diagnostic')->assertStatus(403);

        Sanctum::actingAs($this->viewOnlyUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/stocktakes')->assertStatus(200);
        $this->getJson('/api/admin/accounting/stocktakes/diagnostic')->assertStatus(200);
        $this->postJson('/api/admin/accounting/stocktakes', [
            'title' => 'Unauthorized',
            'count_date' => '2031-04-15',
        ])->assertStatus(403);
    }

    public function test_manual_adjustments_post_atomic_1200_and_5030_fifo_and_respect_period_lock(): void
    {
        Sanctum::actingAs($this->inventoryApprover, ['admin:access']);

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Manual GL SKU ' . Str::random(4),
            'slug' => 'manual-gl-' . Str::random(6),
            'sku' => 'MGL-' . strtoupper(Str::random(6)),
            'price' => 300.00,
            'cost_price' => 140.00,
            'stock_quantity' => 8,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $product->id,
            'unit_cost' => 100.00,
            'initial_quantity' => 3,
            'remaining_quantity' => 3,
            'is_depleted' => false,
            'created_at' => now()->subDays(2),
        ]);
        InventoryCostLayer::create([
            'product_id' => $product->id,
            'unit_cost' => 140.00,
            'initial_quantity' => 5,
            'remaining_quantity' => 5,
            'is_depleted' => false,
            'created_at' => now()->subDay(),
        ]);

        // Negative adjustment -5 must deplete 3*100 + 2*140 = 580.00 and post Dr 5030 580 / Cr 1200 580
        $resDec = $this->postJson("/api/admin/inventory/{$product->id}/adjust", [
            'adjustment' => -5,
            'reason' => 'Water damage writeoff',
            'entry_date' => '2031-04-10',
        ]);
        $resDec->assertStatus(200);
        $movId = $resDec->json('movement.id');
        $jeId = $resDec->json('movement.journal_entry_id');
        $this->assertNotNull($jeId);
        $this->assertEquals(580.00, (float) $resDec->json('movement.total_cost'));

        $coa1200 = ChartOfAccount::where('account_code', '1200')->firstOrFail();
        $coa5030 = ChartOfAccount::where('account_code', '5030')->firstOrFail();
        $je = JournalEntry::with('lines')->findOrFail($jeId);
        $this->assertEquals(580.00, (float) $je->lines->firstWhere('chart_of_account_id', $coa5030->id)->debit);
        $this->assertEquals(580.00, (float) $je->lines->firstWhere('chart_of_account_id', $coa1200->id)->credit);

        // Positive adjustment via /inventory-valuation/adjust posts Dr 1200 / Cr 5030
        $resInc = $this->postJson('/api/admin/inventory-valuation/adjust', [
            'product_id' => $product->id,
            'adjustment_quantity' => 2,
            'unit_cost' => 150.00,
            'reason' => 'Found extra shelf units',
            'entry_date' => '2031-04-12',
        ]);
        $resInc->assertStatus(200);
        $incJe = JournalEntry::with('lines')->findOrFail($resInc->json('movement.journal_entry_id'));
        $this->assertEquals(300.00, (float) $incJe->lines->firstWhere('chart_of_account_id', $coa1200->id)->debit);
        $this->assertEquals(300.00, (float) $incJe->lines->firstWhere('chart_of_account_id', $coa5030->id)->credit);
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);

        // Closed period blocks manual adjustment atomically (stock stays 5!)
        $fy = FiscalYear::create([
            'name' => 'FY 2033 Inv Lock',
            'start_date' => '2033-01-01',
            'end_date' => '2033-12-31',
            'status' => 'open',
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $fy->id,
            'period_name' => 'January 2033',
            'period_number' => 1,
            'start_date' => '2033-01-01',
            'end_date' => '2033-01-31',
            'status' => 'closed',
        ]);

        $this->postJson("/api/admin/inventory/{$product->id}/adjust", [
            'adjustment' => -1,
            'reason' => 'Closed month attempt',
            'entry_date' => '2033-01-15',
        ])->assertStatus(422);
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
    }

    public function test_pos_backorder_replenishment_posts_1200_debit_before_cogs_relief(): void
    {
        Sanctum::actingAs($this->inventoryApprover, ['admin:access']);

        $coa1200 = ChartOfAccount::where('account_code', '1200')->firstOrFail();
        $before1200 = (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'l.journal_entry_id', '=', 'j.id')
            ->where('l.chart_of_account_id', $coa1200->id)
            ->where('j.status', 'posted')
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as net')
            ->value('net');

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'POS Backorder Item ' . Str::random(4),
            'slug' => 'pos-back-' . Str::random(6),
            'sku' => 'POSB-' . strtoupper(Str::random(5)),
            'price' => 250.00,
            'cost_price' => 100.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $reg = PosRegister::create([
            'name' => 'Stage 6.3 POS Reg',
            'code' => 'REG-S63-' . strtoupper(Str::random(5)),
            'status' => 'open',
        ]);
        $posSess = PosRegisterSession::create([
            'pos_register_id' => $reg->id,
            'user_id' => $this->inventoryApprover->id,
            'opening_balance' => 0,
            'expected_cash_balance' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        // Selling 3 when stock is 0 -> PosAutoReplenish adds 13 (+1300 to 1200), Sale relieves 3 (-300 from 1200)
        // Net GL 1200 delta must equal remaining 10 * 100 = +1000.00!
        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $posSess->id,
            'payment_method' => 'cash',
            'cash_received' => 750.00,
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ]);
        $posRes->assertStatus(201);
        $orderNum = $posRes->json('order.order_number');

        $replMov = InventoryMovement::where('reference_type', 'PosAutoReplenish')
            ->where('reference_id', $orderNum)
            ->firstOrFail();
        $this->assertNotNull($replMov->journal_entry_id);

        $after1200 = (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'l.journal_entry_id', '=', 'j.id')
            ->where('l.chart_of_account_id', $coa1200->id)
            ->where('j.status', 'posted')
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as net')
            ->value('net');

        $this->assertSame(10, (int) $product->fresh()->stock_quantity);
        $this->assertEqualsWithDelta(1000.00, $after1200 - $before1200, 0.01);
    }

    public function test_stocktake_lifecycle_fifo_gain_loss_sod_idempotency_and_reversal(): void
    {
        // Product 1 (Simple): 10 units in two FIFO batches (4 @ 100 + 6 @ 150 = 1300)
        $pSimple = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stocktake Simple ' . Str::random(4),
            'slug' => 'stk-s-' . Str::random(6),
            'sku' => 'STKS-' . strtoupper(Str::random(5)),
            'price' => 300.00,
            'cost_price' => 150.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);
        InventoryCostLayer::create([
            'product_id' => $pSimple->id,
            'unit_cost' => 100.00,
            'initial_quantity' => 4,
            'remaining_quantity' => 4,
            'is_depleted' => false,
            'created_at' => now()->subDays(2),
        ]);
        InventoryCostLayer::create([
            'product_id' => $pSimple->id,
            'unit_cost' => 150.00,
            'initial_quantity' => 6,
            'remaining_quantity' => 6,
            'is_depleted' => false,
            'created_at' => now()->subDay(),
        ]);

        // Product 2 (Variant): 5 units @ 200
        $pVarParent = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stocktake Variant ' . Str::random(4),
            'slug' => 'stk-v-' . Str::random(6),
            'sku' => 'STKV-' . strtoupper(Str::random(5)),
            'price' => 400.00,
            'cost_price' => 200.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $pVarParent->id,
            'name' => 'Large',
            'sku' => $pVarParent->sku . '-L',
            'price' => 400.00,
            'cost_price' => 200.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        InventoryCostLayer::create([
            'product_id' => $pVarParent->id,
            'variant_id' => $variant->id,
            'unit_cost' => 200.00,
            'initial_quantity' => 5,
            'remaining_quantity' => 5,
            'is_depleted' => false,
        ]);

        // Counter creates stocktake & enters counts: Simple = 4 (-6 loss: 4*100+2*150 = -700), Variant = 8 (+3 gain @ 200 = +600)
        Sanctum::actingAs($this->warehouseCounter, ['admin:access']);
        $createRes = $this->postJson('/api/admin/accounting/stocktakes', [
            'title' => 'Month-End Cycle Count',
            'scope_type' => 'selected',
            'product_ids' => [$pSimple->id, $pVarParent->id],
            'count_date' => '2031-07-31',
        ]);
        $createRes->assertStatus(201);
        $stkId = $createRes->json('stocktake.id');
        $items = collect($createRes->json('stocktake.items'));
        $simpleLine = $items->firstWhere('product_id', $pSimple->id);
        $varLine = $items->firstWhere('variant_id', $variant->id);

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/counts", [
            'items' => [
                ['id' => $simpleLine['id'], 'counted_qty' => 4],
                ['id' => $varLine['id'], 'counted_qty' => 8],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('stocktake.total_gain_value', 600)
            ->assertJsonPath('stocktake.total_loss_value', 700);

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/submit")->assertStatus(200);

        // Counter without inventory.approve gets 403; staff creator WITH inventory.approve gets 422 SoD violation
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/approve")->assertStatus(403);
        $selfApprover = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.manage', 'inventory.approve'],
        ]);
        // Confirm SoD directly via another stocktake created by $selfApprover
        Sanctum::actingAs($selfApprover, ['admin:access']);
        $sodStk = $this->postJson('/api/admin/accounting/stocktakes', [
            'title' => 'SoD Self Approve Guard',
            'scope_type' => 'selected',
            'product_ids' => [$pSimple->id],
            'count_date' => '2031-07-31',
        ])->assertStatus(201);
        $sodId = $sodStk->json('stocktake.id');
        $sodItemId = $sodStk->json('stocktake.items.0.id');
        $this->postJson("/api/admin/accounting/stocktakes/{$sodId}/counts", ['items' => [['id' => $sodItemId, 'counted_qty' => 10]]])->assertStatus(200);
        $this->postJson("/api/admin/accounting/stocktakes/{$sodId}/submit")->assertStatus(200);
        $this->postJson("/api/admin/accounting/stocktakes/{$sodId}/approve")->assertStatus(422);

        // Different authorized approver approves & posts idempotently
        Sanctum::actingAs($this->inventoryApprover, ['admin:access']);
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/approve")->assertStatus(200);

        $idemKey = 'stk-post-' . Str::random(8);
        $post1 = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/accounting/stocktakes/{$stkId}/post", ['posting_date' => '2031-07-31'])
            ->assertStatus(200)
            ->assertJsonPath('stocktake.status', 'posted');

        $post2 = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson("/api/admin/accounting/stocktakes/{$stkId}/post", ['posting_date' => '2031-07-31'])
            ->assertStatus(200);
        $this->assertSame('true', $post2->headers->get('X-Idempotency-Replayed'));

        $this->assertSame(4, (int) $pSimple->fresh()->stock_quantity);
        $this->assertSame(8, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(8, (int) $pVarParent->fresh()->stock_quantity);

        $je = JournalEntry::with('lines')->findOrFail($post1->json('stocktake.journal_entry_id'));
        $coa1200 = ChartOfAccount::where('account_code', '1200')->firstOrFail();
        $coa5030 = ChartOfAccount::where('account_code', '5030')->firstOrFail();
        $this->assertEquals(600.00, (float) $je->lines->where('chart_of_account_id', $coa1200->id)->sum('debit'));
        $this->assertEquals(700.00, (float) $je->lines->where('chart_of_account_id', $coa1200->id)->sum('credit'));
        $this->assertEquals(700.00, (float) $je->lines->where('chart_of_account_id', $coa5030->id)->sum('debit'));
        $this->assertEquals(600.00, (float) $je->lines->where('chart_of_account_id', $coa5030->id)->sum('credit'));

        // Reversal restores physical stock, FIFO layers, and reverses JE cleanly
        $revRes = $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/reverse", [
            'reason' => 'Recounted wrong aisle',
            'reversal_date' => '2031-08-01',
        ]);
        $revRes->assertStatus(200)->assertJsonPath('stocktake.status', 'reversed');
        $this->assertSame(10, (int) $pSimple->fresh()->stock_quantity);
        $this->assertSame(5, (int) $variant->fresh()->stock_quantity);
        $this->assertTrue((bool) $je->fresh()->is_reversed);
        $this->assertTrue(AuditLog::where('action', 'stocktake.reversed')->where('entity_id', $stkId)->exists());
    }

    public function test_stale_snapshot_blocks_posting_and_closed_period_prevents_stock_mutation(): void
    {
        Sanctum::actingAs($this->inventoryApprover, ['admin:access']);

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stale Guard Item ' . Str::random(4),
            'slug' => 'stale-' . Str::random(6),
            'sku' => 'STL-' . strtoupper(Str::random(5)),
            'price' => 200.00,
            'cost_price' => 90.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        $stkRes = $this->postJson('/api/admin/accounting/stocktakes', [
            'title' => 'Stale Detection Test',
            'scope_type' => 'selected',
            'product_ids' => [$product->id],
            'count_date' => '2031-09-15',
        ])->assertStatus(201);
        $stkId = $stkRes->json('stocktake.id');
        $itemId = $stkRes->json('stocktake.items.0.id');

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/counts", [
            'items' => [['id' => $itemId, 'counted_qty' => 7]],
        ])->assertStatus(200);

        // Concurrent stock mutation happens after snapshot (10 -> 8)
        InventoryCostingService::adjustStockManually($product, null, -2, 'Concurrent order ship', $this->inventoryApprover, 90.00, null, '2031-09-10');

        // Submit must detect stale snapshot and reject (422)
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/submit")->assertStatus(422);

        // Refresh snapshot preserves counted_qty=7 while updating system_qty=8 (variance=-1)
        $refreshed = $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/refresh-snapshot")
            ->assertStatus(200)
            ->assertJsonPath('stocktake.stale_detected', false)
            ->assertJsonPath('stocktake.items.0.system_qty', 8)
            ->assertJsonPath('stocktake.items.0.counted_qty', 7)
            ->assertJsonPath('stocktake.items.0.variance_qty', -1);

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/submit")->assertStatus(200);
        // Super admin or non-creator approves? Note inventoryApprover created it, let a second approver or test super_admin approve
        $approver2 = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.approve', 'accounting.manage'],
        ]);
        Sanctum::actingAs($approver2, ['admin:access']);
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/approve")->assertStatus(200);

        // Closed period rejects posting & preserves live stock=8
        $fy = FiscalYear::create([
            'name' => 'FY 2034 Stock Lock',
            'start_date' => '2034-01-01',
            'end_date' => '2034-12-31',
            'status' => 'open',
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $fy->id,
            'period_name' => 'February 2034',
            'period_number' => 2,
            'start_date' => '2034-02-01',
            'end_date' => '2034-02-28',
            'status' => 'closed',
        ]);

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/post", ['posting_date' => '2034-02-15'])
            ->assertStatus(422);
        $this->assertSame(8, (int) $product->fresh()->stock_quantity);

        // Open posting date succeeds
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/post", ['posting_date' => '2031-09-15'])
            ->assertStatus(200)
            ->assertJsonPath('stocktake.status', 'posted');
        $this->assertSame(7, (int) $product->fresh()->stock_quantity);
    }

    public function test_stocktake_reversal_blocks_if_gained_units_already_consumed(): void
    {
        $approver2 = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['inventory.approve', 'accounting.manage'],
        ]);

        $product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Consumed Gain Guard ' . Str::random(4),
            'slug' => 'gain-guard-' . Str::random(6),
            'sku' => 'GGD-' . strtoupper(Str::random(5)),
            'price' => 300.00,
            'cost_price' => 100.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->warehouseCounter, ['admin:access']);
        $res = $this->postJson('/api/admin/accounting/stocktakes', [
            'title' => 'Gain Consume Guard',
            'scope_type' => 'selected',
            'product_ids' => [$product->id],
            'count_date' => '2031-10-10',
        ])->assertStatus(201);
        $stkId = $res->json('stocktake.id');
        $itemId = $res->json('stocktake.items.0.id');

        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/counts", [
            'items' => [['id' => $itemId, 'counted_qty' => 2]],
        ])->assertStatus(200);
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/submit")->assertStatus(200);

        Sanctum::actingAs($approver2, ['admin:access']);
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/approve")->assertStatus(200);
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/post", ['posting_date' => '2031-10-10'])->assertStatus(200);

        // Consume 1 of the gained units via order fulfillment
        $order = Order::factory()->create(['order_status' => 'processing']);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'unit_price' => 300.00,
            'quantity' => 1,
            'total_price' => 300.00,
        ]);
        InventoryCostingService::fulfillOrderAndComputeCogs($order);

        // Reversal must refuse with 422 because gained layer is partially consumed
        $this->postJson("/api/admin/accounting/stocktakes/{$stkId}/reverse", [
            'reason' => 'Too late to undo',
        ])->assertStatus(422);
    }

    public function test_diagnostic_endpoint_is_readonly_and_returns_dry_run_proposal(): void
    {
        Sanctum::actingAs($this->inventoryApprover, ['admin:access']);

        $beforeJeCount = JournalEntry::count();
        $beforeMovCount = InventoryMovement::count();

        $res = $this->getJson('/api/admin/accounting/stocktakes/diagnostic')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('diagnostic.mode', 'READ_ONLY_DIAGNOSTIC')
            ->assertJsonPath('diagnostic.dry_run_only', true)
            ->assertJsonPath('diagnostic.dry_run_backfill_proposal.executed', false)
            ->assertJsonPath('diagnostic.dry_run_backfill_proposal.requires_explicit_approval', true);

        $this->assertArrayHasKey('gl_1200_balance', $res->json('diagnostic.balances'));
        $this->assertArrayHasKey('fifo_layer_valuation', $res->json('diagnostic.balances'));
        $this->assertSame($beforeJeCount, JournalEntry::count());
        $this->assertSame($beforeMovCount, InventoryMovement::count());
    }

    public function test_inventory_staff_can_read_product_and_category_lists_for_stocktakes_without_export_or_write_access(): void
    {
        Sanctum::actingAs($this->warehouseCounter, ['admin:access']);

        // Inventory staff creating cycle counts or category stocktakes must list SKUs and categories
        $this->getJson('/api/admin/products')->assertStatus(200);
        $this->getJson('/api/admin/categories')->assertStatus(200);

        // Export and catalog mutation remain strictly restricted to products.view/manage & categories.manage
        $this->get('/api/admin/products/export')->assertStatus(403);
        $this->postJson('/api/admin/categories', ['name' => 'Unauthorized Cat'])->assertStatus(403);
    }
}
