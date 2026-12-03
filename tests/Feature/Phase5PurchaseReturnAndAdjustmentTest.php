<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Setting;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GlobalDocumentSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase5PurchaseReturnAndAdjustmentTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;
    private User $clerk;
    private User $approver;
    private User $viewOnly;
    private Category $category;
    private Product $product;
    private Vendor $vendor;
    private Vendor $otherVendor;
    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->clerk = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.create',
                'goods_receipts.view',
                'goods_receipts.manage',
                'supplier_invoices.view',
                'supplier_invoices.manage',
                'purchase_returns.view',
                'purchase_returns.manage',
                'supplier_adjustments.view',
                'supplier_adjustments.manage',
                'accounting.view',
                'accounting.manage',
            ],
        ]);

        $this->approver = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.approve',
                'purchase_returns.view',
                'purchase_returns.manage',
                'purchase_returns.approve',
                'supplier_adjustments.view',
                'supplier_adjustments.manage',
                'supplier_adjustments.approve',
                'supplier_invoices.view',
                'supplier_invoices.manage',
                'accounting.view',
                'accounting.manage',
            ],
        ]);

        $this->viewOnly = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['vendors.view', 'purchase_returns.view', 'supplier_adjustments.view', 'accounting.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'stage54-cat'],
            ['name' => 'Stage 5.4 Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stage 5.4 Inhaler ' . Str::random(5),
            'slug' => 's54-prod-' . strtolower(Str::random(8)),
            'sku' => 'S54-' . strtoupper(Str::random(6)),
            'price' => 2500.00,
            'cost_price' => 1000.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->vendor = Vendor::create([
            'vendor_code' => 'V54-' . strtoupper(Str::random(5)),
            'name' => 'Stage 5.4 Vendor',
            'company_name' => 'Chittagong Medical Supplies Ltd',
            'phone' => '017' . rand(10000000, 99999999),
            'email' => 'v54a-' . strtolower(Str::random(6)) . '@example.com',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ]);

        $this->otherVendor = Vendor::create([
            'vendor_code' => 'V54B-' . strtoupper(Str::random(5)),
            'name' => 'Stage 5.4 Other Vendor',
            'company_name' => 'Sylhet Pharma Imports',
            'phone' => '018' . rand(10000000, 99999999),
            'email' => 'v54b-' . strtolower(Str::random(6)) . '@example.com',
            'payment_terms' => 'net_15',
            'status' => 'active',
        ]);

        $bankCoa = ChartOfAccount::firstOrCreate(
            ['account_code' => '1020'],
            ['account_name' => 'Main Business Bank Account', 'account_type' => 'asset', 'is_system' => true, 'is_active' => true]
        );

        $this->bankAccount = BankAccount::create([
            'account_name' => 'DBBL Operating ' . Str::random(4),
            'account_number' => 'AC-' . rand(100000, 999999),
            'bank_name' => 'Dutch-Bangla Bank',
            'account_type' => 'bank',
            'chart_of_account_id' => $bankCoa->id,
            'opening_balance' => 100000.00,
            'current_balance' => 100000.00,
            'is_active' => true,
        ]);
    }

    private function createPoAndGrn(Vendor $vendor, int $qty, float $unitCost): array
    {
        Sanctum::actingAs($this->clerk, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => $unitCost, 'quantity_ordered' => $qty]],
        ])->assertStatus(201);
        $po = $poRes->json('purchase_order');

        Sanctum::actingAs($this->approver, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$po['id']}/approve")->assertStatus(200);

        Sanctum::actingAs($this->clerk, ['admin:access']);
        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $po['items'][0]['id'],
                'quantity_received' => $qty,
            ]],
        ])->assertStatus(201);

        $grn = GoodsReceipt::with('items')->findOrFail($grnRes->json('goods_receipt.id'));
        return ['po' => $po, 'grn' => $grn];
    }

    private function createPostedBill(Vendor $vendor, array $po, GoodsReceipt $grn, int $qty, float $unitCost): SupplierInvoice
    {
        Sanctum::actingAs($this->clerk, ['admin:access']);
        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $po['id'],
            'vendor_invoice_number' => 'VINV-' . strtoupper(Str::random(7)),
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $grn->items->first()->id,
                'quantity' => $qty,
                'unit_cost' => $unitCost,
            ]],
        ])->assertStatus(201);

        return SupplierInvoice::findOrFail($billRes->json('supplier_invoice.id'));
    }

    public function test_pre_bill_partial_return_updates_grni_fifo_stock_and_remaining_billable_qty(): void
    {
        $flow = $this->createPoAndGrn($this->vendor, 10, 500.00);
        $grn = $flow['grn'];
        $gi = $grn->items->first();

        Sanctum::actingAs($this->clerk, ['admin:access']);

        // Exceeding received qty must fail with 422
        $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'damaged',
            'reason' => 'Excess return probe',
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $gi->id, 'quantity' => 11]],
        ])->assertStatus(422);

        // Return 3 of 10 unbilled units
        $retRes = $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'damaged',
            'reason' => 'Damaged in transit',
            'external_reference' => 'RMA-PRE-01',
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $gi->id, 'quantity' => 3]],
        ], ['X-Idempotency-Key' => 's54-prebill-' . uniqid()])->assertStatus(201);

        $ret = PurchaseReturn::with('journalEntry.lines.account', 'items')->findOrFail($retRes->json('purchase_return.id'));
        $this->assertStringStartsWith('PRET-', $ret->return_number);
        $this->assertEquals('dispatched', $ret->status);
        $this->assertEquals('grni_reduction', $ret->settlement_target);
        $this->assertEquals(1500.00, $ret->total_inventory_cost);
        $this->assertEquals(1500.00, $ret->total_vendor_credit);
        $this->assertEquals(0.00, $ret->unsettled_claim_amount);

        // Verify Inventory, Layer & GRN item counters
        $this->assertEquals(7, (int) $this->product->fresh()->stock_quantity);
        $layer = InventoryCostLayer::where('goods_receipt_item_id', $gi->id)->firstOrFail();
        $this->assertEquals(7, (int) $layer->remaining_quantity);
        $gi->refresh();
        $this->assertEquals(3, (int) $gi->quantity_returned);
        $this->assertEquals(0, (int) $gi->quantity_returned_billed);
        $this->assertEquals(7, $gi->remaining_billable_quantity);
        $this->assertEquals(7, $gi->remaining_returnable_quantity);

        // Verify InventoryMovement created
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $this->product->id,
            'movement_type' => 'purchase_return',
            'quantity' => -3,
            'reference_type' => 'PurchaseReturn',
            'reference_id' => $ret->return_number,
        ]);

        // Verify GL Dr 2015 (1500) / Cr 1200 (1500)
        $je = $ret->journalEntry;
        $this->assertNotNull($je);
        $grniDebit = (float) $je->lines->first(fn ($l) => $l->account->account_code === '2015')?->debit;
        $invCredit = (float) $je->lines->first(fn ($l) => $l->account->account_code === '1200')?->credit;
        $this->assertEquals(1500.00, $grniDebit);
        $this->assertEquals(1500.00, $invCredit);

        // Now vendor bills only the remaining 7 intact units; GRNI 2015 must net cleanly to zero!
        $bill = $this->createPostedBill($this->vendor, $flow['po'], $grn, 7, 500.00);
        $this->assertEquals(3500.00, $bill->total_amount);

        // Reconcile 2015 GRNI parity
        $recon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEquals(0.00, (float) $recon->json('channels.goods_received_not_invoiced.difference'));
        $this->assertTrue((bool) $recon->json('channels.goods_received_not_invoiced.is_synced'));
    }

    public function test_billed_return_ap_claim_split_fifo_guard_and_lossless_reversal(): void
    {
        $flow1 = $this->createPoAndGrn($this->vendor, 5, 1000.00);
        $grn1 = $flow1['grn'];
        $gi1 = $grn1->items->first();
        $bill = $this->createPostedBill($this->vendor, $flow1['po'], $grn1, 5, 1000.00); // 5000 AP

        Sanctum::actingAs($this->clerk, ['admin:access']);
        // Pay 3500 against the 5000 bill, leaving 1500 open AP
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 3500.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'PAY-MIX-01',
            'allocations' => [['supplier_invoice_id' => $bill->id, 'amount' => 3500.00]],
        ])->assertStatus(201);

        // Return 2 units (@1100 credit vs @1000 inventory layer -> total credit 2200, variance -200 favorable/loss depending on direction):
        // Open AP = 1500, so 1500 reduces AP to 0 (bill becomes 'paid') and remaining 700 hits 1155 Vendor Receivables!
        $retRes = $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn1->id,
            'supplier_invoice_id' => $bill->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'rejected',
            'reason' => 'QC batch failure',
            'auto_dispatch' => true,
            'items' => [[
                'goods_receipt_item_id' => $gi1->id,
                'quantity' => 2,
                'credit_unit_cost' => 1100.00,
            ]],
        ])->assertStatus(201);

        $ret = PurchaseReturn::with('journalEntry.lines.account')->findOrFail($retRes->json('purchase_return.id'));
        $this->assertEquals('vendor_claim', $ret->settlement_target);
        $this->assertEquals(2000.00, $ret->total_inventory_cost);
        $this->assertEquals(2200.00, $ret->total_vendor_credit);
        $this->assertEquals(1500.00, $ret->credited_ap_amount);
        $this->assertEquals(700.00, $ret->unsettled_claim_amount);

        $bill->refresh();
        $this->assertEquals('paid', $bill->status);
        $this->assertEquals(1500.00, $bill->credited_amount);
        $this->assertEquals(0.00, $bill->due_amount);

        // Bill cannot be reversed while dispatched PurchaseReturn references it
        $this->postJson("/api/admin/supplier-invoices/{$bill->id}/reverse", ['reason' => 'Try reverse'])
            ->assertStatus(422);

        // Immutability check
        try {
            $ret->update(['status' => 'cancelled']);
            $this->fail('Expected LogicException on direct status mutation.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('transition', strtolower($e->getMessage()));
        }

        // Reverse the Purchase Return -> restores stock, layer, bill due balance, and creates balancing reversal JE
        $revRes = $this->postJson("/api/admin/purchase-returns/{$ret->id}/reverse", [
            'reason' => 'Vendor sent replacement onsite instead of return',
        ])->assertStatus(200);

        $ret->refresh();
        $this->assertEquals('reversed', $ret->status);
        $this->assertNotNull($ret->reversal_journal_entry_id);
        $this->assertEquals(0.00, $ret->unsettled_claim_amount);
        $this->assertEquals(5, (int) $this->product->fresh()->stock_quantity);

        $bill->refresh();
        $this->assertEquals('partially_paid', $bill->status);
        $this->assertEquals(0.00, $bill->credited_amount);
        $this->assertEquals(1500.00, $bill->due_amount);

        // Consume 4 of the 5 units from exact layer to test FIFO depleted guard vs fungible fallback
        $layer1 = InventoryCostLayer::where('goods_receipt_item_id', $gi1->id)->firstOrFail();
        $layer1->update(['remaining_quantity' => 1, 'is_depleted' => false]);
        $this->product->update(['stock_quantity' => 1]);

        // Add a second GRN with 3 units at higher cost 1300
        $flow2 = $this->createPoAndGrn($this->vendor, 3, 1300.00);
        // Stock is now 4 (1 from layer1 @ 1000, 3 from layer2 @ 1300).
        // Strict return of 2 units against GRN-1 without fallback must fail (422)
        $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn1->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'warranty',
            'reason' => 'Strict layer check',
            'allow_fungible_fifo_fallback' => false,
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $gi1->id, 'quantity' => 2]],
        ])->assertStatus(422);

        // With allow_fungible_fifo_fallback = true, consumes 1 from layer1 (@1000) + 1 from layer2 (@1300) = 2300 inventory cost!
        $fbRes = $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn1->id,
            'supplier_invoice_id' => $bill->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'warranty',
            'reason' => 'Fungible stock return',
            'allow_fungible_fifo_fallback' => true,
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $gi1->id, 'quantity' => 2, 'credit_unit_cost' => 1000.00]],
        ])->assertStatus(201);

        $fbRet = PurchaseReturn::findOrFail($fbRes->json('purchase_return.id'));
        $this->assertEquals(2300.00, $fbRet->total_inventory_cost);
        $this->assertEquals(2000.00, $fbRet->total_vendor_credit);
        $this->assertEquals(300.00, $fbRet->variance_amount);
        $this->assertEquals(2, (int) $this->product->fresh()->stock_quantity);
    }

    public function test_supplier_adjustments_advance_refunds_sod_period_lock_reconciliation_and_statement(): void
    {
        $flow = $this->createPoAndGrn($this->vendor, 5, 1000.00);
        $gi = $flow['grn']->items->first();
        $bill = $this->createPostedBill($this->vendor, $flow['po'], $flow['grn'], 5, 1000.00); // 5000 AP

        Sanctum::actingAs($this->clerk, ['admin:access']);

        // 1. Standalone Debit Note -> creates 1155 Vendor Claim of 800
        $dnClaimRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'adjustment_type' => 'debit_note',
            'category' => 'price_allowance',
            'adjustment_date' => now()->toDateString(),
            'amount' => 800.00,
            'reference_number' => 'DN-CLAIM-01',
            'reason' => 'Quarterly volume rebate claim',
        ])->assertStatus(201);
        $dnClaimId = (int) $dnClaimRes->json('supplier_adjustment.id');
        $dnClaimNum = $dnClaimRes->json('supplier_adjustment.adjustment_number');

        // Duplicate reference_number per vendor blocked (422)
        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'adjustment_type' => 'debit_note',
            'category' => 'price_allowance',
            'adjustment_date' => now()->toDateString(),
            'amount' => 100.00,
            'reference_number' => 'DN-CLAIM-01',
            'reason' => 'Duplicate ref probe',
        ])->assertStatus(422);

        // 2. Credit Note -> upward surcharge on BILL (+300), increasing AP & due_amount to 5300
        $cnRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'supplier_invoice_id' => $bill->id,
            'adjustment_type' => 'credit_note',
            'category' => 'freight_surcharge',
            'adjustment_date' => now()->toDateString(),
            'amount' => 300.00,
            'reference_number' => 'CN-SUR-01',
            'reason' => 'Special cold-chain freight surcharge',
        ])->assertStatus(201);
        $cnId = (int) $cnRes->json('supplier_adjustment.id');
        $cnNum = $cnRes->json('supplier_adjustment.adjustment_number');

        $bill->refresh();
        $this->assertEquals(300.00, (float) $bill->debit_adjustment_amount);
        $this->assertEquals(5300.00, $bill->due_amount);

        // 3. Claim Offset -> apply 800 claim against BILL (due becomes 4500, DN claim settled to 0)
        $offsetRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'supplier_invoice_id' => $bill->id,
            'related_adjustment_id' => $dnClaimId,
            'adjustment_type' => 'claim_offset',
            'category' => 'claim_settlement',
            'adjustment_date' => now()->toDateString(),
            'amount' => 800.00,
            'reason' => 'Offset rebate claim against open bill',
        ])->assertStatus(201);
        $offsetId = (int) $offsetRes->json('supplier_adjustment.id');

        $bill->refresh();
        $this->assertEquals(4500.00, $bill->due_amount);
        $this->assertEquals(0.00, (float) SupplierAdjustment::findOrFail($dnClaimId)->unsettled_claim_amount);

        // 4. Advance Payment (2000) & Unused Advance Refund (600) + Over-refund blocked + Reversal
        $advRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'amount' => 2000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'ADV-S54-01',
        ])->assertStatus(201);
        $adv = SupplierPayment::findOrFail($advRes->json('supplier_payment.id'));
        $bankAfterAdv = (float) $this->bankAccount->fresh()->current_balance;

        // Excess advance refund (> 2000) fails with 422
        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'related_supplier_payment_id' => $adv->id,
            'adjustment_type' => 'refund_receipt',
            'category' => 'advance_refund',
            'adjustment_date' => now()->toDateString(),
            'amount' => 2100.00,
            'bank_account_id' => $this->bankAccount->id,
            'reason' => 'Excess advance refund',
        ])->assertStatus(422);

        // Refund 600 unused advance -> Bank +600, Advance unapplied = 1400
        $advRefRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'related_supplier_payment_id' => $adv->id,
            'adjustment_type' => 'refund_receipt',
            'category' => 'advance_refund',
            'adjustment_date' => now()->toDateString(),
            'amount' => 600.00,
            'bank_account_id' => $this->bankAccount->id,
            'reason' => 'Vendor refunded unused advance tranche',
        ])->assertStatus(201);
        $advRefId = (int) $advRefRes->json('supplier_adjustment.id');
        $advRefNum = $advRefRes->json('supplier_adjustment.adjustment_number');

        $adv->refresh();
        $this->assertEquals(600.00, $adv->refunded_amount);
        $this->assertEquals(1400.00, $adv->unapplied_amount);
        $this->assertEquals($bankAfterAdv + 600.00, (float) $this->bankAccount->fresh()->current_balance);

        // Test Billed Return exceeding remaining AP (open AP = 4500; return 5 units @1000 = 5000 -> 4500 AP + 500 claim 1155) -> Refund Receipt settles claim & marks PRET settled!
        $retRes = $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $flow['grn']->id,
            'supplier_invoice_id' => $bill->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'damaged',
            'reason' => 'Full batch return creating claim',
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $gi->id, 'quantity' => 5]],
        ])->assertStatus(201);
        $claimPretId = (int) $retRes->json('purchase_return.id');
        $this->assertEquals(500.00, (float) $retRes->json('purchase_return.unsettled_claim_amount'));

        $claimRefRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'purchase_return_id' => $claimPretId,
            'adjustment_type' => 'refund_receipt',
            'category' => 'return_settlement',
            'adjustment_date' => now()->toDateString(),
            'amount' => 500.00,
            'bank_account_id' => $this->bankAccount->id,
            'reason' => 'Vendor refunded 1155 return claim balance',
        ])->assertStatus(201);
        $this->assertEquals('settled', PurchaseReturn::findOrFail($claimPretId)->status);
        $this->assertEquals(0.00, (float) PurchaseReturn::findOrFail($claimPretId)->unsettled_claim_amount);

        // 5. SoD Approval Threshold Check on Adjustment
        Setting::set('p2p_adjustment_approval_threshold', '500');
        $pendingRes = $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'adjustment_type' => 'debit_note',
            'category' => 'damaged_claim',
            'adjustment_date' => now()->toDateString(),
            'amount' => 750.00,
            'reason' => 'Needs independent SoD approval',
            'submit_for_approval' => true,
            'auto_post' => false,
        ])->assertStatus(201);
        $pendingId = (int) $pendingRes->json('supplier_adjustment.id');
        $this->assertEquals('pending_approval', $pendingRes->json('supplier_adjustment.status'));

        // Self-approval blocked (422)
        $this->postJson("/api/admin/supplier-adjustments/{$pendingId}/approve", ['auto_post' => true])
            ->assertStatus(422);

        // Different approver succeeds -> posts 750 Dr 1155 / Cr 5040
        Sanctum::actingAs($this->approver, ['admin:access']);
        $this->postJson("/api/admin/supplier-adjustments/{$pendingId}/approve", ['auto_post' => true])
            ->assertStatus(200)
            ->assertJsonPath('supplier_adjustment.status', 'posted');

        // RBAC check: viewOnly cannot create adjustments or returns (403)
        Sanctum::actingAs($this->viewOnly, ['admin:access']);
        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'adjustment_type' => 'debit_note',
            'category' => 'price_allowance',
            'adjustment_date' => now()->toDateString(),
            'amount' => 100.00,
            'reason' => 'Unauthorized',
        ])->assertStatus(403);
        $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $flow['grn']->id,
            'return_date' => now()->toDateString(),
            'reason_category' => 'damaged',
            'reason' => 'Unauthorized',
            'items' => [['goods_receipt_item_id' => $gi->id, 'quantity' => 1]],
        ])->assertStatus(403);

        // PeriodLockGuard blocks closed period adjustments
        Sanctum::actingAs($this->clerk, ['admin:access']);
        $lockDate = now()->subMonths(2)->startOfMonth()->addDays(5)->toDateString();
        $existingPeriod = AccountingPeriod::where('start_date', '<=', $lockDate)->where('end_date', '>=', $lockDate)->first();
        if ($existingPeriod) {
            $existingPeriod->update(['status' => 'closed']);
        } else {
            $fy = FiscalYear::firstOrCreate(
                ['name' => 'FY-S54-LOCK'],
                ['start_date' => now()->subMonths(6)->startOfMonth()->toDateString(), 'end_date' => now()->addMonths(6)->endOfMonth()->toDateString(), 'status' => 'open']
            );
            AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 97,
                'period_name' => 'Closed Prior Period S54',
                'start_date' => now()->subMonths(2)->startOfMonth()->toDateString(),
                'end_date' => now()->subMonths(2)->endOfMonth()->toDateString(),
                'status' => 'closed',
            ]);
        }
        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'adjustment_type' => 'debit_note',
            'category' => 'price_allowance',
            'adjustment_date' => $lockDate,
            'amount' => 100.00,
            'reason' => 'Locked period test',
        ])->assertStatus(422);

        // Check Reconciliation across all P2P channels (AP 2010, Advances 1150, GRNI 2015, Vendor Claims 1155)
        $recon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEquals(0.00, (float) $recon->json('channels.accounts_payable.difference'));
        $this->assertEquals(0.00, (float) $recon->json('channels.supplier_advances.difference'));
        $this->assertEquals(0.00, (float) $recon->json('channels.vendor_receivables.difference'));
        $this->assertTrue((bool) $recon->json('channels.accounts_payable.is_synced'));
        $this->assertTrue((bool) $recon->json('channels.supplier_advances.is_synced'));
        $this->assertTrue((bool) $recon->json('channels.vendor_receivables.is_synced'));

        // Check Vendor Statement includes 1155 open claims & net position
        $stmt = $this->getJson("/api/admin/vendors/{$this->vendor->id}/statement")->assertStatus(200);
        $this->assertEquals(750.00, (float) $stmt->json('summary.open_vendor_claims'));
        $this->assertEquals(1400.00, (float) $stmt->json('summary.unapplied_advances'));
        $this->assertTrue((bool) $stmt->json('summary.gl_reconciled'));

        // Check Payables Summary exposes open_vendor_claims & gl_vendor_claims_balance
        $payables = $this->getJson('/api/admin/accounting/payables')->assertStatus(200);
        $this->assertArrayHasKey('open_vendor_claims', $payables->json('summary'));
        $this->assertArrayHasKey('gl_vendor_claims_balance', $payables->json('summary'));

        // Check GlobalDocumentSearchService resolves both PRET and SADJ documents cleanly
        $searchService = app(GlobalDocumentSearchService::class);
        $sadjHits = $searchService->search($this->clerk, ['q' => $cnNum]);
        $this->assertNotEmpty($sadjHits['results']);
        $this->assertStringContainsString('/admin/supplier-adjustments/', $sadjHits['results'][0]['destination_url']);
        $pretNum = $retRes->json('purchase_return.return_number');
        $pretHits = $searchService->search($this->clerk, ['q' => $pretNum]);
        $this->assertNotEmpty($pretHits['results']);
        $this->assertStringContainsString('/admin/purchase-returns/', $pretHits['results'][0]['destination_url']);

        // Verify AuditLogs exist
        $this->assertTrue(AuditLog::where('entity_type', 'SupplierAdjustment')->where('entity_id', $advRefId)->exists());
        $this->assertTrue(AuditLog::where('entity_type', 'SupplierAdjustment')->where('entity_id', $offsetId)->exists());
        $this->assertTrue(AuditLog::where('entity_type', 'SupplierAdjustment')->where('entity_id', $cnId)->exists());
        $this->assertTrue(AuditLog::where('entity_type', 'SupplierAdjustment')->where('entity_id', (int) $claimRefRes->json('supplier_adjustment.id'))->exists());
    }

    public function test_concurrent_purchase_return_and_advance_refund_lock_integrity(): void
    {
        $targetDb = (string) DB::connection()->getDatabaseName();
        $this->assertNotSame('ecommerce', $targetDb, 'Concurrency test must never run against live ecommerce DB.');

        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $targetDb);
        $pdo = new \PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        $tag = strtoupper(Str::random(6));
        $adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'super_admin' LIMIT 1")->fetchColumn();
        $categoryId = (int) $pdo->query("SELECT id FROM categories LIMIT 1")->fetchColumn();
        $bankCoaId = (int) $pdo->query("SELECT id FROM chart_of_accounts WHERE account_code = '1020' LIMIT 1")->fetchColumn();

        $vendorId = null;
        $bankAccountId = null;
        $productId = null;
        $poId = null;
        $grnId = null;
        $grnItemId = null;
        $layerId = null;
        $advId = null;

        try {
            $pdo->prepare("INSERT INTO bank_accounts (account_name, account_number, bank_name, account_type, chart_of_account_id, opening_balance, current_balance, is_active, created_at, updated_at) VALUES (?, ?, 'Race Bank', 'bank', ?, 50000, 50000, 1, NOW(), NOW())")
                ->execute(["Race Bank {$tag}", "RC-{$tag}", $bankCoaId]);
            $bankAccountId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO vendors (vendor_code, name, company_name, phone, payment_terms, status, created_at, updated_at) VALUES (?, 'Ret Race', ?, '01900007788', 'net_30', 'active', NOW(), NOW())")
                ->execute(["VND-RR-{$tag}", "Ret Race {$tag}"]);
            $vendorId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO products (category_id, name, slug, sku, price, cost_price, stock_quantity, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 2000, 1000, 5, 1, NOW(), NOW())")
                ->execute([$categoryId, "Race Prod {$tag}", "race-prod-{$tag}", "RACE-{$tag}"]);
            $productId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_orders (po_number, vendor_id, status, order_date, subtotal, total_amount, created_by_user_id, approved_by_user_id, approved_at, created_at, updated_at) VALUES (?, ?, 'received', CURDATE(), 5000, 5000, ?, ?, NOW(), NOW(), NOW())")
                ->execute(["PO-RR-{$tag}", $vendorId, $adminId, $adminId]);
            $poId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, product_id, product_name, sku, unit_cost, quantity_ordered, quantity_received, subtotal, created_at, updated_at) VALUES (?, ?, ?, ?, 1000, 5, 5, 5000, NOW(), NOW())")
                ->execute([$poId, $productId, "Race Prod {$tag}", "RACE-{$tag}"]);
            $poItemId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO goods_receipts (receipt_number, purchase_order_id, vendor_id, status, received_date, received_by_user_id, created_at, updated_at) VALUES (?, ?, ?, 'posted', CURDATE(), ?, NOW(), NOW())")
                ->execute(["GRN-RR-{$tag}", $poId, $vendorId, $adminId]);
            $grnId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO goods_receipt_items (goods_receipt_id, purchase_order_item_id, product_id, quantity_received, quantity_returned, quantity_returned_billed, quantity_billed, unit_cost, total_cost, created_at, updated_at) VALUES (?, ?, ?, 5, 0, 0, 0, 1000, 5000, NOW(), NOW())")
                ->execute([$grnId, $poItemId, $productId]);
            $grnItemId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO inventory_cost_layers (product_id, goods_receipt_item_id, unit_cost, initial_quantity, remaining_quantity, is_depleted, created_at, updated_at) VALUES (?, ?, 1000, 5, 5, 0, NOW(), NOW())")
                ->execute([$productId, $grnItemId]);
            $layerId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO supplier_payments (payment_number, payment_type, status, vendor_id, amount, applied_amount, refunded_amount, payment_method, bank_account_id, payment_date, created_by_user_id, posted_by_user_id, posted_at, created_at, updated_at) VALUES (?, 'advance', 'posted', ?, 2000, 0, 0, 'bank_transfer', ?, CURDATE(), ?, ?, NOW(), NOW(), NOW())")
                ->execute(["SADV-RR-{$tag}", $vendorId, $bankAccountId, $adminId, $adminId]);
            $advId = (int) $pdo->lastInsertId();

            $basePath = base_path();
            $phpBinary = PHP_BINARY;
            $childEnv = ['DB_DATABASE' => $targetDb, 'APP_ENV' => 'testing'];
            foreach ($_SERVER as $k => $v) {
                if (is_string($k) && is_scalar($v) && !isset($childEnv[$k])) {
                    $childEnv[$k] = (string) $v;
                }
            }

            $runRace = function (string $innerScript) use ($phpBinary, $basePath, $childEnv): array {
                $encoded = base64_encode($innerScript);
                $procs = [];
                $pipes = [];
                foreach ([0, 1] as $idx) {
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
                return $statuses;
            };

            // Race A: two parallel workers try to return 4 of 5 received units
            $pretScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminPurchaseReturnController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/purchase-returns', 'POST', ['vendor_id' => %d, 'goods_receipt_id' => %d, 'return_date' => date('Y-m-d'), 'reason_category' => 'damaged', 'reason' => 'Race return', 'auto_dispatch' => true, 'items' => [['goods_receipt_item_id' => %d, 'quantity' => 4]]]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->store(\$req); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $adminId,
                $vendorId,
                $grnId,
                $grnItemId
            );
            $pretStatuses = $runRace($pretScript);
            $this->assertSame([201, 422], $pretStatuses, 'Only one concurrent return of 4/5 units may dispatch.');
            $this->assertEquals(4, (int) $pdo->query("SELECT quantity_returned FROM goods_receipt_items WHERE id = {$grnItemId}")->fetchColumn());
            $this->assertEquals(1, (int) $pdo->query("SELECT remaining_quantity FROM inventory_cost_layers WHERE id = {$layerId}")->fetchColumn());

            // Race B: two parallel workers try to refund full 2000 from same SADV advance
            $advRefScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminSupplierAdjustmentController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/supplier-adjustments', 'POST', ['vendor_id' => %d, 'related_supplier_payment_id' => %d, 'adjustment_type' => 'refund_receipt', 'category' => 'advance_refund', 'adjustment_date' => date('Y-m-d'), 'amount' => 2000.00, 'bank_account_id' => %d, 'reason' => 'Race advance refund', 'auto_post' => true]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->store(\$req); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $adminId,
                $vendorId,
                $advId,
                $bankAccountId
            );
            $advRefStatuses = $runRace($advRefScript);
            $this->assertSame([201, 422], $advRefStatuses, 'Only one parallel worker may refund full 2000 unapplied advance.');
            $this->assertEquals(2000.00, (float) $pdo->query("SELECT refunded_amount FROM supplier_payments WHERE id = {$advId}")->fetchColumn());
        } finally {
            $jeIds = [];
            if ($vendorId) {
                $retIds = $pdo->query("SELECT id FROM purchase_returns WHERE vendor_id = {$vendorId}")->fetchAll(\PDO::FETCH_COLUMN);
                foreach (['purchase_returns', 'supplier_adjustments'] as $tbl) {
                    $rows = $pdo->query("SELECT journal_entry_id FROM {$tbl} WHERE vendor_id = {$vendorId} AND journal_entry_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
                    $jeIds = array_merge($jeIds, $rows);
                }
                if (!empty($retIds)) {
                    $idList = implode(',', array_map('intval', $retIds));
                    $pdo->exec("DELETE FROM purchase_return_items WHERE purchase_return_id IN ({$idList})");
                }
                $pdo->exec("DELETE FROM supplier_adjustments WHERE vendor_id = {$vendorId}");
                $pdo->exec("DELETE FROM purchase_returns WHERE vendor_id = {$vendorId}");
                $pdo->exec("DELETE FROM supplier_payments WHERE vendor_id = {$vendorId}");
            }
            if ($productId) {
                $pdo->exec("DELETE FROM inventory_movements WHERE product_id = {$productId}");
                $pdo->exec("DELETE FROM inventory_cost_layers WHERE product_id = {$productId}");
            }
            if ($grnId) {
                $pdo->exec("DELETE FROM goods_receipt_items WHERE goods_receipt_id = {$grnId}");
            }
            if ($vendorId) {
                $pdo->exec("DELETE FROM goods_receipts WHERE vendor_id = {$vendorId}");
            }
            if ($poId) {
                $pdo->exec("DELETE FROM purchase_order_items WHERE purchase_order_id = {$poId}");
            }
            if ($vendorId) {
                $pdo->exec("DELETE FROM purchase_orders WHERE vendor_id = {$vendorId}");
            }
            if ($productId) {
                $pdo->exec("DELETE FROM products WHERE id = {$productId}");
            }
            foreach (array_unique(array_filter($jeIds)) as $jeId) {
                $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id = " . (int) $jeId);
                $pdo->exec("DELETE FROM journal_entries WHERE id = " . (int) $jeId);
            }
            if ($vendorId) {
                $pdo->exec("DELETE FROM vendors WHERE id = {$vendorId}");
            }
            if ($bankAccountId) {
                $pdo->exec("DELETE FROM bank_accounts WHERE id = {$bankAccountId}");
            }
        }
    }
}
