<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase5P2PWorkbenchAndClosureTest extends TestCase
{
    use DatabaseTransactions;

    private User $clerk;
    private User $approver;
    private User $noAcctUser;
    private Category $category;
    private Product $product;
    private Vendor $vendor;
    private Vendor $otherVendor;
    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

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
                'purchase_returns.approve',
                'supplier_adjustments.view',
                'supplier_adjustments.approve',
                'accounting.view',
                'accounting.manage',
            ],
        ]);

        $this->noAcctUser = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['vendors.view', 'purchase_orders.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'stage55-cat'],
            ['name' => 'Stage 5.5 Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stage 5.5 Nebulizer ' . Str::random(5),
            'slug' => 's55-prod-' . strtolower(Str::random(8)),
            'sku' => 'S55-' . strtoupper(Str::random(6)),
            'price' => 3000.00,
            'cost_price' => 1000.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->vendor = Vendor::create([
            'vendor_code' => 'V55-' . strtoupper(Str::random(5)),
            'name' => 'Stage 5.5 Primary Vendor',
            'company_name' => 'Apex MedTech Dhaka',
            'phone' => '017' . rand(10000000, 99999999),
            'email' => 'v55-' . strtolower(Str::random(6)) . '@example.com',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ]);

        $this->otherVendor = Vendor::create([
            'vendor_code' => 'V55B-' . strtoupper(Str::random(5)),
            'name' => 'Stage 5.5 Other Vendor',
            'company_name' => 'Bengal Surgical Co',
            'phone' => '018' . rand(10000000, 99999999),
            'email' => 'v55b-' . strtolower(Str::random(6)) . '@example.com',
            'payment_terms' => 'net_15',
            'status' => 'active',
        ]);

        $bankCoa = ChartOfAccount::firstOrCreate(
            ['account_code' => '1020'],
            ['account_name' => 'Main Business Bank Account', 'account_type' => 'asset', 'is_system' => true, 'is_active' => true]
        );

        $this->bankAccount = BankAccount::create([
            'account_name' => 'DBBL Closure ' . Str::random(4),
            'account_number' => 'AC-' . rand(100000, 999999),
            'bank_name' => 'Dutch-Bangla Bank',
            'account_type' => 'bank',
            'chart_of_account_id' => $bankCoa->id,
            'opening_balance' => 200000.00,
            'current_balance' => 200000.00,
            'is_active' => true,
        ]);
    }

    public function test_end_to_end_p2p_lifecycle_and_workbench_parity(): void
    {
        // RBAC guard check
        Sanctum::actingAs($this->noAcctUser, ['admin:access']);
        $this->getJson('/api/admin/accounting/p2p-workbench')->assertStatus(403);

        // 1. PO for 10 units @ 1000 = 10,000 -> approve
        Sanctum::actingAs($this->clerk, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $this->vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 1000.00, 'quantity_ordered' => 10]],
        ])->assertStatus(201);
        $po = $poRes->json('purchase_order');

        Sanctum::actingAs($this->approver, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$po['id']}/approve")->assertStatus(200);

        // 2. Partial GRN for 6 units -> leaves 4 qty open on PO (4,000 commitment) + 6,000 in 2015 GRNI
        Sanctum::actingAs($this->clerk, ['admin:access']);
        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity_received' => 6]],
        ])->assertStatus(201);
        $grn = $grnRes->json('goods_receipt');
        $grnItemId = (int) $grn['items'][0]['id'];

        // 3. Partial BILL for 4 units -> clears 4,000 GRNI (leaving 2,000 in 2015 GRNI), recognizes 4,000 in 2010 AP
        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $po['id'],
            'vendor_invoice_number' => 'E2E-VINV-01',
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [['goods_receipt_item_id' => $grnItemId, 'quantity' => 4, 'unit_cost' => 1000.00]],
        ])->assertStatus(201);
        $billId = (int) $billRes->json('supplier_invoice.id');

        // 4. Advance (SADV 2,500) -> apply 1,500 (SPALLOC) + Cash SPAY (1,000) -> Open AP becomes 1,500; Unapplied Adv = 1,000
        $advRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'purchase_order_id' => $po['id'],
            'amount' => 2500.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'E2E-ADV-01',
        ])->assertStatus(201);
        $advId = (int) $advRes->json('supplier_payment.id');

        $this->postJson("/api/admin/supplier-payments/{$advId}/apply-advance", [
            'allocation_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $billId, 'amount' => 1500.00]],
        ])->assertStatus(200);

        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 1000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'E2E-PAY-01',
            'allocations' => [['supplier_invoice_id' => $billId, 'amount' => 1000.00]],
        ])->assertStatus(201);

        // 5. Billed PRET for 2 units (2,000) against BILL -> reduces 1,500 open AP to 0 ('paid') & creates 500 claim on 1155
        $pretRes = $this->postJson('/api/admin/purchase-returns', [
            'vendor_id' => $this->vendor->id,
            'goods_receipt_id' => $grn['id'],
            'supplier_invoice_id' => $billId,
            'return_date' => now()->toDateString(),
            'reason_category' => 'damaged',
            'reason' => 'E2E damaged units',
            'auto_dispatch' => true,
            'items' => [['goods_receipt_item_id' => $grnItemId, 'quantity' => 2]],
        ])->assertStatus(201);
        $pretId = (int) $pretRes->json('purchase_return.id');

        // 6. SADJ Credit Note (+400 surcharge on BILL -> reopens AP due = 400) + Advance Refund (-300 on SADV -> unapplied Adv = 700) + Claim Offset (400 from PRET against BILL -> AP due = 0, PRET remaining claim = 100)
        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'supplier_invoice_id' => $billId,
            'adjustment_type' => 'credit_note',
            'category' => 'freight_surcharge',
            'adjustment_date' => now()->toDateString(),
            'amount' => 400.00,
            'reason' => 'E2E freight add-on',
        ])->assertStatus(201);

        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'related_supplier_payment_id' => $advId,
            'adjustment_type' => 'refund_receipt',
            'category' => 'advance_refund',
            'adjustment_date' => now()->toDateString(),
            'amount' => 300.00,
            'bank_account_id' => $this->bankAccount->id,
            'reason' => 'E2E partial advance refund',
        ])->assertStatus(201);

        $this->postJson('/api/admin/supplier-adjustments', [
            'vendor_id' => $this->vendor->id,
            'supplier_invoice_id' => $billId,
            'purchase_return_id' => $pretId,
            'adjustment_type' => 'claim_offset',
            'category' => 'claim_settlement',
            'adjustment_date' => now()->toDateString(),
            'amount' => 400.00,
            'reason' => 'E2E claim offset against reopened surcharge',
        ])->assertStatus(201);

        // 7. Verify Workbench + Reconciliation + Vendor Statement + Payables agree with zero discrepancy
        $wb = $this->getJson("/api/admin/accounting/p2p-workbench?vendor_id={$this->vendor->id}")
            ->assertStatus(200);

        $this->assertTrue((bool) $wb->json('summary.is_fully_reconciled'));
        $this->assertEquals(0, (int) $wb->json('summary.critical_exception_count'));
        $this->assertEquals(4, (int) $wb->json('summary.open_po_outstanding_qty'));
        $this->assertEquals(4000.00, (float) $wb->json('summary.open_po_commitment_amount'));
        $this->assertEquals(2000.00, (float) $wb->json('summary.unbilled_grni_amount'));
        $this->assertEquals(0.00, (float) $wb->json('summary.open_ap_amount'));
        $this->assertEquals(700.00, (float) $wb->json('summary.unapplied_advance_amount'));
        $this->assertEquals(100.00, (float) $wb->json('summary.open_claim_amount'));

        $this->assertTrue((bool) $wb->json('reconciliation.grni_2015.is_synced'));
        $this->assertTrue((bool) $wb->json('reconciliation.ap_2010.is_synced'));
        $this->assertTrue((bool) $wb->json('reconciliation.advances_1150.is_synced'));
        $this->assertTrue((bool) $wb->json('reconciliation.claims_1155.is_synced'));
        $this->assertTrue((bool) $wb->json('reconciliation.p2p_journal_balance.is_synced'));
        $this->assertTrue((bool) $wb->json('reconciliation.vendor_subledger_parity.is_synced'));

        // Vendor position row agrees with statement
        $vp = $wb->json('vendor_positions.0');
        $this->assertEquals(4000.00, (float) $vp['open_po_commitments']);
        $this->assertEquals(2000.00, (float) $vp['unbilled_grni']);
        $this->assertEquals(0.00, (float) $vp['open_ap_due']);
        $this->assertEquals(700.00, (float) $vp['unapplied_advances']);
        $this->assertEquals(100.00, (float) $vp['open_vendor_claims']);
        $this->assertEquals(-800.00, (float) $vp['net_supplier_position']);

        $stmt = $this->getJson("/api/admin/vendors/{$this->vendor->id}/statement")->assertStatus(200);
        $this->assertEquals(-800.00, (float) $stmt->json('summary.net_supplier_position'));
        $this->assertTrue((bool) $stmt->json('summary.gl_reconciled'));

        $payables = $this->getJson('/api/admin/accounting/payables')->assertStatus(200);
        $vRow = collect($payables->json('vendors'))->firstWhere('id', $this->vendor->id);
        $this->assertEquals(700.00, (float) $vRow['unapplied_advances']);
        $this->assertEquals(100.00, (float) $vRow['open_vendor_claims']);
        $this->assertEquals(-800.00, (float) $vRow['net_supplier_position']);
    }

    public function test_deliberate_discrepancies_are_detected_and_exposed_never_masked(): void
    {
        Sanctum::actingAs($this->clerk, ['admin:access']);

        // 1. Create clean PO -> GRN -> Overdue BILL + missing JE bill + counter mismatch + cross-vendor GRN + manual GL variance
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $this->vendor->id,
            'order_date' => now()->subDays(45)->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 500.00, 'quantity_ordered' => 4]],
        ])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');
        $poItemId = (int) $poRes->json('purchase_order.items.0.id');

        Sanctum::actingAs($this->approver, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);

        Sanctum::actingAs($this->clerk, ['admin:access']);
        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->subDays(40)->toDateString(),
            'items' => [['purchase_order_item_id' => $poItemId, 'quantity_received' => 4]],
        ])->assertStatus(201);
        $grnId = (int) $grnRes->json('goods_receipt.id');
        $grnItemId = (int) $grnRes->json('goods_receipt.items.0.id');

        // Overdue bill (invoice_date & due_date in past)
        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $poId,
            'vendor_invoice_number' => 'EXC-VINV-01',
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->subDays(40)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'auto_post' => true,
            'items' => [['goods_receipt_item_id' => $grnItemId, 'quantity' => 4, 'unit_cost' => 500.00]],
        ])->assertStatus(201);
        $billId = (int) $billRes->json('supplier_invoice.id');

        // Deliberate Anomaly A: Direct unlinked manual JE skewing GL 2010 AP by +333.33
        $apCoa = ChartOfAccount::where('account_code', '2010')->firstOrFail();
        $expCoa = ChartOfAccount::where('account_type', 'expense')->firstOrFail();
        $skewJe = JournalEntry::create([
            'entry_number' => 'JE-SKEW-' . strtoupper(Str::random(5)),
            'entry_date' => now()->toDateString(),
            'reference_type' => 'Manual',
            'reference_id' => 999999,
            'narration' => 'Deliberate GL skew for Stage 5.5 parity test',
            'status' => 'posted',
            'created_by_user_id' => $this->clerk->id,
        ]);
        JournalEntryLine::create(['journal_entry_id' => $skewJe->id, 'chart_of_account_id' => $expCoa->id, 'debit' => 333.33, 'credit' => 0]);
        JournalEntryLine::create(['journal_entry_id' => $skewJe->id, 'chart_of_account_id' => $apCoa->id, 'debit' => 0, 'credit' => 333.33]);

        // Deliberate Anomaly B: Raw SQL counter out-of-bounds on GRN item (quantity_returned > quantity_received)
        DB::table('goods_receipt_items')->where('id', $grnItemId)->update(['quantity_returned' => 9]);

        // Deliberate Anomaly C: Raw SQL posted bill marked 'paid' while retaining due balance (status mismatch) + missing JE row
        DB::table('supplier_invoices')->insert([
            'invoice_number' => 'BILL-CORRUPT-' . strtoupper(Str::random(4)),
            'vendor_id' => $this->vendor->id,
            'vendor_invoice_number' => 'CRPT-01',
            'active_duplicate_key' => $this->vendor->id . ':CRPT-01',
            'bill_type' => 'direct_service',
            'status' => 'paid',
            'match_status' => 'matched',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'subtotal' => 250.00,
            'total_amount' => 250.00,
            'paid_amount' => 0.00,
            'credited_amount' => 0.00,
            'debit_adjustment_amount' => 0.00,
            'journal_entry_id' => null,
            'created_by_user_id' => $this->clerk->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Verify /reconciliation/status reports AP variance & all_in_sync === false
        $recon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertFalse((bool) $recon->json('channels.accounts_payable.is_synced'));
        $this->assertEquals(333.33, (float) $recon->json('channels.accounts_payable.difference'));
        $this->assertFalse((bool) $recon->json('summary.all_in_sync'));

        // Verify /p2p-workbench exposes ALL injected discrepancies explicitly without masking
        $wb = $this->getJson('/api/admin/accounting/p2p-workbench')->assertStatus(200);
        $this->assertFalse((bool) $wb->json('summary.is_fully_reconciled'));
        $this->assertFalse((bool) $wb->json('reconciliation.ap_2010.is_synced'));
        $this->assertEquals(333.33, (float) $wb->json('reconciliation.ap_2010.difference'));
        $this->assertGreaterThanOrEqual(1, (int) $wb->json('integrity_checks.missing_je_count'));
        $this->assertGreaterThanOrEqual(1, (int) $wb->json('integrity_checks.counter_mismatch_count'));
        $this->assertGreaterThanOrEqual(1, (int) $wb->json('integrity_checks.status_balance_mismatch_count'));

        $codes = collect($wb->json('exceptions'))->pluck('code')->all();
        $this->assertContains('GL_VARIANCE_2010', $codes);
        $this->assertContains('GRN_COUNTER_OUT_OF_BOUNDS', $codes);
        $this->assertContains('BILL_MISSING_JE', $codes);
        $this->assertContains('BILL_STATUS_BALANCE_MISMATCH', $codes);
        $this->assertContains('BILL_OVERDUE', $codes);

        // Every exception provides a navigable source href
        foreach ($wb->json('exceptions') as $ex) {
            $this->assertNotEmpty($ex['href']);
        }
    }
}
