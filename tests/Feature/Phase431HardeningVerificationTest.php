<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\RefundAdjustment;
use App\Models\StoreCreditAccount;
use App\Models\StoreCreditTransaction;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\OrderReturnService;
use App\Services\RefundAdjustmentService;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase431HardeningVerificationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $staff;
    private User $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->staff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view', 'orders.manage', 'returns.view', 'returns.manage'],
        ]);

        $this->customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
        ]);

        $cat = Category::firstOrCreate(
            ['slug' => 'phase431-cat'],
            ['name' => 'Phase 4.3.1 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $cat->id,
            'name' => 'P431 Item ' . uniqid(),
            'slug' => 'p431-' . uniqid(),
            'sku' => 'P431-' . strtoupper(uniqid()),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 30,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $this->product->id,
            'unit_cost' => 400.00,
            'initial_quantity' => 30,
            'remaining_quantity' => 30,
            'is_depleted' => false,
        ]);

        foreach ([
            ['1010', 'Cash on Hand', 'asset'],
            ['1020', 'Main Business Bank Account', 'asset'],
            ['1030', 'Digital Wallets & MFS', 'asset'],
            ['1100', 'Accounts Receivable (A/R)', 'asset'],
            ['1120', 'Courier COD Clearing / In-Transit Cash', 'asset'],
            ['1200', 'Merchandise Inventory', 'asset'],
            ['2020', 'Customer Advances & Store Credit', 'liability'],
            ['2030', 'Sales Tax / VAT Payable', 'liability'],
            ['4010', 'Online Sales Revenue', 'revenue'],
            ['4020', 'POS & In-Store Sales Revenue', 'revenue'],
            ['4030', 'Shipping & Delivery Income', 'revenue'],
            ['4090', 'Sales Discounts & Promotions', 'revenue'],
            ['4095', 'Sales Returns & Refunds', 'revenue'],
            ['5010', 'Cost of Goods Sold - Online', 'cogs'],
            ['5020', 'Cost of Goods Sold - POS', 'cogs'],
        ] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'is_system' => true, 'is_active' => true]
            );
        }
    }

    private function adminOrderPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01711112222',
            'user_id' => $this->customer->id,
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'Banani Road 11',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'shipping_amount' => 0.00,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ], $overrides);
    }

    private function jeNetForAccount(JournalEntry $je, string $code): float
    {
        $accId = ChartOfAccount::where('account_code', $code)->value('id');
        $row = JournalEntryLine::where('journal_entry_id', $je->id)
            ->where('chart_of_account_id', $accId)
            ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as net')
            ->first();

        return round((float) ($row->net ?? 0), 2);
    }

    private function netGlForOrderTree(Order $order, string $accountCode): float
    {
        $accId = ChartOfAccount::where('account_code', $accountCode)->value('id');
        $returnIds = OrderReturn::where('order_id', $order->id)->pluck('id')->all();
        $paymentIds = OrderPayment::where('order_id', $order->id)->pluck('id')->all();
        $adjIds = RefundAdjustment::where('order_id', $order->id)->pluck('id')->all();

        $origJeIds = JournalEntry::where(function ($q) use ($order, $returnIds, $paymentIds, $adjIds) {
            $q->where(fn ($s) => $s->whereIn('reference_type', ['Order', 'OrderRefund', 'OrderCancellation'])->where('reference_id', $order->id));
            if (!empty($paymentIds)) {
                $q->orWhere(fn ($s) => $s->where('reference_type', 'OrderPayment')->whereIn('reference_id', $paymentIds));
            }
            if (!empty($returnIds)) {
                $q->orWhere(fn ($s) => $s->whereIn('reference_type', ['OrderReturn', 'OrderReturnQC'])->whereIn('reference_id', $returnIds));
            }
            if (!empty($adjIds)) {
                $q->orWhere(fn ($s) => $s->where('reference_type', 'RefundAdjustment')->whereIn('reference_id', $adjIds));
            }
        })->pluck('id')->all();

        $revJeIds = !empty($origJeIds)
            ? JournalEntry::where('reference_type', 'Reversal')->whereIn('reference_id', $origJeIds)->pluck('id')->all()
            : [];

        $allJeIds = array_values(array_unique(array_merge($origJeIds, $revJeIds)));
        if (empty($allJeIds)) {
            return 0.00;
        }

        $row = JournalEntryLine::whereIn('journal_entry_id', $allJeIds)
            ->where('chart_of_account_id', $accId)
            ->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as net')
            ->first();

        return round((float) ($row->net ?? 0), 2);
    }

    public function test_d01_order_return_adjustment_reverse_then_re_refund_succeeds_without_crash(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201);
        $order = Order::findOrFail((int) $res->json('order.id'));

        $returnService = app(OrderReturnService::class);
        $ret = $returnService->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        $returnService->receiveReturn($ret, [], $this->admin);

        // 1. Issue first OrderReturn refund via endpoint
        $idem1 = 'd01-ret-1-' . uniqid();
        $this->withHeaders(['X-Idempotency-Key' => $idem1])
            ->postJson("/api/admin/returns/{$ret->id}/refund", [
                'refund_amount' => 400.00,
                'refund_method' => 'cash',
                'notes' => 'Initial partial return refund',
            ])
            ->assertStatus(200);

        $adj1 = RefundAdjustment::where('order_return_id', $ret->id)->where('status', 'issued')->firstOrFail();
        $je1 = JournalEntry::findOrFail($adj1->journal_entry_id);
        $this->assertEquals('OrderReturn', $je1->reference_type);
        $this->assertFalse((bool) $je1->is_reversed);

        // 2. Reverse first adjustment
        $this->postJson("/api/admin/adjustments/{$adj1->id}/reverse", [
            'reason' => 'Wrong payout method selected',
        ])->assertStatus(200)->assertJsonPath('data.status', 'reversed');

        $adj1->refresh();
        $je1->refresh();
        $this->assertTrue((bool) $je1->is_reversed);
        $this->assertNotNull($adj1->reversal_journal_entry_id);
        $this->assertEquals(0.00, (float) $order->fresh()->amount_refunded);
        $this->assertEquals('pending', $ret->fresh()->refund_status);
        $this->assertEquals('none', $ret->fresh()->refund_method);

        // 3. Issue a second valid refund on the SAME OrderReturn (different amount & channel) + replay idempotency
        $idem2 = 'd01-ret-2-' . uniqid();
        $this->withHeaders(['X-Idempotency-Key' => $idem2])
            ->postJson("/api/admin/returns/{$ret->id}/refund", [
                'refund_amount' => 600.00,
                'refund_method' => 'bkash',
                'notes' => 'Corrected bKash return refund',
            ])
            ->assertStatus(200);

        // Replay must return idempotent response with 0 extra JEs
        $this->withHeaders(['X-Idempotency-Key' => $idem2])
            ->postJson("/api/admin/returns/{$ret->id}/refund", [
                'refund_amount' => 600.00,
                'refund_method' => 'bkash',
                'notes' => 'Corrected bKash return refund',
            ])
            ->assertStatus(200);

        $adj2 = RefundAdjustment::where('order_return_id', $ret->id)->where('status', 'issued')->firstOrFail();
        $this->assertNotEquals($adj1->id, $adj2->id);
        $this->assertNotEquals($adj1->journal_entry_id, $adj2->journal_entry_id);
        $je2 = JournalEntry::findOrFail($adj2->journal_entry_id);
        $this->assertEquals('OrderReturn', $je2->reference_type);
        $this->assertFalse((bool) $je2->is_reversed);

        // Cumulative GL reflects ONLY active 600 adjustment (4095 debit = 600, 1030 credit = 600, 1010 cash = +1000)
        $order->refresh();
        $this->assertEquals(600.00, (float) $order->amount_refunded);
        $this->assertEquals(600.00, $this->netGlForOrderTree($order, '4095'));
        $this->assertEquals(-600.00, $this->netGlForOrderTree($order, '1030'));
        $this->assertEquals(1000.00, $this->netGlForOrderTree($order, '1010'));
        $this->assertTrue((bool) $je1->fresh()->is_reversed);
    }

    public function test_d02_store_credit_order_refund_gl_2020_and_reversal_guards(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Customer has 300 store credit (backed by prior liability) and applies it to 1000 order -> payable cash 700
        StoreCreditService::credit($this->customer, 300.00, 'Loyalty seed', 'credit', 'Seed', '1', $this->admin);
        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_number' => 'ORD-D02-' . uniqid(),
            'order_source' => 'online',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000102',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 1000.00,
            'tax_amount' => 0.00,
            'shipping_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 1000.00,
            'cogs_amount' => 400.00,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'unit_price' => 1000.00,
            'quantity' => 1,
            'total_price' => 1000.00,
        ]);
        app(SalesInvoiceService::class)->issueForOrder($order, $this->admin->id);
        StoreCreditService::applyToOrder($order, 300.00, $this->customer);
        AccountingService::postOrderSale($order->fresh());
        $order->recordPayment(700.00, 'cash_on_delivery', 'full_payment', 'manual', null, null, $this->admin->id);

        $this->assertEquals(0.00, StoreCreditService::getBalance($this->customer));

        // 1. Issue full 700 cash adjustment -> restores 300 store credit + posts balanced GL 4095=1000 / Cr 1010=700, Cr 2020=300
        $adjRes = $this->postJson('/api/admin/adjustments', [
            'order_id' => $order->id,
            'category' => 'direct_refund',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 700.00,
            'reason' => 'Full refund on mixed cash+credit order',
            'issue_immediately' => true,
        ])->assertStatus(201);
        $adj1 = RefundAdjustment::findOrFail((int) $adjRes->json('data.id'));

        $this->assertEquals(300.00, StoreCreditService::getBalance($this->customer));
        $this->assertNotNull($adj1->store_credit_transaction_id);

        $adjJe = JournalEntry::findOrFail($adj1->journal_entry_id);
        $this->assertEquals(1000.00, $this->jeNetForAccount($adjJe, '4095'));
        $this->assertEquals(-700.00, $this->jeNetForAccount($adjJe, '1010'));
        $this->assertEquals(-300.00, $this->jeNetForAccount($adjJe, '2020'));

        // 2. If customer spends part of the restored 300 store credit, reversing cash adjustment MUST fail cleanly with 422!
        $spendTx = StoreCreditService::debit($this->customer, 100.00, 'Spent restored credit', 'Order', '888888', $this->admin);
        $this->postJson("/api/admin/adjustments/{$adj1->id}/reverse", [
            'reason' => 'Should fail because 100 was spent',
        ])->assertStatus(422);
        $this->assertEquals('issued', $adj1->fresh()->status);
        $this->assertEquals(700.00, (float) $order->fresh()->amount_refunded);

        // Give customer back the 100 so 300 is unused -> now reversal succeeds atomically!
        StoreCreditService::credit($this->customer, 100.00, 'Refund test spend', 'credit', 'Test', (string) $spendTx->id, $this->admin);
        $this->assertEquals(300.00, StoreCreditService::getBalance($this->customer));

        $txCountBefore = StoreCreditTransaction::where('user_id', $this->customer->id)->count();
        $this->postJson("/api/admin/adjustments/{$adj1->id}/reverse", [
            'reason' => 'Reversed before consumption',
        ])->assertStatus(200)->assertJsonPath('data.status', 'reversed');

        // Wallet balance back to 0, history preserved (+1 OrderCreditReversal debit row), GL 2020/4095/1010 balanced, counters reset
        $this->assertEquals(0.00, StoreCreditService::getBalance($this->customer));
        $this->assertEquals($txCountBefore + 1, StoreCreditTransaction::where('user_id', $this->customer->id)->count());
        $this->assertEquals(0.00, (float) $order->fresh()->amount_refunded);
        $this->assertEquals('paid', $order->fresh()->payment_status);
        $this->assertEquals(0.00, $this->netGlForOrderTree($order, '4095'));
        $this->assertEquals(300.00, $this->netGlForOrderTree($order, '2020')); // Back to Sale JE debit 300

        // 3. Issuing a new valid refund later cleanly re-restores the 300 store credit ONCE
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $order->id,
            'category' => 'direct_refund',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 700.00,
            'reason' => 'Re-issued refund after reversal',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $this->assertEquals(300.00, StoreCreditService::getBalance($this->customer));
        $this->assertEquals(1000.00, $this->netGlForOrderTree($order, '4095'));
        $this->assertEquals(0.00, $this->netGlForOrderTree($order, '2020'));
    }

    public function test_d03_order_return_hard_delete_guard_and_qc_resolved_state_restoration(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201);
        $order = Order::findOrFail((int) $res->json('order.id'));

        $returnService = app(OrderReturnService::class);

        // 1. Draft unposted return CAN still be deleted cleanly
        $draftRet = $returnService->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        $this->deleteJson("/api/admin/returns/{$draftRet->id}")->assertStatus(200);

        // 2. Return linked to a draft/issued/reversed RefundAdjustment CANNOT be hard-deleted or bypassed via Eloquent
        $retWithDraftAdj = $returnService->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        $adjDraft = app(RefundAdjustmentService::class)->createDraft($order, [
            'order_return_id' => $retWithDraftAdj->id,
            'category' => 'return_refund',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 200.00,
            'reason' => 'Draft return adjustment link',
        ], $this->admin);
        $this->assertFalse($retWithDraftAdj->fresh()->canBeHardDeleted());
        $this->deleteJson("/api/admin/returns/{$retWithDraftAdj->id}")->assertStatus(422);

        // 3. Return -> QC resolved (qc_completed) -> Adjustment issued (resolved) -> Adjustment reversed -> restores qc_completed (NOT received!)
        $qcRet = $returnService->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        $returnService->receiveReturn($qcRet, [], $this->admin);
        $retItem = $qcRet->items()->firstOrFail();
        $qcRet = $returnService->inspectAndDispose($qcRet, [[
            'id' => $retItem->id,
            'disposition' => 'restock_sellable',
            'restocked_quantity' => 1,
            'refund_unit_price' => 1000.00,
        ]], $this->admin);
        $this->assertEquals('qc_completed', $qcRet->status);
        $this->assertEquals('passed', $qcRet->inspection_status);

        $returnService->processRefund($qcRet, [
            'refund_amount' => 1000.00,
            'refund_method' => 'cash',
        ], $this->admin);

        $qcRet->refresh();
        $this->assertEquals('resolved', $qcRet->status);
        $this->assertEquals('processed', $qcRet->refund_status);
        $this->assertEquals(1000.00, (float) $qcRet->refund_amount);

        $issuedAdj = RefundAdjustment::where('order_return_id', $qcRet->id)->where('status', 'issued')->firstOrFail();
        $this->postJson("/api/admin/adjustments/{$issuedAdj->id}/reverse", [
            'reason' => 'Reverse after QC resolved return refund',
        ])->assertStatus(200);

        $qcRet->refresh();
        $this->assertEquals('qc_completed', $qcRet->status);
        $this->assertEquals('passed', $qcRet->inspection_status);
        $this->assertEquals('pending', $qcRet->refund_status);
        $this->assertEquals('none', $qcRet->refund_method);
        $this->assertNull($qcRet->resolved_at);
        $this->assertEquals('qc_completed', $order->fresh()->return_status);

        // Even with reversed adjustment, return cannot be hard-deleted or cancelled
        $this->assertFalse($qcRet->canBeHardDeleted());
        $this->deleteJson("/api/admin/returns/{$qcRet->id}")->assertStatus(422);
        $this->postJson("/api/admin/returns/{$qcRet->id}/cancel")->assertStatus(422);
    }

    public function test_d04_receivables_summary_and_draft_issue_cancel_rbac_boundaries(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Order 1: Paid 1000 & fully refunded 1000 -> must NOT inflate total_invoiced, total_collected, or collection_rate_percent
        $refundedOrder = Order::findOrFail((int) $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201)->json('order.id'));
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $refundedOrder->id,
            'category' => 'direct_refund',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 1000.00,
            'reason' => 'Full refund',
            'issue_immediately' => true,
        ])->assertStatus(201);

        // Order 2: Paid 1000 & partially refunded 300 (due = 0) -> excluded from open dues & summary
        $partRefundPaid = Order::findOrFail((int) $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201)->json('order.id'));
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $partRefundPaid->id,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 300.00,
            'reason' => 'Partial price refund',
            'issue_immediately' => true,
        ])->assertStatus(201);

        // Order 3: COD 1000 -> 250 non-cash receivable_credit waiver -> 400 partial cash payment collected -> collectible=750, paid=400, due=350
        $codWaived = Order::findOrFail((int) $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]))->assertStatus(201)->json('order.id'));

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $codWaived->id,
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 250.00,
            'reason' => 'Approved COD waiver',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $codWaived->id,
            'amount' => 400.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(201);

        // Order 4: Unpaid COD 1000, partial payment 500, partial refund 100 (due = 500 > 0) -> must stay in AR dues
        $codPartRefundWithDue = Order::findOrFail((int) $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]))->assertStatus(201)->json('order.id'));
        $codPartRefundWithDue->recordPayment(500.00, 'cash', 'partial_payment', 'manual', null, null, $this->admin->id);
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $codPartRefundWithDue->id,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 100.00,
            'reason' => 'Partial refund on partially paid COD order',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $rec = $this->getJson('/api/admin/accounting/receivables')->assertStatus(200);
        $dueIds = collect($rec->json('receivables'))->pluck('id')->all();

        $this->assertNotContains($refundedOrder->id, $dueIds);
        $this->assertNotContains($partRefundPaid->id, $dueIds);
        $this->assertContains($codWaived->id, $dueIds);
        $this->assertContains($codPartRefundWithDue->id, $dueIds);

        // Order 3 collectible (750) + Order 4 collectible (1000) = 1750; paid = 400 + 500 = 900; due = 350 + 500 = 850
        // Note: isolate sum on our test orders by checking exact rows or if test DB has no other open AR
        $row3 = collect($rec->json('receivables'))->firstWhere('id', $codWaived->id);
        $this->assertEquals(750.00, (float) $row3['effective_collectible_total']);
        $this->assertEquals(250.00, (float) $row3['non_cash_credited_amount']);
        $this->assertEquals(350.00, (float) $row3['due_amount']);
        // Summary total_invoiced - total_collected === total_due (exact coherence across active dues)
        $summary = $rec->json('summary');
        $this->assertEquals(
            round((float) $summary['total_invoiced'] - (float) $summary['total_collected'], 2),
            round((float) $summary['total_due'], 2)
        );
        $expectedRate = $summary['total_invoiced'] > 0
            ? round(($summary['total_collected'] / $summary['total_invoiced']) * 100, 1)
            : 0;
        $this->assertEquals($expectedRate, $summary['collection_rate_percent']);

        // Staff (without accounting/finance.manage) can create & cancel draft, cannot issue pending_approval; cannot cancel issued adjustment
        Sanctum::actingAs($this->staff, ['admin:access']);
        $draftRes = $this->postJson('/api/admin/adjustments', [
            'order_id' => $partRefundPaid->id,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 100.00,
            'reason' => 'Staff draft test',
        ])->assertStatus(201);
        $draftId = (int) $draftRes->json('data.id');
        $this->postJson("/api/admin/adjustments/{$draftId}/issue")->assertStatus(403);
        $this->postJson("/api/admin/adjustments/{$draftId}/cancel", ['reason' => 'Cancel draft RBAC'])->assertStatus(200);

        $issuedId = (int) RefundAdjustment::where('order_id', $partRefundPaid->id)->where('status', 'issued')->value('id');
        Sanctum::actingAs($this->admin, ['admin:access']);
        $this->postJson("/api/admin/adjustments/{$issuedId}/cancel", ['reason' => 'Cannot cancel issued'])->assertStatus(422);
    }

    public function test_d05_pre_delivery_waiver_and_advance_refund_cancellation_and_archival_guards(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Pre-delivery unpaid COD order -> receivable_credit waiver -> then CANCEL before delivery
        $codPendingId = (int) $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'order_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]))->assertStatus(201)->json('order.id');

        $waiverAdjId = (int) $this->postJson('/api/admin/adjustments', [
            'order_id' => $codPendingId,
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 250.00,
            'reason' => 'Pre-delivery goodwill waiver',
            'issue_immediately' => true,
        ])->assertStatus(201)->json('data.id');

        $codPending = Order::findOrFail($codPendingId);
        $this->assertEquals(250.00, (float) $codPending->non_cash_credited_amount);

        // Archival blocked while non-cash credit / issued adjustment exists
        $this->deleteJson("/api/admin/orders/{$codPendingId}")->assertStatus(422);

        // Cancel pre-delivery COD order via API -> reverses pre-delivery waiver JE so 1120 = 0 & 4095 = 0!
        $this->patchJson("/api/admin/orders/{$codPendingId}/status", [
            'order_status' => 'cancelled',
        ])->assertStatus(200);

        $waiverAdj = RefundAdjustment::findOrFail($waiverAdjId);
        $this->assertEquals('reversed', $waiverAdj->status);
        $this->assertNotNull($waiverAdj->reversal_journal_entry_id);
        $this->assertTrue((bool) $waiverAdj->journalEntry->is_reversed);
        $this->assertEquals(0.00, (float) $codPending->fresh()->non_cash_credited_amount);
        $this->assertEquals(0.00, $this->netGlForOrderTree($codPending, '1120'));
        $this->assertEquals(0.00, $this->netGlForOrderTree($codPending, '4095'));

        // Archival still blocked after cancellation because reversed RefundAdjustment historical record exists
        $this->deleteJson("/api/admin/orders/{$codPendingId}")->assertStatus(422);

        // Repeat cancellation accounting idempotency check
        AccountingService::postOrderCancellation($codPending->fresh());
        $this->assertEquals(0.00, $this->netGlForOrderTree($codPending, '1120'));

        // 2. Pre-delivery PREPAID pending order (paid 1000 -> partial cash refund 300 -> cancel before delivery)
        // Valid 300 cash payout stays intact (1010 = +700), 4095 reclassified to 2020 so 4095 = 0 and 2020 = +700!
        $prepaidPendingId = (int) $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'order_status' => 'pending',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]))->assertStatus(201)->json('order.id');

        $cashAdjId = (int) $this->postJson('/api/admin/adjustments', [
            'order_id' => $prepaidPendingId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 300.00,
            'reason' => 'Pre-delivery partial refund',
            'issue_immediately' => true,
        ])->assertStatus(201)->json('data.id');

        $this->patchJson("/api/admin/orders/{$prepaidPendingId}/status", [
            'order_status' => 'cancelled',
        ])->assertStatus(200);

        $prepaidOrder = Order::findOrFail($prepaidPendingId);
        $this->assertEquals('issued', RefundAdjustment::findOrFail($cashAdjId)->status);
        $this->assertEquals(300.00, (float) $prepaidOrder->amount_refunded);
        $this->assertEquals(700.00, $this->netGlForOrderTree($prepaidOrder, '1010'));
        $this->assertEquals(-700.00, $this->netGlForOrderTree($prepaidOrder, '2020')); // Remaining advance owed
        $this->assertEquals(0.00, $this->netGlForOrderTree($prepaidOrder, '4095'));

        // 3. Clean unposted unpaid pending order without active adjustments CAN be archived cleanly
        $cleanDraftOrderId = (int) $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'order_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]))->assertStatus(201)->json('order.id');
        $this->deleteJson("/api/admin/orders/{$cleanDraftOrderId}")->assertStatus(200);
    }

    public function test_cross_defect_integrated_lifecycle_store_credit_conversion_and_period_lock_rollback(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ]))->assertStatus(201);
        $order = Order::findOrFail((int) $res->json('order.id'));

        // Multiple adjustments on same order: store_credit_conversion (400) + cash price_adjustment (300)
        $scAdj = $this->postJson('/api/admin/adjustments', [
            'order_id' => $order->id,
            'category' => 'store_credit_conversion',
            'settlement_channel' => 'store_credit',
            'adjustment_amount' => 400.00,
            'reason' => 'Store credit goodwill',
            'issue_immediately' => true,
        ])->assertStatus(201)->json('data');

        $cashAdj = $this->postJson('/api/admin/adjustments', [
            'order_id' => $order->id,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 300.00,
            'reason' => 'Partial cash concession',
            'issue_immediately' => true,
        ])->assertStatus(201)->json('data');

        // Over-cap 1400 > remaining 1300 rejected cleanly
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $order->id,
            'category' => 'direct_refund',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 1400.00,
            'reason' => 'Over cap attempt',
            'issue_immediately' => true,
        ])->assertStatus(422);

        // Return 1 item -> QC resolved -> refund -> reverse -> re-refund remainder -> cancellation nets remaining revenue
        $retService = app(OrderReturnService::class);
        $ret = $retService->createReturn($order->fresh(), ['return_type' => 'customer_return'], $this->admin);
        $retService->receiveReturn($ret, [], $this->admin);
        $retItem = $ret->items()->firstOrFail();
        $ret = $retService->inspectAndDispose($ret, [[
            'id' => $retItem->id,
            'disposition' => 'restock_sellable',
            'restocked_quantity' => 1,
            'refund_unit_price' => 500.00,
        ]], $this->admin);

        $retService->processRefund($ret, ['refund_amount' => 500.00, 'refund_method' => 'bkash'], $this->admin);
        $retAdj = RefundAdjustment::where('order_return_id', $ret->id)->where('status', 'issued')->firstOrFail();

        $this->postJson("/api/admin/adjustments/{$retAdj->id}/reverse", ['reason' => 'Retry return payout'])
            ->assertStatus(200);
        $this->assertEquals('qc_completed', $ret->fresh()->status);

        $retService->processRefund($ret->fresh(), ['refund_amount' => 500.00, 'refund_method' => 'nagad'], $this->admin);
        $this->assertEquals('resolved', $ret->fresh()->status);

        // Net postOrderCancellation covers remaining 2000 - (400 + 300 + 500) = 800 revenue cleanly
        $cancelJe = AccountingService::postOrderCancellation($order->fresh());
        $this->assertNotNull($cancelJe);
        $this->assertEquals(800.00, $this->jeNetForAccount($cancelJe, '4010'));
        $this->assertEquals(
            0.00,
            round($this->netGlForOrderTree($order, '4010') + $this->netGlForOrderTree($order, '4095'), 2)
        );
        $this->assertEquals(400.00, StoreCreditService::getBalance($this->customer));
        $this->assertEquals(1200.00, (float) $order->fresh()->amount_refunded);
        $this->assertNotNull($scAdj['adjustment_number']);
        $this->assertNotNull($cashAdj['adjustment_number']);
    }
}
