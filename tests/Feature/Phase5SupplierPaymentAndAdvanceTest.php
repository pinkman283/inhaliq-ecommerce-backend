<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GlobalDocumentSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase5SupplierPaymentAndAdvanceTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;
    private User $acctClerk;
    private User $acctApprover;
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

        $this->acctClerk = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.create',
                'goods_receipts.manage',
                'supplier_invoices.view',
                'supplier_invoices.manage',
                'accounting.view',
                'accounting.manage',
            ],
        ]);

        $this->acctApprover = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => [
                'vendors.view',
                'purchase_orders.view',
                'purchase_orders.approve',
                'supplier_invoices.view',
                'supplier_invoices.manage',
                'accounting.view',
                'accounting.manage',
            ],
        ]);

        $this->viewOnly = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'vendors.view'],
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'stage53-cat'],
            ['name' => 'Stage 5.3 Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Stage 5.3 Product ' . Str::random(5),
            'slug' => 's53-prod-' . strtolower(Str::random(8)),
            'sku' => 'S53-' . strtoupper(Str::random(6)),
            'price' => 2000.00,
            'cost_price' => 1000.00,
            'stock_quantity' => 0,
            'is_active' => true,
        ]);

        $this->vendor = Vendor::create([
            'vendor_code' => 'V53-' . strtoupper(Str::random(5)),
            'name' => 'Stage 5.3 Primary Vendor',
            'company_name' => 'Dhaka Supply House Ltd',
            'phone' => '017' . rand(10000000, 99999999),
            'email' => 'v53a-' . strtolower(Str::random(6)) . '@example.com',
            'payment_terms' => 'net_30',
            'status' => 'active',
        ]);

        $this->otherVendor = Vendor::create([
            'vendor_code' => 'V53B-' . strtoupper(Str::random(5)),
            'name' => 'Secondary Supplier',
            'company_name' => 'Chittagong Imports Co',
            'phone' => '018' . rand(10000000, 99999999),
            'email' => 'v53b-' . strtolower(Str::random(6)) . '@example.com',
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

    private function createPoAndReceiveAndPostBill(Vendor $vendor, int $qty, float $unitCost, ?string $extInvNo = null): array
    {
        Sanctum::actingAs($this->acctClerk, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => $unitCost, 'quantity_ordered' => $qty]],
        ])->assertStatus(201);
        $po = $poRes->json('purchase_order');

        Sanctum::actingAs($this->acctApprover, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$po['id']}/approve")->assertStatus(200);

        Sanctum::actingAs($this->acctClerk, ['admin:access']);
        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_date' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $po['items'][0]['id'],
                'quantity_received' => $qty,
            ]],
        ])->assertStatus(201);
        $grn = $grnRes->json('goods_receipt');

        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $po['id'],
            'vendor_invoice_number' => $extInvNo ?: ('EXT-' . strtoupper(Str::random(6))),
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $grn['items'][0]['id'],
                'quantity' => $qty,
                'unit_cost' => $unitCost,
            ]],
        ])->assertStatus(201);

        return [
            'po' => $po,
            'grn' => $grn,
            'bill' => SupplierInvoice::findOrFail($billRes->json('supplier_invoice.id')),
        ];
    }

    public function test_partial_multi_bill_settlement_bank_sync_immutability_and_reversal(): void
    {
        $b1 = $this->createPoAndReceiveAndPostBill($this->vendor, 3, 1000.00)['bill']; // 3000
        $b2 = $this->createPoAndReceiveAndPostBill($this->vendor, 5, 1000.00)['bill']; // 5000

        $initialBank = (float) $this->bankAccount->fresh()->current_balance;
        Sanctum::actingAs($this->acctClerk, ['admin:access']);

        // 1. Partial payment of 1000 on BILL-1
        $partRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 1000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'WIRE-PART-01',
            'allocations' => [['supplier_invoice_id' => $b1->id, 'amount' => 1000.00]],
        ], ['X-Idempotency-Key' => 's53-part-' . uniqid()])->assertStatus(201);

        $partPay = SupplierPayment::findOrFail($partRes->json('supplier_payment.id'));
        $this->assertStringStartsWith('SPAY-', $partPay->payment_number);
        $this->assertEquals('posted', $partPay->status);
        $this->assertEquals(1000.00, $partPay->applied_amount);

        $b1->refresh();
        $this->assertEquals('partially_paid', $b1->status);
        $this->assertEquals(1000.00, $b1->paid_amount);
        $this->assertEquals(2000.00, $b1->due_amount);

        // Journal entry balanced Dr 2010 AP / Cr 1020 Bank
        $je = JournalEntry::with('lines.account')->findOrFail($partPay->journal_entry_id);
        $this->assertEquals(1000.00, (float) $je->lines->firstWhere('account.account_code', '2010')->debit);
        $this->assertEquals(1000.00, (float) $je->lines->firstWhere('account.account_code', '1020')->credit);
        $this->assertEquals(round($initialBank - 1000.00, 2), (float) $this->bankAccount->fresh()->current_balance);

        // 2. Multi-bill settlement of 7000 (2000 remainder of b1 + 5000 full b2)
        $multiRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 7000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'WIRE-MULTI-02',
            'allocations' => [
                ['supplier_invoice_id' => $b1->id, 'amount' => 2000.00],
                ['supplier_invoice_id' => $b2->id, 'amount' => 5000.00],
            ],
        ], ['X-Idempotency-Key' => 's53-multi-' . uniqid()])->assertStatus(201);

        $multiPay = SupplierPayment::with('allocations')->findOrFail($multiRes->json('supplier_payment.id'));
        $this->assertCount(2, $multiPay->allocations);
        $b1->refresh();
        $b2->refresh();
        $this->assertEquals('paid', $b1->status);
        $this->assertEquals('paid', $b2->status);
        $this->assertEquals(0.00, $b1->due_amount);
        $this->assertEquals(0.00, $b2->due_amount);
        $this->assertEquals(round($initialBank - 8000.00, 2), (float) $this->bankAccount->fresh()->current_balance);

        // Reconcile AP 2010 = 0.00
        $recRes = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEquals(0.00, (float) $recRes->json('channels.accounts_payable.difference'));
        $this->assertTrue((bool) $recRes->json('channels.accounts_payable.is_synced'));

        // Immutability check on posted payment & allocation
        $this->expectException(LogicException::class);
        $multiPay->update(['amount' => 9999.00]);
    }

    public function test_reversal_of_multi_bill_settlement_restores_bills_and_bank_cleanly(): void
    {
        $b1 = $this->createPoAndReceiveAndPostBill($this->vendor, 3, 1000.00)['bill']; // 3000
        $b2 = $this->createPoAndReceiveAndPostBill($this->vendor, 5, 1000.00)['bill']; // 5000

        $initialBank = (float) $this->bankAccount->fresh()->current_balance;
        Sanctum::actingAs($this->acctClerk, ['admin:access']);

        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 1000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $b1->id, 'amount' => 1000.00]],
        ])->assertStatus(201);

        $multiRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 7000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'CHQ-REV-101',
            'allocations' => [
                ['supplier_invoice_id' => $b1->id, 'amount' => 2000.00],
                ['supplier_invoice_id' => $b2->id, 'amount' => 5000.00],
            ],
        ])->assertStatus(201);
        $multiPayId = (int) $multiRes->json('supplier_payment.id');

        // Unallocating cash_settlement line directly must be rejected 422
        $allocId = (int) $multiRes->json('supplier_payment.allocations.0.id');
        $this->postJson("/api/admin/supplier-payment-allocations/{$allocId}/reverse", [
            'reason' => 'Try direct detach',
        ])->assertStatus(422);

        // Reverse whole multi-bill settlement
        $this->postJson("/api/admin/supplier-payments/{$multiPayId}/reverse", [
            'reason' => 'Cheque dishonored by bank',
        ])->assertStatus(200);

        $reversedPay = SupplierPayment::with('allocations')->findOrFail($multiPayId);
        $this->assertEquals('reversed', $reversedPay->status);
        $this->assertNotNull($reversedPay->reversal_journal_entry_id);
        $this->assertNull($reversedPay->active_reference_key);

        $b1->refresh();
        $b2->refresh();
        $this->assertEquals('partially_paid', $b1->status);
        $this->assertEquals(1000.00, $b1->paid_amount);
        $this->assertEquals(2000.00, $b1->due_amount);

        // b2 goes cleanly from paid -> posted with 0 paid!
        $this->assertEquals('posted', $b2->status);
        $this->assertEquals(0.00, $b2->paid_amount);
        $this->assertEquals(5000.00, $b2->due_amount);

        $this->assertEquals(round($initialBank - 1000.00, 2), (float) $this->bankAccount->fresh()->current_balance);
    }

    public function test_supplier_advance_1150_pre_grn_po_cap_multi_bill_application_unallocation_and_reversal(): void
    {
        Sanctum::actingAs($this->acctClerk, ['admin:access']);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $this->vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 1000.00, 'quantity_ordered' => 5]],
        ])->assertStatus(201);
        $po = $poRes->json('purchase_order'); // total 5000

        // Advance on draft PO must fail 422
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'purchase_order_id' => $po['id'],
            'amount' => 1000.00,
            'payment_method' => 'bkash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(422);

        Sanctum::actingAs($this->acctApprover, ['admin:access']);
        $this->postJson("/api/admin/purchase-orders/{$po['id']}/approve")->assertStatus(200);

        Sanctum::actingAs($this->acctClerk, ['admin:access']);
        // Exceeding PO total (5500 > 5000) fails 422
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'purchase_order_id' => $po['id'],
            'amount' => 5500.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
        ])->assertStatus(422);

        // Valid advance 3000 (debits 1150, NEVER 2010 AP!)
        $advRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'purchase_order_id' => $po['id'],
            'amount' => 3000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'ADV-DEP-01',
        ])->assertStatus(201);

        $adv = SupplierPayment::findOrFail($advRes->json('supplier_payment.id'));
        $this->assertStringStartsWith('SADV-', $adv->payment_number);
        $this->assertEquals(3000.00, $adv->unapplied_amount);

        $advJe = JournalEntry::with('lines.account')->findOrFail($adv->journal_entry_id);
        $this->assertEquals(3000.00, (float) $advJe->lines->firstWhere('account.account_code', '1150')->debit);
        $this->assertNull($advJe->lines->firstWhere('account.account_code', '2010'));

        // Cumulative advance cap: 3000 + 2500 > 5000 fails 422
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'purchase_order_id' => $po['id'],
            'amount' => 2500.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(422);

        // Receive 5 units in 2 batches and create BILL-1 (2000) & BILL-2 (3000)
        $grn1 = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity_received' => 2]],
        ])->assertStatus(201)->json('goods_receipt');

        $grn2 = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $po['id'],
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'quantity_received' => 3]],
        ])->assertStatus(201)->json('goods_receipt');

        $b1Id = (int) $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $po['id'],
            'vendor_invoice_number' => 'EXT-ADV-B1',
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [['goods_receipt_item_id' => $grn1['items'][0]['id'], 'quantity' => 2, 'unit_cost' => 1000.00]],
        ])->assertStatus(201)->json('supplier_invoice.id');

        $b2Id = (int) $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $po['id'],
            'vendor_invoice_number' => 'EXT-ADV-B2',
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [['goods_receipt_item_id' => $grn2['items'][0]['id'], 'quantity' => 3, 'unit_cost' => 1000.00]],
        ])->assertStatus(201)->json('supplier_invoice.id');

        // Apply 2500 across b1 (2000) and b2 (500)
        $applyRes = $this->postJson("/api/admin/supplier-payments/{$adv->id}/apply-advance", [
            'allocation_date' => now()->toDateString(),
            'allocations' => [
                ['supplier_invoice_id' => $b1Id, 'amount' => 2000.00],
                ['supplier_invoice_id' => $b2Id, 'amount' => 500.00],
            ],
        ])->assertStatus(200);

        $adv->refresh();
        $this->assertEquals(2500.00, $adv->applied_amount);
        $this->assertEquals(500.00, $adv->unapplied_amount);

        $b1 = SupplierInvoice::findOrFail($b1Id);
        $b2 = SupplierInvoice::findOrFail($b2Id);
        $this->assertEquals('paid', $b1->status);
        $this->assertEquals('partially_paid', $b2->status);
        $this->assertEquals(2500.00, $b2->due_amount);

        // Reversing advance while active allocations exist must be blocked 422
        $this->postJson("/api/admin/supplier-payments/{$adv->id}/reverse", [
            'reason' => 'Should fail until allocations reversed',
        ])->assertStatus(422);

        // Safely unallocate the 500 allocation from BILL-2
        $allocB2Id = collect($applyRes->json('allocations'))->firstWhere('supplier_invoice_id', $b2Id)['id'];
        $this->postJson("/api/admin/supplier-payment-allocations/{$allocB2Id}/reverse", [
            'reason' => 'Re-allocating to another bill',
        ])->assertStatus(200);

        $adv->refresh();
        $b2->refresh();
        $this->assertEquals(2000.00, $adv->applied_amount);
        $this->assertEquals(1000.00, $adv->unapplied_amount);
        $this->assertEquals('posted', $b2->status);
        $this->assertEquals(3000.00, $b2->due_amount);
    }

    public function test_approval_sod_cancel_cross_vendor_duplicate_ref_period_lock_and_rbac(): void
    {
        $bill = $this->createPoAndReceiveAndPostBill($this->vendor, 5, 1000.00)['bill']; // 5000
        $otherBill = $this->createPoAndReceiveAndPostBill($this->otherVendor, 2, 1000.00)['bill'];

        // View-only staff blocked 403
        Sanctum::actingAs($this->viewOnly, ['admin:access']);
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'amount' => 500.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(403);

        Sanctum::actingAs($this->acctClerk, ['admin:access']);

        // Unallocated legacy / missing type rejected 422
        $this->postJson('/api/admin/accounting/payables/payment', [
            'vendor_id' => $this->vendor->id,
            'amount' => 500.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(422);

        // Cross-vendor allocation rejected 422
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 1000.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $otherBill->id, 'amount' => 1000.00]],
        ])->assertStatus(422);

        // Approval threshold test (threshold = 4000)
        Setting::set('p2p_payment_approval_threshold', 4000.00, 'number', 'p2p');

        $pendingRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 4500.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'UNIQUE-REF-99',
            'allocations' => [['supplier_invoice_id' => $bill->id, 'amount' => 4500.00]],
        ])->assertStatus(201);
        $pendingId = (int) $pendingRes->json('supplier_payment.id');
        $this->assertEquals('pending_approval', $pendingRes->json('supplier_payment.status'));

        // Duplicate normalized external reference for same vendor rejected 422
        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'amount' => 500.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'reference_number' => ' unique-ref-99 ',
        ])->assertStatus(422);

        // Creator cannot self-approve (SoD) and cannot post unapproved payment
        $this->postJson("/api/admin/supplier-payments/{$pendingId}/approve")->assertStatus(422);
        $this->postJson("/api/admin/supplier-payments/{$pendingId}/post")->assertStatus(422);

        // Cancel draft/pending releases reference key cleanly
        $this->postJson("/api/admin/supplier-payments/{$pendingId}/cancel", [
            'reason' => 'Incorrect cheque date',
        ])->assertStatus(200);

        // Now reference can be reused by approver -> draft/post or create below threshold
        Setting::set('p2p_payment_approval_threshold', 0, 'number', 'p2p');

        // Another pending payment approved by different user succeeds cleanly
        $pending2Id = (int) $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 4500.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'UNIQUE-REF-99',
            'submit_for_approval' => true,
            'auto_post' => false,
            'allocations' => [['supplier_invoice_id' => $bill->id, 'amount' => 4500.00]],
        ])->assertStatus(201)->json('supplier_payment.id');

        Sanctum::actingAs($this->acctApprover, ['admin:access']);
        $this->postJson("/api/admin/supplier-payments/{$pending2Id}/approve", ['auto_post' => true])
            ->assertStatus(200)
            ->assertJsonPath('supplier_payment.status', 'posted');

        // PeriodLockGuard blocks payment on closed period
        $lockDate = now()->subMonths(2)->startOfMonth()->addDays(5)->toDateString();
        $existingPeriod = AccountingPeriod::where('start_date', '<=', $lockDate)->where('end_date', '>=', $lockDate)->first();
        if ($existingPeriod) {
            $existingPeriod->update(['status' => 'closed']);
        } else {
            $fy = FiscalYear::firstOrCreate(
                ['name' => 'FY-S53-LOCK'],
                [
                    'start_date' => now()->subMonths(6)->startOfMonth()->toDateString(),
                    'end_date' => now()->addMonths(6)->endOfMonth()->toDateString(),
                    'status' => 'open',
                ]
            );
            AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 98,
                'period_name' => 'Closed Prior Period',
                'start_date' => now()->subMonths(2)->startOfMonth()->toDateString(),
                'end_date' => now()->subMonths(2)->endOfMonth()->toDateString(),
                'status' => 'closed',
            ]);
        }

        $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 500.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => $lockDate,
            'allocations' => [['supplier_invoice_id' => $bill->id, 'amount' => 500.00]],
        ])->assertStatus(422);
    }

    public function test_vendor_statement_payables_reconciliation_and_global_search_traceability(): void
    {
        $b1 = $this->createPoAndReceiveAndPostBill($this->vendor, 4, 1000.00, 'VND-STMT-001')['bill']; // 4000

        Sanctum::actingAs($this->acctClerk, ['admin:access']);
        $advRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'advance',
            'amount' => 1500.00,
            'payment_method' => 'bkash',
            'payment_date' => now()->toDateString(),
            'reference_number' => 'BK-ADV-55',
        ])->assertStatus(201);
        $advId = (int) $advRes->json('supplier_payment.id');
        $advNum = $advRes->json('supplier_payment.payment_number');

        $applyRes = $this->postJson("/api/admin/supplier-payments/{$advId}/apply-advance", [
            'allocation_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $b1->id, 'amount' => 1000.00]],
        ])->assertStatus(200);
        $allocNum = $applyRes->json('allocations.0.allocation_number');

        $spayRes = $this->postJson('/api/admin/supplier-payments', [
            'vendor_id' => $this->vendor->id,
            'payment_type' => 'bill_settlement',
            'amount' => 2000.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bankAccount->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'BNK-SPAY-77',
            'allocations' => [['supplier_invoice_id' => $b1->id, 'amount' => 2000.00]],
        ])->assertStatus(201);
        $spayNum = $spayRes->json('supplier_payment.payment_number');

        // Vendor statement check: Billed 4000 - AdvApply 1000 - Cash 2000 = 1000 AP due; Unapplied Adv = 500; Net Position = 500
        $stmt = $this->getJson("/api/admin/vendors/{$this->vendor->id}/statement")->assertStatus(200);
        $this->assertEquals(4000.00, (float) $stmt->json('summary.total_billed'));
        $this->assertEquals(3000.00, (float) $stmt->json('summary.total_paid_to_bills'));
        $this->assertEquals(1000.00, (float) $stmt->json('summary.open_ap_due'));
        $this->assertEquals(500.00, (float) $stmt->json('summary.unapplied_advances'));
        $this->assertEquals(500.00, (float) $stmt->json('summary.net_supplier_position'));
        $this->assertTrue((bool) $stmt->json('summary.gl_reconciled'));

        // Payables + Reconciliation endpoints agree to 0.00
        $payables = $this->getJson('/api/admin/accounting/payables')->assertStatus(200);
        $this->assertEquals(1000.00, (float) $payables->json('summary.total_due'));
        $this->assertEquals(500.00, (float) $payables->json('summary.unapplied_advances'));
        $this->assertEquals(0.00, (float) $payables->json('summary.ap_variance'));

        $recon = $this->getJson('/api/admin/accounting/reconciliation/status')->assertStatus(200);
        $this->assertEquals(0.00, (float) $recon->json('channels.accounts_payable.difference'));
        $this->assertEquals(0.00, (float) $recon->json('channels.goods_received_not_invoiced.difference'));
        $this->assertEquals(0.00, (float) $recon->json('channels.supplier_advances.difference'));

        // Global Search traceability
        $searchSvc = app(GlobalDocumentSearchService::class);
        $spaySearch = $searchSvc->search($this->acctClerk, ['q' => $spayNum]);
        $this->assertStringContainsString('/admin/accounting/payables?tab=vouchers&search=', $spaySearch['results'][0]['destination_url']);

        $advSearch = $searchSvc->search($this->acctClerk, ['q' => $advNum]);
        $this->assertStringContainsString('/admin/accounting/payables?tab=advances&search=', $advSearch['results'][0]['destination_url']);

        $allocSearch = $searchSvc->search($this->acctClerk, ['q' => $allocNum]);
        $this->assertNotEmpty($allocSearch['results']);

        $this->assertGreaterThan(0, AuditLog::where('entity_type', 'SupplierPayment')->count());
    }

    public function test_concurrent_parallel_worker_payment_and_advance_races_prevent_overpayment(): void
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
        $vendorId = null;
        $billId = null;
        $advBillId = null;
        $advId = null;

        try {
            $pdo->prepare("INSERT INTO vendors (vendor_code, name, company_name, phone, payment_terms, status, created_at, updated_at) VALUES (?, 'Pay Race', ?, '01900008899', 'net_30', 'active', NOW(), NOW())")
                ->execute(["VND-PR-{$tag}", "Pay Race {$tag}"]);
            $vendorId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO supplier_invoices (invoice_number, vendor_id, vendor_invoice_number, active_duplicate_key, bill_type, status, match_status, invoice_date, due_date, subtotal, total_amount, paid_amount, credited_amount, created_by_user_id, posted_by_user_id, posted_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'direct_service', 'posted', 'matched', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 5000, 5000, 0, 0, ?, ?, NOW(), NOW(), NOW())")
                ->execute(["BILL-PR1-{$tag}", $vendorId, "EXT-PR1-{$tag}", "{$vendorId}:EXT-PR1-{$tag}", $adminId, $adminId]);
            $billId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO supplier_invoices (invoice_number, vendor_id, vendor_invoice_number, active_duplicate_key, bill_type, status, match_status, invoice_date, due_date, subtotal, total_amount, paid_amount, credited_amount, created_by_user_id, posted_by_user_id, posted_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'direct_service', 'posted', 'matched', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), 6000, 6000, 0, 0, ?, ?, NOW(), NOW(), NOW())")
                ->execute(["BILL-PR2-{$tag}", $vendorId, "EXT-PR2-{$tag}", "{$vendorId}:EXT-PR2-{$tag}", $adminId, $adminId]);
            $advBillId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO supplier_payments (payment_number, payment_type, status, vendor_id, amount, applied_amount, refunded_amount, payment_method, payment_date, created_by_user_id, posted_by_user_id, posted_at, created_at, updated_at) VALUES (?, 'advance', 'posted', ?, 3000, 0, 0, 'bank_transfer', CURDATE(), ?, ?, NOW(), NOW(), NOW())")
                ->execute(["SADV-PR-{$tag}", $vendorId, $adminId, $adminId]);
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

            // Race A: two workers simultaneously attempt to pay full 5000 on same BILL
            $payScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminSupplierPaymentController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/supplier-payments', 'POST', ['vendor_id' => %d, 'payment_type' => 'bill_settlement', 'amount' => 5000.00, 'payment_method' => 'bank_transfer', 'payment_date' => date('Y-m-d'), 'allocations' => [['supplier_invoice_id' => %d, 'amount' => 5000.00]]]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->store(\$req); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $adminId,
                $vendorId,
                $billId
            );
            $payStatuses = $runRace($payScript);
            $this->assertSame([201, 422], $payStatuses, 'Only one parallel worker may settle full 5000 bill.');
            $this->assertEquals(5000.00, (float) $pdo->query("SELECT paid_amount FROM supplier_invoices WHERE id = {$billId}")->fetchColumn());

            // Race B: two workers simultaneously apply full 3000 advance SADV to BILL-PR2
            $advScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminSupplierPaymentController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/supplier-payments/%d/apply-advance', 'POST', ['allocation_date' => date('Y-m-d'), 'allocations' => [['supplier_invoice_id' => %d, 'amount' => 3000.00]]]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->applyAdvance(\$req, %d); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $adminId,
                $advId,
                $advBillId,
                $advId
            );
            $advStatuses = $runRace($advScript);
            $this->assertSame([200, 422], $advStatuses, 'Only one parallel worker may apply 3000 unapplied advance.');
            $this->assertEquals(3000.00, (float) $pdo->query("SELECT applied_amount FROM supplier_payments WHERE id = {$advId}")->fetchColumn());
        } finally {
            if ($vendorId) {
                $allocJeIds = $pdo->query("SELECT journal_entry_id FROM supplier_payment_allocations WHERE vendor_id = {$vendorId} AND journal_entry_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
                $payJeIds = $pdo->query("SELECT journal_entry_id FROM supplier_payments WHERE vendor_id = {$vendorId} AND journal_entry_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);
                $jeIds = array_values(array_unique(array_filter(array_merge($allocJeIds, $payJeIds))));

                $pdo->exec("DELETE FROM supplier_payment_allocations WHERE vendor_id = {$vendorId}");
                $pdo->exec("DELETE FROM supplier_payments WHERE vendor_id = {$vendorId}");
                $pdo->exec("DELETE FROM supplier_invoices WHERE vendor_id = {$vendorId}");
                foreach ($jeIds as $jeId) {
                    $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id = " . (int) $jeId);
                    $pdo->exec("DELETE FROM journal_entries WHERE id = " . (int) $jeId);
                }
                $pdo->exec("DELETE FROM vendors WHERE id = {$vendorId}");
            }
        }
    }
}
