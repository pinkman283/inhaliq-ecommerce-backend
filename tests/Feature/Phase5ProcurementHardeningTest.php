<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GlobalDocumentSearchService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase5ProcurementHardeningTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;
    private User $buyerStaff;
    private User $approverStaff;
    private User $warehouseViewer;
    private Category $category;
    private Product $product;
    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->buyerStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'vendors.manage',
                'purchase_orders.view',
                'purchase_orders.create',
                'purchase_orders.approve',
                'goods_receipts.manage',
            ],
        ]);

        $this->approverStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'purchase_orders.view',
                'purchase_orders.approve',
                'goods_receipts.manage',
            ],
        ]);

        $this->warehouseViewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['goods_receipts.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase5-p2p-category'],
            ['name' => 'Phase 5 P2P Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'P5 Test Device ' . Str::random(5),
            'slug' => 'p5-device-' . strtolower(Str::random(8)),
            'sku' => 'P5D-' . strtoupper(Str::random(6)),
            'price' => 1500.00,
            'cost_price' => 900.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->variant = ProductVariant::create([
            'product_id' => $this->product->id,
            'name' => 'Matte Black',
            'sku' => $this->product->sku . '-BLK',
            'price' => 1500.00,
            'cost_price' => 900.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);
    }

    public function test_phase5_coa_accounts_and_bdt_defaults_are_seeded(): void
    {
        foreach (['1150', '1155', '2015', '5040', '5045'] as $code) {
            $coa = ChartOfAccount::where('account_code', $code)->first();
            $this->assertNotNull($coa, "Expected COA {$code} to be seeded.");
            $this->assertTrue((bool) $coa->is_system);
            $this->assertTrue((bool) $coa->is_active);
        }

        Sanctum::actingAs($this->buyerStaff, ['admin:access']);
        $vendorRes = $this->postJson('/api/admin/vendors', [
            'name' => 'Auto Vendor Contact',
            'company_name' => 'Bengal Vapor Supplies ' . Str::random(4),
            'phone' => '01700000101',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ])->assertStatus(201);

        $vendorCode = (string) $vendorRes->json('vendor.vendor_code');
        $this->assertMatchesRegularExpression('/^VND-\d{4}-\d{6}$/', $vendorCode);
        $vendorId = (int) $vendorRes->json('vendor.id');

        $vpRes = $this->postJson('/api/admin/vendor-products', [
            'vendor_id' => $vendorId,
            'product_id' => $this->product->id,
            'variant_id' => $this->variant->id,
            'purchase_price' => 880.00,
        ])->assertStatus(201);

        $this->assertSame('BDT', $vpRes->json('vendor_product.currency'));
    }

    public function test_vendor_deletion_protection_and_restrictive_foreign_keys(): void
    {
        Sanctum::actingAs($this->buyerStaff, ['admin:access']);

        // 1. Clean vendor with zero history can be safely archived (soft-deleted)
        $cleanRes = $this->postJson('/api/admin/vendors', [
            'name' => 'Mistake Vendor',
            'company_name' => 'Mistake Trading ' . Str::random(4),
            'phone' => '01700000102',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ])->assertStatus(201);
        $cleanId = (int) $cleanRes->json('vendor.id');

        $this->deleteJson("/api/admin/vendors/{$cleanId}")->assertStatus(200);
        $this->assertSoftDeleted('vendors', ['id' => $cleanId]);

        // 2. Vendor with PO/Expense cannot be deleted via controller, model, or bulkDestroy
        $vendor = Vendor::create([
            'vendor_code' => 'VND-PROTECT-' . strtoupper(Str::random(4)),
            'name' => 'Protected Supplier',
            'company_name' => 'Protected Supply Co ' . Str::random(4),
            'phone' => '01700000103',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-TEST-' . strtoupper(Str::random(6)),
            'vendor_id' => $vendor->id,
            'status' => 'draft',
            'order_date' => now()->toDateString(),
            'subtotal' => 1000.00,
            'total_amount' => 1000.00,
            'created_by_user_id' => $this->buyerStaff->id,
        ]);

        $this->deleteJson("/api/admin/vendors/{$vendor->id}")->assertStatus(422);
        $this->postJson('/api/admin/vendors/bulk-delete', ['ids' => [$vendor->id]])->assertStatus(422);
        $this->assertNotSoftDeleted('vendors', ['id' => $vendor->id]);

        // Direct model deletion guard triggers LogicException
        try {
            $vendor->delete();
            $this->fail('Expected LogicException when deleting vendor with PO.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }

        // Database-level FK restrict prevents raw cascade delete when FK enforcement is active (as in HTTP workers)
        $deleteRule = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'purchase_orders')
            ->where('REFERENCED_TABLE_NAME', 'vendors')
            ->value('DELETE_RULE');
        $this->assertSame('RESTRICT', $deleteRule);

        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        try {
            DB::table('vendors')->where('id', $vendor->id)->delete();
            $this->fail('Expected DB foreign key restrict violation.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('1451', $e->getMessage());
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        }

        $this->assertDatabaseHas('purchase_orders', ['id' => $po->id]);

        // Also protect vendor with linked Expense even without PO
        $expCat = ExpenseCategory::firstOrCreate(['code' => 'P5OP'], ['name' => 'P5 Ops']);
        $vendorExp = Vendor::create([
            'vendor_code' => 'VND-EXP-' . strtoupper(Str::random(4)),
            'name' => 'Expense Payee',
            'company_name' => 'Utility Vendor ' . Str::random(4),
            'phone' => '01700000104',
            'status' => 'active',
        ]);
        Expense::create([
            'expense_number' => 'EXP-P5-' . strtoupper(Str::random(5)),
            'expense_category_id' => $expCat->id,
            'title' => 'Courier service fee',
            'amount' => 250.00,
            'expense_date' => now()->toDateString(),
            'payee_vendor_id' => $vendorExp->id,
            'payment_method' => 'cash',
            'status' => 'draft',
            'created_by_user_id' => $this->buyerStaff->id,
        ]);
        $this->deleteJson("/api/admin/vendors/{$vendorExp->id}")->assertStatus(422);
    }

    public function test_purchase_order_lifecycle_edit_segregation_short_close_and_cancel_controls(): void
    {
        $inactiveVendor = Vendor::create([
            'vendor_code' => 'VND-INACT-' . strtoupper(Str::random(4)),
            'name' => 'Inactive Co',
            'company_name' => 'Inactive Co Ltd',
            'phone' => '01700000105',
            'status' => 'inactive',
        ]);
        $activeVendor = Vendor::create([
            'vendor_code' => 'VND-ACT-' . strtoupper(Str::random(4)),
            'name' => 'Active Co',
            'company_name' => 'Active Co Ltd',
            'phone' => '01700000106',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->buyerStaff, ['admin:access']);

        // 1. Inactive vendor blocked
        $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $inactiveVendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 500, 'quantity_ordered' => 5]],
        ])->assertStatus(422);

        // 2. Create draft PO + edit draft PO
        $idemPo = 'po-create-' . uniqid();
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $activeVendor->id,
            'order_date' => now()->toDateString(),
            'shipping_cost' => 100,
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'unit_cost' => 500, 'quantity_ordered' => 10]],
        ], ['X-Idempotency-Key' => $idemPo])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');
        $this->assertEquals(5100.00, (float) $poRes->json('purchase_order.total_amount'));

        // Replay returns same PO
        $replayPo = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $activeVendor->id,
            'order_date' => now()->toDateString(),
            'shipping_cost' => 100,
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'unit_cost' => 500, 'quantity_ordered' => 10]],
        ], ['X-Idempotency-Key' => $idemPo])->assertStatus(201);
        $this->assertSame($poId, (int) $replayPo->json('purchase_order.id'));

        $this->putJson("/api/admin/purchase-orders/{$poId}", [
            'vendor_id' => $activeVendor->id,
            'order_date' => now()->toDateString(),
            'shipping_cost' => 150,
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'unit_cost' => 450, 'quantity_ordered' => 10]],
        ])->assertStatus(200);
        $this->assertEquals(4650.00, (float) PurchaseOrder::findOrFail($poId)->total_amount);

        // 3. Submit PO -> draft edit is now blocked
        $this->postJson("/api/admin/purchase-orders/{$poId}/submit")->assertStatus(200);
        $this->putJson("/api/admin/purchase-orders/{$poId}", [
            'vendor_id' => $activeVendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 450, 'quantity_ordered' => 10]],
        ])->assertStatus(422);

        // 4. Segregation of duties: creator cannot self-approve even if assigned purchase_orders.approve
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(422);

        // Creator without cancel permission on submitted PO is rejected (403)
        $creatorOnly = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['purchase_orders.view', 'purchase_orders.create'],
        ]);
        Sanctum::actingAs($creatorOnly, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$poId}/cancel", ['reason' => 'No permission'])
            ->assertStatus(403);

        // 5. Second approver approves cleanly
        Sanctum::actingAs($this->approverStaff, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);
        $poItem = PurchaseOrderItem::where('purchase_order_id', $poId)->firstOrFail();

        // 6. Receive partial 4 units (plus 1 damaged) -> PO becomes partially_received
        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'quantity_received' => 4,
                'quantity_damaged' => 1,
                'quantity_rejected' => 0,
            ]],
        ])->assertStatus(201);

        // 7. Cancelling partially_received PO is blocked (422)
        $this->postJson("/api/admin/purchase-orders/{$poId}/cancel", ['reason' => 'Unsafe cancel'])
            ->assertStatus(422);

        // 8. Short-close remaining units succeeds and blocks subsequent GRNs
        $this->postJson("/api/admin/purchase-orders/{$poId}/short-close", ['reason' => 'Vendor discontinued remaining 6 units'])
            ->assertStatus(200)
            ->assertJsonPath('purchase_order.status', 'short_closed');

        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 2]],
        ])->assertStatus(422);
    }

    public function test_grn_validation_grni_gl_posting_idempotency_and_rbac_search(): void
    {
        $vendor = Vendor::create([
            'vendor_code' => 'VND-GRN-' . strtoupper(Str::random(4)),
            'name' => 'GRN Vendor',
            'company_name' => 'GRN Supply House',
            'phone' => '01700000107',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->buyerStaff, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'unit_cost' => 800.00, 'quantity_ordered' => 5]],
        ])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');

        Sanctum::actingAs($this->approverStaff, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);
        $poItem = PurchaseOrderItem::where('purchase_order_id', $poId)->firstOrFail();

        // 1. Zero-quantity GRN fails closed with zero persisted GRNs
        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 0, 'quantity_damaged' => 0, 'quantity_rejected' => 0]],
        ])->assertStatus(422);
        $this->assertSame(0, GoodsReceipt::where('purchase_order_id', $poId)->count());
        $this->assertSame('approved', PurchaseOrder::findOrFail($poId)->status);

        // 2. Over-receiving (> 5 ordered) fails closed
        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 6]],
        ])->assertStatus(422);

        // 3. Valid partial GRN with 3 good + 1 damaged + 1 rejected -> posts ONLY good stock (3 * 800 = 2400) to 1200 / 2015
        $idemGrn = 'grn-batch-' . uniqid();
        $grRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'quantity_received' => 3,
                'quantity_damaged' => 1,
                'quantity_rejected' => 1,
            ]],
        ], ['X-Idempotency-Key' => $idemGrn])->assertStatus(201);

        $grnId = (int) $grRes->json('goods_receipt.id');
        $grnNumber = (string) $grRes->json('goods_receipt.receipt_number');

        // Idempotent replay produces zero duplicate GRN or GL entries
        $replayGr = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'quantity_received' => 3,
                'quantity_damaged' => 1,
                'quantity_rejected' => 1,
            ]],
        ], ['X-Idempotency-Key' => $idemGrn])->assertStatus(201);
        $replayGr->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($grnId, (int) $replayGr->json('goods_receipt.id'));
        $this->assertSame(1, GoodsReceipt::where('purchase_order_id', $poId)->count());

        // Physical stock incremented only by 3 good units (damaged/rejected NOT stocked)
        $this->assertSame(3, $this->product->fresh()->stock_quantity);
        $this->assertSame(3, $this->variant->fresh()->stock_quantity);

        $je = JournalEntry::where('reference_type', 'GoodsReceipt')->where('reference_id', $grnId)->with('lines.account')->first();
        $this->assertNotNull($je);
        $debit1200 = (float) $je->lines->first(fn ($l) => $l->account->account_code === '1200')->debit;
        $credit2015 = (float) $je->lines->first(fn ($l) => $l->account->account_code === '2015')->credit;
        $this->assertEquals(2400.00, $debit1200);
        $this->assertEquals(2400.00, $credit2015);
        $this->assertNull($je->lines->first(fn ($l) => $l->account->account_code === '2010'));

        // AuditLog contains human-readable description
        $log = AuditLog::where('entity_type', 'GoodsReceipt')->where('entity_id', $grnId)->where('action', 'goods_receipt.created')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString($grnNumber, (string) $log->description);

        // 4. goods_receipts.view user can view/search GRN but gets 403 on creating GRN
        Sanctum::actingAs($this->warehouseViewer, ['admin:access']);
        $this->getJson("/api/admin/goods-receipts/{$grnId}")->assertStatus(200);
        $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 1]],
        ])->assertStatus(403);

        $searchRes = app(GlobalDocumentSearchService::class)->search($this->warehouseViewer, ['q' => $grnNumber, 'type' => 'goods_receipt']);
        $this->assertSame(1, count($searchRes['results']));
        $this->assertSame('posted', $searchRes['results'][0]['status']);
    }

    public function test_grn_reversal_unbilled_vs_consumed_and_billed_guards(): void
    {
        $vendor = Vendor::create([
            'vendor_code' => 'VND-REV-' . strtoupper(Str::random(4)),
            'name' => 'GRN Reverse Vendor',
            'company_name' => 'GRN Reverse Supply',
            'phone' => '01700000108',
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->buyerStaff, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'unit_cost' => 600.00, 'quantity_ordered' => 10]],
        ])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');

        Sanctum::actingAs($this->approverStaff, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);
        $poItem = PurchaseOrderItem::where('purchase_order_id', $poId)->firstOrFail();

        $grRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 4]],
        ])->assertStatus(201);
        $grnId = (int) $grRes->json('goods_receipt.id');
        $grnItem = GoodsReceiptItem::where('goods_receipt_id', $grnId)->firstOrFail();

        // 1. Clean unbilled/unconsumed GRN reversal succeeds
        $revRes = $this->postJson("/api/admin/goods-receipts/{$grnId}/reverse", [
            'reason' => 'Wrong batch received at dock',
        ])->assertStatus(200);
        $revRes->assertJsonPath('purchase_order_status', 'approved');
        $this->assertSame('reversed', GoodsReceipt::findOrFail($grnId)->status);
        $this->assertSame(0, $this->product->fresh()->stock_quantity);
        $this->assertSame(0, $this->variant->fresh()->stock_quantity);
        $this->assertSame(0, $poItem->fresh()->quantity_received);

        $layer = InventoryCostLayer::where('goods_receipt_item_id', $grnItem->id)->firstOrFail();
        $this->assertTrue((bool) $layer->is_depleted);
        $this->assertSame(0, $layer->remaining_quantity);

        $this->assertDatabaseHas('inventory_movements', [
            'movement_type' => 'grn_reversal',
            'reference_type' => 'GoodsReceiptReversal',
            'quantity' => -4,
        ]);

        // Reversing again blocked
        $this->postJson("/api/admin/goods-receipts/{$grnId}/reverse", ['reason' => 'Duplicate'])
            ->assertStatus(422);

        // 2. Receive again, consume 1 unit in FIFO layer -> reversal must fail closed
        $gr2Res = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 4]],
        ])->assertStatus(201);
        $grn2Id = (int) $gr2Res->json('goods_receipt.id');
        $grn2Item = GoodsReceiptItem::where('goods_receipt_id', $grn2Id)->firstOrFail();

        InventoryCostLayer::where('goods_receipt_item_id', $grn2Item->id)->update(['remaining_quantity' => 3]);
        $this->postJson("/api/admin/goods-receipts/{$grn2Id}/reverse", ['reason' => 'Try reverse after sale'])
            ->assertStatus(422);

        // 3. Receive batch 3, mark quantity_billed > 0 -> reversal must fail closed
        $gr3Res = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 2]],
        ])->assertStatus(201);
        $grn3Id = (int) $gr3Res->json('goods_receipt.id');
        GoodsReceiptItem::where('goods_receipt_id', $grn3Id)->update(['quantity_billed' => 2]);

        $this->postJson("/api/admin/goods-receipts/{$grn3Id}/reverse", ['reason' => 'Try reverse after bill'])
            ->assertStatus(422);
    }

    public function test_concurrent_grn_workers_cannot_over_receive_final_po_units(): void
    {
        $targetDb = (string) DB::connection()->getDatabaseName();
        $this->assertNotSame('ecommerce', $targetDb, 'Concurrency race test must never execute against live ecommerce DB.');

        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $targetDb);
        $pdo = new \PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        $tag = strtoupper(Str::random(6));
        $vendorId = null;
        $productId = null;
        $poId = null;
        $poItemId = null;
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'super_admin' LIMIT 1")->fetchColumn();
        $catId = (int) $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();

        try {
            $pdo->prepare("INSERT INTO vendors (vendor_code, name, company_name, phone, payment_terms, status, created_at, updated_at) VALUES (?, 'Race Vendor', ?, '01700000999', 'net_30', 'active', NOW(), NOW())")
                ->execute(["VND-RACE-{$tag}", "Race Supply {$tag}"]);
            $vendorId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO products (category_id, name, slug, sku, price, cost_price, stock_quantity, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1000, 500, 0, 1, NOW(), NOW())")
                ->execute([$catId, "Race Product {$tag}", "race-prod-{$tag}", "RPROD-{$tag}"]);
            $productId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_orders (po_number, vendor_id, status, order_date, subtotal, total_amount, created_by_user_id, approved_by_user_id, approved_at, created_at, updated_at) VALUES (?, ?, 'approved', CURDATE(), 2500, 2500, ?, ?, NOW(), NOW(), NOW())")
                ->execute(["PO-RACE-{$tag}", $vendorId, $adminId, $adminId]);
            $poId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, product_id, product_name, sku, unit_cost, quantity_ordered, subtotal, created_at, updated_at) VALUES (?, ?, ?, ?, 500, 5, 2500, NOW(), NOW())")
                ->execute([$poId, $productId, "Race Product {$tag}", "RPROD-{$tag}"]);
            $poItemId = (int) $pdo->lastInsertId();

            $basePath = base_path();
            $phpBinary = PHP_BINARY;

            $workerScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminGoodsReceiptController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/goods-receipts', 'POST', ['purchase_order_id' => %d, 'received_date' => date('Y-m-d'), 'items' => [['purchase_order_item_id' => %d, 'quantity_received' => 5]]]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->store(\$req); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $adminId,
                $poId,
                $poItemId
            );
            $encoded = base64_encode($workerScript);

            $childEnv = ['DB_DATABASE' => $targetDb, 'APP_ENV' => 'testing'];
            foreach ($_SERVER as $k => $v) {
                if (is_string($k) && is_scalar($v) && !isset($childEnv[$k])) {
                    $childEnv[$k] = (string) $v;
                }
            }

            $procs = [];
            $pipes = [];
            $cmd = [$phpBinary, '-r', "eval(base64_decode('{$encoded}'));"];
            for ($w = 0; $w < 2; $w++) {
                $procs[$w] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], $basePath, $childEnv);
            }

            $statuses = [];
            for ($w = 0; $w < 2; $w++) {
                $out = stream_get_contents($pipes[$w][1]);
                fclose($pipes[$w][1]);
                fclose($pipes[$w][2]);
                proc_close($procs[$w]);
                $statuses[] = (int) trim($out);
            }

            sort($statuses);
            $this->assertSame([201, 422], $statuses, 'Only one concurrent GRN worker may claim the 5 remaining units.');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM goods_receipts WHERE purchase_order_id = {$poId}")->fetchColumn());
            $this->assertSame(5, (int) $pdo->query("SELECT stock_quantity FROM products WHERE id = {$productId}")->fetchColumn());
        } finally {
            if ($poId) {
                $grIds = $pdo->query("SELECT id, receipt_number FROM goods_receipts WHERE purchase_order_id = {$poId}")->fetchAll(\PDO::FETCH_ASSOC);
                foreach ($grIds as $gr) {
                    $grId = (int) $gr['id'];
                    $jeIds = $pdo->query("SELECT id FROM journal_entries WHERE reference_type = 'GoodsReceipt' AND reference_id = {$grId}")->fetchAll(\PDO::FETCH_COLUMN);
                    foreach ($jeIds as $jeId) {
                        $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id = " . (int) $jeId);
                        $pdo->exec("DELETE FROM journal_entries WHERE id = " . (int) $jeId);
                    }
                    $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'GoodsReceipt' AND entity_id = {$grId}");
                }
                $pdo->exec("DELETE FROM inventory_movements WHERE product_id = " . (int) $productId);
                $pdo->exec("DELETE FROM inventory_cost_layers WHERE product_id = " . (int) $productId);
                $pdo->exec("DELETE FROM goods_receipt_items WHERE purchase_order_item_id = " . (int) $poItemId);
                $pdo->exec("DELETE FROM goods_receipts WHERE purchase_order_id = {$poId}");
                $pdo->exec("DELETE FROM purchase_order_items WHERE purchase_order_id = {$poId}");
                $pdo->exec("DELETE FROM purchase_orders WHERE id = {$poId}");
            }
            if ($productId) {
                $pdo->exec("DELETE FROM products WHERE id = {$productId}");
            }
            if ($vendorId) {
                $pdo->exec("DELETE FROM vendors WHERE id = {$vendorId}");
            }
        }
    }
}
