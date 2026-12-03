<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\CourierSettlement;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AccountingService;
use App\Services\Courier\CourierManager;
use App\Services\DocumentSequenceService;
use App\Services\OrderReturnService;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class Phase4FinancialLifecycleIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $customer;
    private Product $product;
    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
        ]);

        $cat = Category::firstOrCreate(
            ['slug' => 'phase42-test-cat'],
            ['name' => 'Phase 4.2 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $cat->id,
            'name' => 'Phase42 Hardware Unit ' . uniqid(),
            'slug' => 'p42-hw-' . uniqid(),
            'sku' => 'P42-' . strtoupper(uniqid()),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        foreach ([
            ['1010', 'Cash on Hand', 'asset'],
            ['1020', 'Main Business Bank Account', 'asset'],
            ['1030', 'Digital Wallets & MFS', 'asset'],
            ['1100', 'Accounts Receivable (A/R)', 'asset'],
            ['1120', 'Courier COD Clearing / In-Transit Cash', 'asset'],
            ['1200', 'Merchandise Inventory', 'asset'],
            ['2010', 'Accounts Payable (A/P)', 'liability'],
            ['2020', 'Customer Advances & Store Credit', 'liability'],
            ['2030', 'Sales Tax / VAT Payable', 'liability'],
            ['2040', 'Accrued Operational Liabilities', 'liability'],
            ['4010', 'Online Sales Revenue', 'revenue'],
            ['4020', 'POS & In-Store Sales Revenue', 'revenue'],
            ['4030', 'Shipping & Delivery Income', 'revenue'],
            ['4095', 'Sales Returns & Refunds', 'revenue'],
            ['5010', 'Cost of Goods Sold - Online', 'cogs'],
            ['5020', 'Cost of Goods Sold - POS', 'cogs'],
            ['6040', 'Courier & Logistics Expense', 'expense'],
            ['6090', 'General & Miscellaneous Expenses', 'expense'],
        ] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'is_system' => true, 'is_active' => true]
            );
        }

        $bankCoa = ChartOfAccount::where('account_code', '1020')->firstOrFail();
        $this->bankAccount = BankAccount::firstOrCreate(
            ['account_name' => 'Phase42 Test Bank'],
            ['account_type' => 'bank', 'chart_of_account_id' => $bankCoa->id, 'opening_balance' => 0.00, 'is_active' => true]
        );
    }

    private function createOrderWithInvoice(array $overrides = []): Order
    {
        $order = Order::create(array_merge([
            'user_id' => $this->customer->id,
            'order_number' => DocumentSequenceService::nextOrderNumber(),
            'order_source' => 'online',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000001',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 1000.00,
            'tax_amount' => 0.00,
            'shipping_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 1000.00,
            'cogs_amount' => 400.00,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ], $overrides));

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'unit_price' => (float) $order->subtotal,
            'quantity' => 1,
            'total_price' => (float) $order->subtotal,
        ]);

        app(SalesInvoiceService::class)->issueForOrder($order, $this->admin->id);

        return $order->fresh(['items', 'salesInvoice', 'payments']);
    }

    public function test_crit02_return_refund_enforces_collection_caps_creates_order_payment_and_syncs_invoice(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Uncollected COD order cannot be refunded for cash via return refund
        $unpaidCodOrder = $this->createOrderWithInvoice([
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        $unpaidReturn = app(OrderReturnService::class)->createReturn($unpaidCodOrder, [
            'return_type' => 'customer_return',
            'return_reason' => 'No payment was collected',
        ], $this->admin);

        $this->postJson("/api/admin/returns/{$unpaidReturn->id}/refund", [
            'refund_amount' => 200.00,
            'refund_method' => 'cash',
        ])->assertStatus(422);

        // 2. Collected order supports sequential partial refunds up to collected total and blocks excess
        $paidOrder = $this->createOrderWithInvoice([
            'payment_method' => 'cash',
            'order_status' => 'delivered',
        ]);
        AccountingService::postOrderSale($paidOrder);
        $paidOrder->recordPayment(1000.00, 'cash', 'full_payment', 'manual', 'TXN-P42-1', null, $this->admin->id);

        $ret1 = app(OrderReturnService::class)->createReturn($paidOrder, ['return_type' => 'customer_return'], $this->admin);
        $ret2 = app(OrderReturnService::class)->createReturn($paidOrder, ['return_type' => 'customer_return'], $this->admin);
        $ret3 = app(OrderReturnService::class)->createReturn($paidOrder, ['return_type' => 'customer_return'], $this->admin);

        // Partial refund #1 (400) with idempotency key
        $idem = 'p42-ret-1-' . uniqid();
        $res1 = $this->postJson("/api/admin/returns/{$ret1->id}/refund", [
            'refund_amount' => 400.00,
            'refund_method' => 'cash',
        ], ['X-Idempotency-Key' => $idem])->assertStatus(200);

        // Identical retry replays response without duplicate refund OrderPayment or JE
        $replay = $this->postJson("/api/admin/returns/{$ret1->id}/refund", [
            'refund_amount' => 400.00,
            'refund_method' => 'cash',
        ], ['X-Idempotency-Key' => $idem])->assertStatus(200);
        $this->assertEquals('true', $replay->headers->get('X-Idempotency-Replayed'));

        $this->assertEquals(1, OrderPayment::where('order_id', $paidOrder->id)->where('type', 'refund')->count());
        $this->assertEquals(1, JournalEntry::where('reference_type', 'OrderReturn')->where('reference_id', $ret1->id)->count());

        $paidOrder->refresh();
        $this->assertEquals(400.00, (float) $paidOrder->amount_refunded);
        $this->assertEquals('partially_refunded', $paidOrder->payment_status);
        $this->assertEquals('partially_refunded', $paidOrder->salesInvoice->fresh()->payment_status_snapshot);

        // Ret2 trying to refund 700 (exceeding remaining 600) must fail
        $this->postJson("/api/admin/returns/{$ret2->id}/refund", [
            'refund_amount' => 700.00,
            'refund_method' => 'bank_transfer',
        ])->assertStatus(422);

        // Ret2 refunding remaining 600 succeeds & marks refunded without mutating immutable invoice totals
        $this->postJson("/api/admin/returns/{$ret2->id}/refund", [
            'refund_amount' => 600.00,
            'refund_method' => 'bank_transfer',
        ])->assertStatus(200);

        $paidOrder->refresh();
        $invoice = $paidOrder->salesInvoice->fresh();
        $this->assertEquals(1000.00, (float) $paidOrder->amount_refunded);
        $this->assertEquals('refunded', $paidOrder->payment_status);
        $this->assertEquals('refunded', $invoice->payment_status_snapshot);
        $this->assertEquals(1000.00, (float) $invoice->total_amount);

        // Ret3 cannot refund anymore (already fully refunded)
        $this->postJson("/api/admin/returns/{$ret3->id}/refund", [
            'refund_amount' => 1.00,
            'refund_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_crit02_direct_refund_store_credit_single_restore_and_cancelled_order_guards(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Store credit refund must not restore applied credit multiple times on partial refunds
        StoreCreditAccount::create([
            'user_id' => $this->customer->id,
            'balance' => 100.00,
            'total_credited' => 400.00,
            'total_debited' => 300.00,
        ]);

        $order = $this->createOrderWithInvoice([
            'subtotal' => 1000.00,
            'store_credit_amount' => 300.00,
            'total_amount' => 700.00,
            'order_status' => 'delivered',
            'payment_method' => 'cash',
        ]);
        $order->recordPayment(700.00, 'cash', 'full_payment', 'manual', null, null, $this->admin->id);

        // Partial refund of 200 -> store credit NOT prematurely restored
        $this->postJson("/api/admin/orders/{$order->id}/refund", [
            'amount' => 200.00,
            'refund_method' => 'cash',
            'reason' => 'Partial damage compensation',
        ])->assertStatus(200);

        $this->assertEquals(100.00, (float) StoreCreditAccount::where('user_id', $this->customer->id)->first()->balance);

        // Final 500 refund completes monetary refund -> restores 300 store credit once
        $this->postJson("/api/admin/orders/{$order->id}/refund", [
            'amount' => 500.00,
            'refund_method' => 'cash',
            'reason' => 'Remaining refund',
        ])->assertStatus(200);

        $this->assertEquals(400.00, (float) StoreCreditAccount::where('user_id', $this->customer->id)->first()->balance);

        // Cancelled unpaid order cannot be refunded
        $cancelledUnpaid = $this->createOrderWithInvoice([
            'order_status' => 'cancelled',
            'payment_status' => 'pending',
        ]);
        $this->postJson("/api/admin/orders/{$cancelledUnpaid->id}/refund", [
            'amount' => 100.00,
            'refund_method' => 'cash',
            'reason' => 'Invalid attempt',
        ])->assertStatus(422);

        // Cancelled prepaid order can refund net collected amount without double-restocking
        $stockBefore = (int) $this->product->stock_quantity;
        $cancelledPaid = $this->createOrderWithInvoice([
            'order_status' => 'cancelled',
            'payment_method' => 'cash',
        ]);
        $cancelledPaid->recordPayment(500.00, 'cash', 'partial_payment', 'manual');

        $this->postJson("/api/admin/orders/{$cancelledPaid->id}/refund", [
            'amount' => 500.00,
            'refund_method' => 'store_credit',
            'restock' => true,
            'reason' => 'Refund prepaid cancelled order',
        ])->assertStatus(200);

        $this->assertEquals($stockBefore, (int) $this->product->fresh()->stock_quantity);
        $this->assertEquals(900.00, (float) StoreCreditAccount::where('user_id', $this->customer->id)->first()->balance);
    }

    public function test_crit03_courier_settlement_pathways_consolidate_on_1120_and_6040_and_prevent_duplicates(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $codOrder1 = $this->createOrderWithInvoice([
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
            'total_amount' => 1000.00,
            'subtotal' => 1000.00,
        ]);
        AccountingService::postOrderSale($codOrder1); // Debits 1120

        $codOrder2 = $this->createOrderWithInvoice([
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
            'total_amount' => 500.00,
            'subtotal' => 500.00,
        ]);
        AccountingService::postOrderSale($codOrder2); // Debits 1120

        $sh1 = Shipment::create([
            'order_id' => $codOrder1->id,
            'provider' => 'steadfast',
            'consignment_id' => 'CID-' . uniqid(),
            'tracking_code' => 'TRK-' . uniqid(),
            'status' => 'delivered',
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000001',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 1000.00,
            'settlement_status' => 'unsettled',
        ]);
        $sh2 = Shipment::create([
            'order_id' => $codOrder2->id,
            'provider' => 'steadfast',
            'consignment_id' => 'CID-' . uniqid(),
            'tracking_code' => 'TRK-' . uniqid(),
            'status' => 'delivered',
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000001',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 500.00,
            'settlement_status' => 'unsettled',
        ]);

        // Pathway A: Batch settlement on sh1 (1000 COD, 60 fee, actual payout 930 => variance 10)
        $createRes = $this->postJson('/api/admin/accounting/settlements', [
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 930.00,
            'items' => [[
                'consignment_id' => $sh1->consignment_id,
                'cod_collected' => 1000.00,
                'delivery_fee' => 60.00,
            ]],
        ])->assertStatus(201);

        $settlementId = (int) $createRes->json('data.id');
        $idemRec = 'rec-' . uniqid();
        $recRes = $this->postJson("/api/admin/accounting/settlements/{$settlementId}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 930.00,
        ], ['X-Idempotency-Key' => $idemRec])->assertStatus(200);

        // Retry reconcile must not duplicate JE
        $this->postJson("/api/admin/accounting/settlements/{$settlementId}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 930.00,
        ], ['X-Idempotency-Key' => $idemRec])->assertStatus(200);
        // Second call without idempotency key must reject 422 because already reconciled
        $this->postJson("/api/admin/accounting/settlements/{$settlementId}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
        ])->assertStatus(422);

        $jeId = (int) $recRes->json('data.journal_entry.id');
        $je = JournalEntry::with('lines.account')->findOrFail($jeId);
        $this->assertEquals(1000.00, round((float) $je->lines->sum('debit'), 2));
        $this->assertEquals(1000.00, round((float) $je->lines->sum('credit'), 2));

        // Verify clearing is 1120 (NOT 1100) and courier fee is 6040 (NOT 6080)
        $line1120 = $je->lines->first(fn ($l) => $l->account->account_code === '1120');
        $line6040 = $je->lines->first(fn ($l) => $l->account->account_code === '6040');
        $line6090 = $je->lines->first(fn ($l) => $l->account->account_code === '6090');
        $this->assertNotNull($line1120);
        $this->assertEquals(1000.00, (float) $line1120->credit);
        $this->assertNotNull($line6040);
        $this->assertEquals(60.00, (float) $line6040->debit);
        $this->assertNotNull($line6090);
        $this->assertEquals(10.00, (float) $line6090->debit);

        // Already settled sh1 cannot be included in another batch
        $this->postJson('/api/admin/accounting/settlements', [
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'items' => [[
                'consignment_id' => $sh1->consignment_id,
                'cod_collected' => 1000.00,
                'delivery_fee' => 60.00,
            ]],
        ])->assertStatus(422);

        // Pathway B (legacy reconciliation endpoint) also uses 1120 + 6040 and creates CourierSettlement
        $legacyRes = $this->postJson('/api/admin/accounting/reconciliation/courier-settlement', [
            'courier' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'reference_number' => 'SET-LEG-' . uniqid(),
            'items' => [[
                'consignment_id' => $sh2->consignment_id,
                'cod_amount' => 500.00,
                'courier_charge' => 40.00,
                'net_remitted' => 460.00,
            ]],
        ])->assertStatus(201);

        $legJeId = (int) $legacyRes->json('journal_entry.id');
        $legJe = JournalEntry::with('lines.account')->findOrFail($legJeId);
        $this->assertNotNull($legJe->lines->first(fn ($l) => $l->account->account_code === '1120' && (float) $l->credit === 500.00));
        $this->assertNotNull($legJe->lines->first(fn ($l) => $l->account->account_code === '6040' && (float) $l->debit === 40.00));
        $this->assertNull($legJe->lines->first(fn ($l) => $l->account->account_code === '6080'));
    }

    public function test_crit04_hard_deletion_blocked_on_posted_returns_and_expenses_with_cancel_reversal(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Refunded return cannot be deleted via API or Eloquent
        $order = $this->createOrderWithInvoice(['payment_method' => 'cash', 'order_status' => 'delivered']);
        $order->recordPayment(500.00, 'cash', 'partial_payment', 'manual');
        $ret = app(OrderReturnService::class)->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        app(OrderReturnService::class)->processRefund($ret, ['refund_amount' => 300.00, 'refund_method' => 'cash'], $this->admin);

        $this->deleteJson("/api/admin/returns/{$ret->id}")->assertStatus(422);
        $this->postJson('/api/admin/returns/bulk-delete', ['ids' => [$ret->id]])->assertStatus(422);
        $this->postJson("/api/admin/returns/{$ret->id}/cancel", ['reason' => 'Already refunded'])->assertStatus(422);

        $this->expectException(LogicException::class);
        $ret->fresh()->delete();
    }

    public function test_crit04_expense_deletion_blocked_after_posting_and_cancel_posts_balanced_reversal(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $expCat = ExpenseCategory::firstOrCreate(['code' => 'MKT'], ['name' => 'Marketing & Advertising', 'is_active' => true]);

        // Draft expense CAN be deleted
        $draftRes = $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $expCat->id,
            'title' => 'Draft Ad Spend',
            'amount' => 250.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'status' => 'draft',
        ])->assertStatus(201);
        $draftId = (int) $draftRes->json('expense.id');
        $this->assertEquals(0, JournalEntry::where('reference_type', 'Expense')->where('reference_id', $draftId)->count());
        $this->deleteJson("/api/admin/expenses/{$draftId}")->assertStatus(200);

        // Posted expense CANNOT be hard-deleted or amount-tampered, MUST be cancelled via reversal
        $postedRes = $this->postJson('/api/admin/expenses', [
            'expense_category_id' => $expCat->id,
            'title' => 'Posted Server Hosting',
            'amount' => 1200.00,
            'expense_date' => now()->toDateString(),
            'payment_method' => 'bank_transfer',
            'status' => 'recorded',
        ])->assertStatus(201);
        $expId = (int) $postedRes->json('expense.id');

        $this->deleteJson("/api/admin/expenses/{$expId}")->assertStatus(422);
        $this->postJson('/api/admin/expenses/bulk-delete', ['ids' => [$expId]])->assertStatus(422);
        $this->putJson("/api/admin/expenses/{$expId}", ['amount' => 999.00])->assertStatus(422);

        $this->postJson("/api/admin/expenses/{$expId}/cancel", ['reason' => 'Duplicate invoice entry'])->assertStatus(200);
        // Repeated cancellation rejected
        $this->postJson("/api/admin/expenses/{$expId}/cancel", ['reason' => 'Retry'])->assertStatus(422);

        $origJe = JournalEntry::where('reference_type', 'Expense')->where('reference_id', $expId)->firstOrFail();
        $this->assertTrue((bool) $origJe->is_reversed);
        $revJe = JournalEntry::findOrFail($origJe->reversal_entry_id);
        $this->assertEquals(1200.00, (float) $revJe->lines()->sum('debit'));
        $this->assertEquals(1200.00, (float) $revJe->lines()->sum('credit'));
    }

    public function test_high01_and_high02_je_idempotency_and_proportional_vat_2030_reversal(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Delivered order with 15% VAT (1000 + 150 VAT = 1150)
        $order = $this->createOrderWithInvoice([
            'subtotal' => 1000.00,
            'tax_amount' => 150.00,
            'total_amount' => 1150.00,
            'order_status' => 'delivered',
            'payment_method' => 'cash',
        ]);
        AccountingService::postOrderSale($order);
        $order->recordPayment(1150.00, 'cash', 'full_payment', 'manual');

        $vatCoaId = ChartOfAccount::where('account_code', '2030')->value('id');

        // 1st partial refund of 575 (50%) -> reverses 75 VAT (Dr 2030 = 75, Dr 4095 = 500)
        $this->postJson("/api/admin/orders/{$order->id}/refund", [
            'amount' => 575.00,
            'refund_method' => 'cash',
            'reason' => 'Half refund',
        ])->assertStatus(200);

        // 2nd partial refund of 575 (remaining 50%) -> reverses 75 VAT
        $this->postJson("/api/admin/orders/{$order->id}/refund", [
            'amount' => 575.00,
            'refund_method' => 'cash',
            'reason' => 'Remaining refund',
        ])->assertStatus(200);

        $vatDebits = (float) JournalEntryLine::where('chart_of_account_id', $vatCoaId)
            ->whereHas('journalEntry', fn ($q) => $q->where('reference_type', 'OrderRefund')->where('reference_id', $order->id))
            ->sum('debit');
        $this->assertEquals(150.00, round($vatDebits, 2));

        // Conflicting payload on same JE idempotency key throws
        $idem = 'CONFLICT-' . uniqid();
        AccountingService::postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Valid op',
            'reference_type' => 'Manual',
            'reference_id' => 10,
            'idempotency_key' => $idem,
        ], [
            ['account_code' => '1010', 'debit' => 100.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 100.00],
        ]);

        $this->expectException(InvalidArgumentException::class);
        AccountingService::postJournalEntry([
            'entry_date' => now()->toDateString(),
            'narration' => 'Different op reusing key',
            'reference_type' => 'Manual',
            'reference_id' => 11,
            'idempotency_key' => $idem,
        ], [
            ['account_code' => '1010', 'debit' => 250.00, 'credit' => 0.00],
            ['account_code' => '4010', 'debit' => 0.00, 'credit' => 250.00],
        ]);
    }

    public function test_high03_pos_and_courier_cod_record_single_order_payment_and_sync_session_and_invoice(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $register = PosRegister::create(['name' => 'Reg P42', 'code' => 'REG-' . uniqid(), 'status' => 'closed']);
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->admin->id,
            'opened_at' => now(),
            'opening_balance' => 1000.00,
            'expected_cash_balance' => 1000.00,
            'status' => 'open',
        ]);

        // 1. POS Checkout records OrderPayment without double-posting GL
        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => 1,
            ]],
        ])->assertStatus(201);

        $posOrderId = (int) $posRes->json('order.id');
        $posOrder = Order::with('payments', 'salesInvoice')->findOrFail($posOrderId);
        $this->assertCount(1, $posOrder->payments);
        $this->assertEquals('pos', $posOrder->payments->first()->provider);
        $this->assertEquals(1000.00, $posOrder->paid_amount);
        // Only Order Sale JE posted (no extra OPAY JE)
        $this->assertEquals(1, JournalEntry::where('reference_type', 'Order')->where('reference_id', $posOrderId)->count());
        $this->assertEquals(0, JournalEntry::where('reference_type', 'OrderPayment')->where('reference_id', $posOrder->payments->first()->id)->count());

        // Partial POS cash refund updates register cash_refunds_amount & expected cash
        $this->postJson("/api/admin/orders/{$posOrderId}/refund", [
            'amount' => 250.00,
            'refund_method' => 'cash',
            'reason' => 'POS cash partial refund',
        ])->assertStatus(200);

        $session->refresh();
        $this->assertEquals(1000.00, (float) $session->cash_sales_amount);
        $this->assertEquals(250.00, (float) $session->cash_refunds_amount);
        $this->assertEquals(1750.00, (float) $session->expected_cash_balance);

        // 2. Courier COD delivery sync records OrderPayment & syncs SalesInvoice without double collection
        $codOrder = $this->createOrderWithInvoice([
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'shipped',
            'total_amount' => 1000.00,
        ]);
        $shipment = Shipment::create([
            'order_id' => $codOrder->id,
            'provider' => 'steadfast',
            'consignment_id' => 'CID-SYNC-' . uniqid(),
            'tracking_code' => 'TRK-SYNC-' . uniqid(),
            'status' => 'in_transit',
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000001',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 1000.00,
        ]);

        app(CourierManager::class)->applyDeliveredCodCollection($codOrder->fresh(), $shipment, 1000.00);
        // Replay call must remain idempotent
        app(CourierManager::class)->applyDeliveredCodCollection($codOrder->fresh(), $shipment, 1000.00);

        $codOrder->refresh();
        $this->assertEquals(1, $codOrder->payments()->where('type', 'full_payment')->count());
        $this->assertEquals('paid', $codOrder->payment_status);
        $this->assertEquals('paid', $codOrder->salesInvoice->fresh()->payment_status_snapshot);

        // Manual recordPayment on already courier-collected order must be rejected (no overcollection!)
        $this->postJson("/api/admin/orders/{$codOrder->id}/payments", ['amount' => 100.00])->assertStatus(422);
    }

    public function test_rbac_and_supplier_payment_idempotency_and_reconciliation_parity(): void
    {
        $limitedStaff = User::factory()->create([
            'role' => 'staff',
            'permissions' => ['orders.view'],
            'status' => 'active',
        ]);
        Sanctum::actingAs($limitedStaff, ['admin:access']);

        $order = $this->createOrderWithInvoice(['payment_method' => 'cash', 'order_status' => 'delivered']);
        $this->postJson("/api/admin/orders/{$order->id}/refund", ['reason' => 'Unauthorized'])->assertStatus(403);
        $this->postJson('/api/admin/accounting/settlements', [
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'items' => [['cod_collected' => 100]],
        ])->assertStatus(403);

        Sanctum::actingAs($this->admin, ['admin:access']);

        // Supplier payment over-PO cap & JE idempotency
        $vendor = Vendor::create([
            'name' => 'Vendor P42',
            'company_name' => 'Vendor P42 Ltd',
            'vendor_code' => 'V42-' . uniqid(),
            'email' => 'v42-' . uniqid() . '@example.com',
            'phone' => '01700000099',
            'status' => 'active',
        ]);
        $poRes = $this->postJson('/api/admin/purchase-orders', [
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 400.00, 'quantity_ordered' => 2]],
        ])->assertStatus(201);
        $poId = (int) $poRes->json('purchase_order.id');
        $this->postJson("/api/admin/purchase-orders/{$poId}/approve")->assertStatus(200);
        $po = PurchaseOrder::with('items')->findOrFail($poId);

        $grnRes = $this->postJson('/api/admin/goods-receipts', [
            'purchase_order_id' => $poId,
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $po->items->first()->id, 'quantity_received' => 2]],
        ])->assertStatus(201);
        $grnItemId = (int) $grnRes->json('goods_receipt.items.0.id');

        $billRes = $this->postJson('/api/admin/supplier-invoices', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $poId,
            'vendor_invoice_number' => 'V42-INV-' . uniqid(),
            'bill_type' => 'grn_matched',
            'invoice_date' => now()->toDateString(),
            'auto_post' => true,
            'items' => [[
                'goods_receipt_item_id' => $grnItemId,
                'quantity' => 2,
                'unit_cost' => 400.00,
            ]],
        ])->assertStatus(201);
        $billId = (int) $billRes->json('supplier_invoice.id');

        // Paying > 800 fails
        $this->postJson('/api/admin/accounting/payables/payment', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $poId,
            'amount' => 900.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $billId, 'amount' => 900.00]],
        ])->assertStatus(422);

        $spIdem = 'sp42-' . uniqid();
        $spRes = $this->postJson('/api/admin/accounting/payables/payment', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $poId,
            'amount' => 800.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $billId, 'amount' => 800.00]],
        ], ['X-Idempotency-Key' => $spIdem])->assertStatus(201);

        $this->postJson('/api/admin/accounting/payables/payment', [
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $poId,
            'amount' => 800.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_invoice_id' => $billId, 'amount' => 800.00]],
        ], ['X-Idempotency-Key' => $spIdem])->assertStatus(201);

        $spId = (int) $spRes->json('payment.id');
        $this->assertEquals(1, JournalEntry::where('reference_type', 'SupplierPayment')->where('reference_id', $spId)->count());

        // Reconciliation status AP parity endpoint works cleanly
        $this->getJson('/api/admin/accounting/reconciliation/status')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_transaction_rollback_leaves_zero_partial_financial_mutations(): void
    {
        $order = $this->createOrderWithInvoice(['payment_method' => 'cash', 'order_status' => 'delivered']);
        $order->recordPayment(500.00, 'cash', 'partial_payment', 'manual');
        $ret = app(OrderReturnService::class)->createReturn($order, ['return_type' => 'customer_return'], $this->admin);

        $beforeRefundCount = OrderPayment::where('order_id', $order->id)->where('type', 'refund')->count();
        $beforeJeCount = JournalEntry::count();

        // Force an exception during JournalEntry creation inside processRefund()'s DB::transaction
        JournalEntry::creating(function () {
            throw new RuntimeException('Simulated ledger failure for rollback test');
        });

        try {
            try {
                app(OrderReturnService::class)->processRefund($ret, [
                    'refund_amount' => 250.00,
                    'refund_method' => 'cash',
                ], $this->admin);
                $this->fail('Expected RuntimeException was not thrown.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Simulated ledger failure', $e->getMessage());
            }
        } finally {
            JournalEntry::flushEventListeners();
            JournalEntry::boot();
        }

        $order->refresh();
        $ret->refresh();

        $this->assertEquals($beforeRefundCount, OrderPayment::where('order_id', $order->id)->where('type', 'refund')->count());
        $this->assertEquals($beforeJeCount, JournalEntry::count());
        $this->assertEquals(0.00, (float) ($order->amount_refunded ?? 0));
        $this->assertNotEquals('refunded', $ret->status);
    }
}
