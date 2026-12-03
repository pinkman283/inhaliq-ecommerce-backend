<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GlobalDocumentSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase5SupplierInvoiceThreeWayMatchTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;
    private User $apClerk;
    private User $apManager;
    private User $billViewer;
    private Category $category;
    private Product $product;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->apClerk = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.create',
                'goods_receipts.view',
                'supplier_invoices.view',
                'supplier_invoices.manage',
            ],
        ]);

        $this->apManager = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.approve',
                'goods_receipts.manage',
                'supplier_invoices.view',
                'supplier_invoices.manage',
                'supplier_invoices.approve_variance',
                'accounting.view',
            ],
        ]);

        $this->billViewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['supplier_invoices.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'stage52-cat'],
            ['name' => 'Stage 5.2 Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stage 5.2 Hardware ' . Str::random(5),
            'slug' => 's52-hw-' . strtolower(Str::random(8)),
            'sku' => 'S52-' . strtoupper(Str::random(6)),
            'price' => 2000.00,
            'cost_price' => 1000.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->vendor = Vendor::create([
            'vendor_code' => 'VND-S52-' . strtoupper(Str::random(4)),
            'name' => 'Vendor 5.2 Rep',
            'company_name' => 'Dhaka Vape Imports Ltd ' . Str::random(4),
            'phone' => '01700005201',
            'payment_terms' => 'net_15',
            'status' => 'active',
        ]);

        // Ensure current date is in an open accounting period for test isolation
        $today = now()->toDateString();
        $period = AccountingPeriod::where('start_date', '<=', $today)->where('end_date', '>=', $today)->first();
        if ($period && $period->status === 'closed') {
            $period->update(['status' => 'open']);
        }
    }

    private function createApprovedPoAndGrn(int $qtyOrdered, int $qtyReceived, float $unitCost = 1000.00): array
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $this->vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $this->product->id,
                'unit_cost' => $unitCost,
                'quantity_ordered' => $qtyOrdered,
            ]],
        ])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);
        $poItem = PurchaseOrderItem::where('purchase_order_id', $poId)->firstOrFail();

        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $poItem->id,
                'quantity_received' => $qtyReceived,
            ]],
        ])->assertStatus(201);
        $grnId = (int) $grnRes->json('goods_receipt.id');
        $grnItem = GoodsReceiptItem::where('goods_receipt_id', $grnId)->firstOrFail();

        return [
            'po' => PurchaseOrder::findOrFail($poId),
            'poItem' => $poItem->fresh(),
            'grn' => GoodsReceipt::findOrFail($grnId),
            'grnItem' => $grnItem,
        ];
    }

    private function getGlBalance(string $code, bool $normalDebit): float
    {
        $coa = ChartOfAccount::where('account_code', $code)->firstOrFail();
        $row = JournalEntryLine::where('chart_of_account_id', $coa->id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('COALESCE(SUM(debit), 0) as deb, COALESCE(SUM(credit), 0) as cred')
            ->first();
        $deb = (float) $row->deb;
        $cred = (float) $row->cred;
        return $normalDebit ? round($deb - $cred, 2) : round($cred - $deb, 2);
    }

    public function test_bill_lifecycle_numbering_due_date_duplicate_protection_and_immutability(): void
    {
        $g = $this->createApprovedPoAndGrn(5, 5, 1000.00);

        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $invoiceDate = now()->toDateString();
        $extRef = 'VND-BILL-' . strtoupper(Str::random(6));
        $idem = 'bill-idem-' . uniqid();

        $createRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => $invoiceDate,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1000.00,
            ]],
        ], ['X-Idempotency-Key' => $idem])->assertStatus(201);

        $billId = (int) $createRes->json('supplier_invoice.id');
        $billNumber = (string) $createRes->json('supplier_invoice.invoice_number');
        $this->assertMatchesRegularExpression('/^BILL-\d{4}-\d{6}$/', $billNumber);
        $this->assertSame('draft', $createRes->json('supplier_invoice.status'));
        $this->assertSame(now()->addDays(15)->toDateString(), substr((string) $createRes->json('supplier_invoice.due_date'), 0, 10));

        // Idempotent replay
        $replay = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => $invoiceDate,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1000.00,
            ]],
        ], ['X-Idempotency-Key' => $idem])->assertStatus(201);
        $replay->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($billId, (int) $replay->json('supplier_invoice.id'));

        // Normalized duplicate external reference blocked (lowercase + extra spaces)
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => '  ' . strtolower($extRef) . '  ',
            'invoice_date' => $invoiceDate,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 2,
                'unit_cost' => 1000.00,
            ]],
        ])->assertStatus(422);

        // Allowed for a different vendor
        $otherVendor = Vendor::create([
            'vendor_code' => 'VND-OTH-' . strtoupper(Str::random(4)),
            'name' => 'Other Rep',
            'company_name' => 'Other Vendor Ltd',
            'phone' => '01700005202',
            'status' => 'active',
        ]);
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $otherVendor->id,
            'vendor_invoice_number' => $extRef,
            'bill_type' => 'freight_only',
            'invoice_date' => $invoiceDate,
            'items' => [['description' => 'Delivery fee', 'quantity' => 1, 'unit_cost' => 200.00]],
        ])->assertStatus(201);

        // Update draft succeeds
        $this->putJson("/api/admin/supplier-invoices/{$billId}", [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => $invoiceDate,
            'notes' => 'Updated draft note',
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1000.00,
            ]],
        ])->assertStatus(200);

        // Post bill -> now immutable via API & Model
        $this->postJson("/api/admin/supplier-invoices/{$billId}/post")->assertStatus(200);
        $this->putJson("/api/admin/supplier-invoices/{$billId}", [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => $invoiceDate,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1000.00,
            ]],
        ])->assertStatus(422);

        $postedBill = SupplierInvoice::findOrFail($billId);
        $this->assertSame('posted', $postedBill->status);
        try {
            $postedBill->update(['total_amount' => 9999.00]);
            $this->fail('Expected LogicException mutating posted bill.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be altered', $e->getMessage());
        }

        try {
            $postedBill->delete();
            $this->fail('Expected LogicException deleting posted bill.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
    }

    public function test_three_way_matching_partial_multi_grn_and_invalid_relation_guards(): void
    {
        $g1 = $this->createApprovedPoAndGrn(4, 4, 1000.00);
        $g2 = $this->createApprovedPoAndGrn(5, 5, 1000.00);

        Sanctum::actingAs($this->apClerk, ['admin:access']);

        // Duplicate GRN item inside one bill blocked
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'DUP-LINE-1',
            'invoice_date' => now()->toDateString(),
            'items' => [
                ['goods_receipt_item_id' => $g1['grnItem']->id, 'quantity' => 2, 'unit_cost' => 1000],
                ['goods_receipt_item_id' => $g1['grnItem']->id, 'quantity' => 1, 'unit_cost' => 1000],
            ],
        ])->assertStatus(422);

        // Multi-GRN partial bill: 4 from GRN1 + 3 from GRN2 = 7 units (leaves 2 open on GRN2)
        $b1 = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'MULTI-GRN-01',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [
                ['goods_receipt_item_id' => $g1['grnItem']->id, 'quantity' => 4, 'unit_cost' => 1000],
                ['goods_receipt_item_id' => $g2['grnItem']->id, 'quantity' => 3, 'unit_cost' => 1000],
            ],
        ])->assertStatus(201);

        $this->assertSame('posted', $b1->json('supplier_invoice.status'));
        $this->assertEquals(7000.00, (float) $b1->json('supplier_invoice.matched_grni_amount'));
        $this->assertSame(4, $g1['grnItem']->fresh()->quantity_billed);
        $this->assertSame(3, $g2['grnItem']->fresh()->quantity_billed);
        $this->assertSame(2, $g2['grnItem']->fresh()->remaining_billable_quantity);

        // Overbilling > remaining 2 on GRN2 blocked
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'OVERBILL-01',
            'invoice_date' => now()->toDateString(),
            'items' => [
                ['goods_receipt_item_id' => $g2['grnItem']->id, 'quantity' => 3, 'unit_cost' => 1000],
            ],
        ])->assertStatus(422);

        // Second bill settles exact remaining 2 units from GRN2
        $b2 = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'MULTI-GRN-02',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [
                ['goods_receipt_item_id' => $g2['grnItem']->id, 'quantity' => 2, 'unit_cost' => 1000],
            ],
        ])->assertStatus(201);
        $this->assertSame(5, $g2['grnItem']->fresh()->quantity_billed);
        $this->assertSame(0, $g2['grnItem']->fresh()->remaining_billable_quantity);

        // Reversed GRN cannot be billed
        $g3 = $this->createApprovedPoAndGrn(3, 3, 500.00);
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $this->postJson("/api/admin/goods-receipts/{$g3['grn']->id}/reverse", ['reason' => 'Wrong goods'])
            ->assertStatus(200);

        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'REV-GRN-01',
            'invoice_date' => now()->toDateString(),
            'items' => [
                ['goods_receipt_item_id' => $g3['grnItem']->id, 'quantity' => 1, 'unit_cost' => 500],
            ],
        ])->assertStatus(422);
    }

    public function test_grni_clearing_ap_recognition_freight_and_price_variance_accounting(): void
    {
        $baseGrni = $this->getGlBalance('2015', false);
        $baseAp = $this->getGlBalance('2010', false);
        $base5040 = $this->getGlBalance('5040', true);
        $base5045 = $this->getGlBalance('5045', true);

        $g = $this->createApprovedPoAndGrn(10, 10, 1000.00); // Credits 2015 by 10,000
        $this->assertEquals($baseGrni + 10000.00, $this->getGlBalance('2015', false));

        // 1. Within tolerance (+1% = +100 BDT on 5 units = +50 BDT total variance <= 2% & <= 500) + Freight 350
        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $b1 = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'VAR-TOL-01',
            'invoice_date' => now()->toDateString(),
            'shipping_amount' => 300.00,
            'other_charges' => 50.00,
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1010.00,
            ]],
        ])->assertStatus(201);

        $this->assertSame('matched_within_tolerance', $b1->json('supplier_invoice.match_status'));
        $this->assertEquals(5000.00, (float) $b1->json('supplier_invoice.matched_grni_amount'));
        $this->assertEquals(50.00, (float) $b1->json('supplier_invoice.variance_amount'));
        $this->assertEquals(5400.00, (float) $b1->json('supplier_invoice.total_amount'));

        // FIFO layer remains strictly 1000.00 (never silently mutated)
        $layer = InventoryCostLayer::where('goods_receipt_item_id', $g['grnItem']->id)->firstOrFail();
        $this->assertEquals(1000.00, (float) $layer->unit_cost);

        $this->assertEquals($baseGrni + 5000.00, $this->getGlBalance('2015', false));
        $this->assertEquals($baseAp + 5400.00, $this->getGlBalance('2010', false));
        $this->assertEquals($base5040 + 50.00, $this->getGlBalance('5040', true));
        $this->assertEquals($base5045 + 350.00, $this->getGlBalance('5045', true));

        // 2. Above tolerance (+20% = 1200 vs 1000) -> pending_approval, blocks direct post & self-approval
        Setting::set('p2p_price_variance_percent_tolerance', 2.0, 'procurement', 'number');
        $b2 = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'VAR-HIGH-01',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 5,
                'unit_cost' => 1200.00,
            ]],
        ])->assertStatus(201);

        $b2Id = (int) $b2->json('supplier_invoice.id');
        $this->assertSame('pending_approval', $b2->json('supplier_invoice.status'));
        $this->assertSame('variance_pending_approval', $b2->json('supplier_invoice.match_status'));

        // Post blocked before approval
        $this->postJson("/api/admin/supplier-invoices/{$b2Id}/post")->assertStatus(422);

        // Staff without approve_variance rejected (403)
        $this->postJson("/api/admin/supplier-invoices/{$b2Id}/approve-variance")->assertStatus(403);

        // Creator who happens to also have approve_variance cannot self-approve
        $selfApprover = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['supplier_invoices.manage', 'supplier_invoices.approve_variance'],
        ]);
        Sanctum::actingAs($selfApprover, ['admin:access']);
        $bSelf = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'VAR-SELF-01',
            'invoice_date' => now()->toDateString(),
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 2,
                'unit_cost' => 1200.00,
            ]],
        ])->assertStatus(201);
        $this->postJson("/api/admin/supplier-invoices/{$bSelf->json('supplier_invoice.id')}/approve-variance")
            ->assertStatus(422);

        // Separate apManager approves variance and posts cleanly
        Sanctum::actingAs($this->apManager, ['admin:access']);
        $this->postJson("/api/admin/supplier-invoices/{$b2Id}/approve-variance")->assertStatus(200)
            ->assertJsonPath('supplier_invoice.match_status', 'variance_approved');
        $this->postJson("/api/admin/supplier-invoices/{$b2Id}/post")->assertStatus(200);

        // GRNI completely cleared back to baseline!
        $this->assertEquals($baseGrni, $this->getGlBalance('2015', false));
        $this->assertEquals($baseAp + 5400.00 + 6000.00, $this->getGlBalance('2010', false));
        $this->assertEquals($base5040 + 50.00 + 1000.00, $this->getGlBalance('5040', true));

        // 3. Favorable price variance (985 vs 1000 = -15 * 4 = -60 Cr 5040) + direct_service bill (6090)
        $gFav = $this->createApprovedPoAndGrn(4, 4, 1000.00);
        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $bFav = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'VAR-FAV-01',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $gFav['grnItem']->id,
                'quantity' => 4,
                'unit_cost' => 985.00,
            ]],
        ])->assertStatus(201);
        $this->assertEquals(-60.00, (float) $bFav->json('supplier_invoice.variance_amount'));

        $miscCoa = ChartOfAccount::where('account_code', '6090')->firstOrFail();
        $bSvc = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'SVC-BILL-01',
            'bill_type' => 'direct_service',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'expense_coa_id' => $miscCoa->id,
                'description' => 'Warehouse packaging labor',
                'quantity' => 1,
                'unit_cost' => 300.00,
            ]],
        ])->assertStatus(201);
        $this->assertSame('posted', $bSvc->json('supplier_invoice.status'));

        // Net 5040 decreased by 60.00, AP increased by 3940 + 300, GRNI still baseline
        $this->assertEquals($baseGrni, $this->getGlBalance('2015', false));
        $this->assertEquals($base5040 + 50.00 + 1000.00 - 60.00, $this->getGlBalance('5040', true));
        $this->assertEquals($baseAp + 5400.00 + 6000.00 + 3940.00 + 300.00, $this->getGlBalance('2010', false));
    }

    public function test_period_lock_reversal_rbac_search_and_traceability(): void
    {
        $g = $this->createApprovedPoAndGrn(6, 6, 500.00);

        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $extRef = 'TRACE-REF-' . strtoupper(Str::random(5));
        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 6,
                'unit_cost' => 500.00,
            ]],
        ])->assertStatus(201);

        $billId = (int) $billRes->json('supplier_invoice.id');
        $billNum = (string) $billRes->json('supplier_invoice.invoice_number');

        // 1. Viewer RBAC + Global Search + Traceability
        Sanctum::actingAs($this->billViewer, ['admin:access']);
        $detail = $this->getJson("/api/admin/supplier-invoices/{$billId}")->assertStatus(200);
        $this->assertSame($this->vendor->vendor_code, $detail->json('supplier_invoice.vendor.vendor_code'));
        $this->assertSame($g['po']->po_number, $detail->json('supplier_invoice.purchase_order.po_number'));
        $this->assertSame($g['grn']->receipt_number, $detail->json('supplier_invoice.items.0.goods_receipt.receipt_number'));
        $this->assertNotNull($detail->json('supplier_invoice.journal_entry.entry_number'));
        $this->assertNotEmpty($detail->json('audit_logs'));

        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'NO-PERM',
            'bill_type' => 'freight_only',
            'invoice_date' => now()->toDateString(),
            'items' => [['description' => 'Freight', 'quantity' => 1, 'unit_cost' => 100]],
        ])->assertStatus(403);

        $searchSvc = app(GlobalDocumentSearchService::class);
        $byBill = $searchSvc->search($this->billViewer, ['q' => $billNum, 'type' => 'supplier_invoice']);
        $this->assertCount(1, $byBill['results']);
        $this->assertSame("/admin/supplier-invoices/{$billId}", $byBill['results'][0]['destination_url']);

        $byExt = $searchSvc->search($this->billViewer, ['q' => $extRef, 'type' => 'supplier_invoice']);
        $this->assertCount(1, $byExt['results']);

        $byGrn = $searchSvc->search($this->billViewer, ['q' => $g['grn']->receipt_number, 'type' => 'supplier_invoice']);
        $this->assertCount(1, $byGrn['results']);

        // 2. Period Lock blocks reversal cleanly
        $today = now()->toDateString();
        $fy = FiscalYear::firstOrCreate(
            ['name' => 'Test FY'],
            ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString(), 'is_closed' => false]
        );
        $period = AccountingPeriod::where('start_date', '<=', $today)->where('end_date', '>=', $today)->first();
        if (!$period) {
            $period = AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 99,
                'period_name' => 'Lock Period',
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->endOfMonth()->toDateString(),
                'status' => 'closed',
            ]);
        } else {
            $period->update(['status' => 'closed']);
        }

        Sanctum::actingAs($this->apClerk, ['admin:access']);
        $this->postJson("/api/admin/supplier-invoices/{$billId}/reverse", ['reason' => 'Locked period test'])
            ->assertStatus(422);
        $this->assertSame('posted', SupplierInvoice::findOrFail($billId)->status);
        $this->assertSame(6, $g['grnItem']->fresh()->quantity_billed);

        // Reopen period -> reversal succeeds and frees GRN & duplicate external key
        $period->update(['status' => 'open']);
        $revRes = $this->postJson("/api/admin/supplier-invoices/{$billId}/reverse", ['reason' => 'Entered wrong date'])
            ->assertStatus(200);
        $revRes->assertJsonPath('supplier_invoice.status', 'reversed');
        $this->assertNotNull($revRes->json('supplier_invoice.reversal_journal_entry_id'));
        $this->assertSame(0, $g['grnItem']->fresh()->quantity_billed);
        $this->assertNull(SupplierInvoice::findOrFail($billId)->active_duplicate_key);

        // Re-entry with same external ref succeeds now
        $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => $extRef,
            'invoice_date' => $today,
            'items' => [[
                'goods_receipt_item_id' => $g['grnItem']->id,
                'quantity' => 6,
                'unit_cost' => 500.00,
            ]],
        ])->assertStatus(201);
    }

    public function test_concurrent_bill_posting_cannot_overbill_grn_under_parallel_workers(): void
    {
        $targetDb = (string) DB::connection()->getDatabaseName();
        $this->assertNotSame('ecommerce', $targetDb, 'Concurrency race test must never run against live ecommerce DB.');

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
        $grnId = null;
        $grnItemId = null;
        $bill1Id = null;
        $bill2Id = null;
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'super_admin' LIMIT 1")->fetchColumn();
        $catId = (int) $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();

        try {
            $pdo->prepare("INSERT INTO vendors (vendor_code, name, company_name, phone, payment_terms, status, created_at, updated_at) VALUES (?, 'Bill Race', ?, '01700005999', 'net_30', 'active', NOW(), NOW())")
                ->execute(["VND-BR-{$tag}", "Bill Race {$tag}"]);
            $vendorId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO products (category_id, name, slug, sku, price, cost_price, stock_quantity, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1000, 500, 0, 1, NOW(), NOW())")
                ->execute([$catId, "Bill Race Product {$tag}", "br-prod-{$tag}", "BRP-{$tag}"]);
            $productId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_orders (po_number, vendor_id, status, order_date, subtotal, total_amount, created_by_user_id, approved_by_user_id, approved_at, created_at, updated_at) VALUES (?, ?, 'received', CURDATE(), 2500, 2500, ?, ?, NOW(), NOW(), NOW())")
                ->execute(["PO-BR-{$tag}", $vendorId, $adminId, $adminId]);
            $poId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, product_id, product_name, sku, unit_cost, quantity_ordered, quantity_received, subtotal, created_at, updated_at) VALUES (?, ?, ?, ?, 500, 5, 5, 2500, NOW(), NOW())")
                ->execute([$poId, $productId, "Bill Race Product {$tag}", "BRP-{$tag}"]);
            $poItemId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO goods_receipts (receipt_number, purchase_order_id, vendor_id, received_by_user_id, received_date, status, created_at, updated_at) VALUES (?, ?, ?, ?, CURDATE(), 'posted', NOW(), NOW())")
                ->execute(["GRN-BR-{$tag}", $poId, $vendorId, $adminId]);
            $grnId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO goods_receipt_items (goods_receipt_id, purchase_order_item_id, product_id, quantity_received, unit_cost, total_cost, created_at, updated_at) VALUES (?, ?, ?, 5, 500, 2500, NOW(), NOW())")
                ->execute([$grnId, $poItemId, $productId]);
            $grnItemId = (int) $pdo->lastInsertId();

            // Create two competing draft bills each claiming all 5 units of GRN-BR
            $pdo->prepare("INSERT INTO supplier_invoices (invoice_number, vendor_id, purchase_order_id, vendor_invoice_number, active_duplicate_key, bill_type, status, match_status, invoice_date, due_date, subtotal, matched_grni_amount, total_amount, created_by_user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'grn_matched', 'draft', 'matched', CURDATE(), CURDATE(), 2500, 2500, 2500, ?, NOW(), NOW())")
                ->execute(["BILL-R1-{$tag}", $vendorId, $poId, "EXT-R1-{$tag}", "{$vendorId}:EXT-R1-{$tag}", $adminId]);
            $bill1Id = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO supplier_invoice_items (supplier_invoice_id, purchase_order_id, purchase_order_item_id, goods_receipt_id, goods_receipt_item_id, product_id, description, sku, quantity, unit_cost, po_unit_cost_snapshot, grn_unit_cost_snapshot, matched_grni_amount, line_total, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'Race Item', ?, 5, 500, 500, 500, 2500, 2500, NOW(), NOW())")
                ->execute([$bill1Id, $poId, $poItemId, $grnId, $grnItemId, $productId, "BRP-{$tag}"]);

            $pdo->prepare("INSERT INTO supplier_invoices (invoice_number, vendor_id, purchase_order_id, vendor_invoice_number, active_duplicate_key, bill_type, status, match_status, invoice_date, due_date, subtotal, matched_grni_amount, total_amount, created_by_user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'grn_matched', 'draft', 'matched', CURDATE(), CURDATE(), 2500, 2500, 2500, ?, NOW(), NOW())")
                ->execute(["BILL-R2-{$tag}", $vendorId, $poId, "EXT-R2-{$tag}", "{$vendorId}:EXT-R2-{$tag}", $adminId]);
            $bill2Id = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO supplier_invoice_items (supplier_invoice_id, purchase_order_id, purchase_order_item_id, goods_receipt_id, goods_receipt_item_id, product_id, description, sku, quantity, unit_cost, po_unit_cost_snapshot, grn_unit_cost_snapshot, matched_grni_amount, line_total, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'Race Item', ?, 5, 500, 500, 500, 2500, 2500, NOW(), NOW())")
                ->execute([$bill2Id, $poId, $poItemId, $grnId, $grnItemId, $productId, "BRP-{$tag}"]);

            $basePath = base_path();
            $phpBinary = PHP_BINARY;
            $childEnv = ['DB_DATABASE' => $targetDb, 'APP_ENV' => 'testing'];
            foreach ($_SERVER as $k => $v) {
                if (is_string($k) && is_scalar($v) && !isset($childEnv[$k])) {
                    $childEnv[$k] = (string) $v;
                }
            }

            $procs = [];
            $pipes = [];
            foreach ([$bill1Id, $bill2Id] as $idx => $targetBillId) {
                $script = sprintf(
                    "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminSupplierInvoiceController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/supplier-invoices/%d/post', 'POST'); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->post(\$req, %d); echo \$res->getStatusCode();",
                    var_export($basePath . '/vendor/autoload.php', true),
                    var_export($basePath . '/bootstrap/app.php', true),
                    var_export($targetDb, true),
                    $adminId,
                    $targetBillId,
                    $targetBillId
                );
                $encoded = base64_encode($script);
                $procs[$idx] = proc_open([$phpBinary, '-r', "eval(base64_decode('{$encoded}'));"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$idx], $basePath, $childEnv);
            }

            $statuses = [];
            foreach ([0, 1] as $idx) {
                $out = stream_get_contents($pipes[$idx][1]);
                fclose($pipes[$idx][1]);
                fclose($pipes[$idx][2]);
                proc_close($procs[$idx]);
                $statuses[] = (int) trim($out);
            }

            sort($statuses);
            $this->assertSame([200, 422], $statuses, 'Only one concurrent bill posting worker may claim the 5 GRN units.');
            $this->assertSame(5, (int) $pdo->query("SELECT quantity_billed FROM goods_receipt_items WHERE id = {$grnItemId}")->fetchColumn());
            $postedCount = (int) $pdo->query("SELECT COUNT(*) FROM supplier_invoices WHERE id IN ({$bill1Id}, {$bill2Id}) AND status = 'posted'")->fetchColumn();
            $this->assertSame(1, $postedCount);

            // Concurrent duplicate vendor_invoice_number creation race -> only one succeeds (201), second fails closed (422)
            $dupRef = "DUP-RACE-{$tag}";
            $dupProcs = [];
            $dupPipes = [];
            foreach ([0, 1] as $idx) {
                $dupScript = sprintf(
                    "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminSupplierInvoiceController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/supplier-invoices', 'POST', ['vendor_id' => %d, 'vendor_invoice_number' => %s, 'bill_type' => 'freight_only', 'invoice_date' => date('Y-m-d'), 'items' => [['description' => 'Freight', 'quantity' => 1, 'unit_cost' => 150]]]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->store(\$req); echo \$res->getStatusCode();",
                    var_export($basePath . '/vendor/autoload.php', true),
                    var_export($basePath . '/bootstrap/app.php', true),
                    var_export($targetDb, true),
                    $adminId,
                    $vendorId,
                    var_export($dupRef, true)
                );
                $dupEncoded = base64_encode($dupScript);
                $dupProcs[$idx] = proc_open([$phpBinary, '-r', "eval(base64_decode('{$dupEncoded}'));"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dupPipes[$idx], $basePath, $childEnv);
            }
            $dupStatuses = [];
            foreach ([0, 1] as $idx) {
                $out = stream_get_contents($dupPipes[$idx][1]);
                fclose($dupPipes[$idx][1]);
                fclose($dupPipes[$idx][2]);
                proc_close($dupProcs[$idx]);
                $dupStatuses[] = (int) trim($out);
            }
            sort($dupStatuses);
            $this->assertSame([201, 422], $dupStatuses);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM supplier_invoices WHERE vendor_id = {$vendorId} AND vendor_invoice_number = '{$dupRef}'")->fetchColumn());
        } finally {
            if ($vendorId) {
                $extraIds = $pdo->query("SELECT id FROM supplier_invoices WHERE vendor_id = {$vendorId}")->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($extraIds as $eId) {
                    $pdo->exec("DELETE FROM supplier_invoice_items WHERE supplier_invoice_id = " . (int) $eId);
                    $pdo->exec("DELETE FROM supplier_invoices WHERE id = " . (int) $eId);
                    $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'SupplierInvoice' AND entity_id = " . (int) $eId);
                }
            }
            foreach ([$bill1Id, $bill2Id] as $bId) {
                if ($bId) {
                    $jeIds = $pdo->query("SELECT id FROM journal_entries WHERE reference_type = 'SupplierInvoice' AND reference_id = {$bId}")->fetchAll(\PDO::FETCH_COLUMN);
                    $pdo->exec("DELETE FROM supplier_invoice_items WHERE supplier_invoice_id = {$bId}");
                    $pdo->exec("DELETE FROM supplier_invoices WHERE id = {$bId}");
                    foreach ($jeIds as $jeId) {
                        $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id = " . (int) $jeId);
                        $pdo->exec("DELETE FROM journal_entries WHERE id = " . (int) $jeId);
                    }
                    $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'SupplierInvoice' AND entity_id = {$bId}");
                }
            }
            if ($grnItemId) {
                $pdo->exec("DELETE FROM goods_receipt_items WHERE id = {$grnItemId}");
            }
            if ($grnId) {
                $pdo->exec("DELETE FROM goods_receipts WHERE id = {$grnId}");
            }
            if ($poItemId) {
                $pdo->exec("DELETE FROM purchase_order_items WHERE id = {$poItemId}");
            }
            if ($poId) {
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
