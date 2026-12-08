<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosCashMovement;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\RefundAdjustment;
use App\Models\StoreCreditAccount;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\OrderReturnService;
use App\Services\PeriodLockGuard;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase43RefundAdjustmentTest extends TestCase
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
            ['slug' => 'phase43-adj-cat'],
            ['name' => 'Phase 4.3 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $cat->id,
            'name' => 'Phase43 Unit ' . uniqid(),
            'slug' => 'p43-u-' . uniqid(),
            'sku' => 'P43-' . strtoupper(uniqid()),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 20,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $this->product->id,
            'unit_cost' => 400.00,
            'initial_quantity' => 20,
            'remaining_quantity' => 20,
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
                'address_line1' => 'House 12, Road 4, Banani',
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

    public function test_g01_partially_refunded_paid_order_has_zero_ar_and_does_not_appear_in_receivables(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201);
        $orderId = (int) $res->json('order.id');

        // Issue a 300 price adjustment via cash on paid 1000 order
        $adjRes = $this->withHeaders(['X-Idempotency-Key' => 'p43-g01-' . uniqid()])
            ->postJson('/api/admin/adjustments', [
                'order_id' => $orderId,
                'category' => 'price_adjustment',
                'settlement_channel' => 'cash',
                'adjustment_amount' => 300.00,
                'reason' => 'Late delivery price concession',
                'issue_immediately' => true,
            ])->assertStatus(201);

        $this->assertStringStartsWith('ADJ-', $adjRes->json('data.adjustment_number'));
        $order = Order::findOrFail($orderId);
        $this->assertEquals('partially_refunded', $order->payment_status);
        $this->assertEquals(0.00, (float) $order->outstanding_balance);

        // Must NOT appear in Receivables or accept duplicate payment collection
        $recRes = $this->getJson('/api/admin/accounting/receivables')->assertStatus(200);
        $dueIds = collect($recRes->json('receivables'))->pluck('id')->all();
        $this->assertNotContains($orderId, $dueIds);

        $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $orderId,
            'amount' => 300.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_lifecycle_draft_threshold_approval_immutability_and_cancellation(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'items' => [['product_id' => $this->product->id, 'quantity' => 8]],
        ]))->assertStatus(201);
        $orderId = (int) $res->json('order.id');

        // Staff (without finance/accounting.manage) creating 6000 (> threshold) is placed in pending_approval
        Sanctum::actingAs($this->staff, ['admin:access']);
        $pendingRes = $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'direct_refund',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 6000.00,
            'reason' => 'Large corporate rebate request',
        ])->assertStatus(201);

        $adjId = (int) $pendingRes->json('data.id');
        $this->assertEquals('pending_approval', $pendingRes->json('data.status'));
        $this->assertNull(RefundAdjustment::findOrFail($adjId)->journal_entry_id);

        // Staff cannot self-issue without finance.manage / accounting.manage -> 403
        $this->postJson("/api/admin/adjustments/{$adjId}/issue")->assertStatus(403);

        // Staff creates & cancels a small draft cleanly (no GL side effects)
        $draftRes = $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 200.00,
            'reason' => 'Draft typo',
        ])->assertStatus(201);
        $draftId = (int) $draftRes->json('data.id');
        $this->postJson("/api/admin/adjustments/{$draftId}/cancel", ['reason' => 'Entered wrong order'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');

        // Finance/Admin issues the pending_approval adjustment idempotently
        Sanctum::actingAs($this->admin, ['admin:access']);
        $idem = 'issue-6000-' . uniqid();
        $issued = $this->withHeaders(['X-Idempotency-Key' => $idem])
            ->postJson("/api/admin/adjustments/{$adjId}/issue")
            ->assertStatus(200);
        $this->assertEquals('issued', $issued->json('data.status'));
        $jeId = (int) $issued->json('data.journal_entry_id');
        $this->assertGreaterThan(0, $jeId);

        // Replay returns exact same issued doc cleanly
        $replay = $this->withHeaders(['X-Idempotency-Key' => $idem])
            ->postJson("/api/admin/adjustments/{$adjId}/issue")
            ->assertStatus(200);
        $this->assertEquals($jeId, (int) $replay->json('data.journal_entry_id'));

        // Eloquent immutability guards prevent tampering or deleting issued adjustments
        $model = RefundAdjustment::findOrFail($adjId);
        $threwUpdate = false;
        try {
            $model->update(['adjustment_amount' => 100.00]);
        } catch (LogicException) {
            $threwUpdate = true;
        }
        $this->assertTrue($threwUpdate);

        $threwDelete = false;
        try {
            $model->delete();
        } catch (LogicException) {
            $threwDelete = true;
        }
        $this->assertTrue($threwDelete);
    }

    public function test_shipping_adjustment_non_cash_ar_waiver_and_pos_cash_movement(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Paid order with 150 shipping -> shipping_adjustment debits 4030 (not 4095)
        $paidRes = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'shipping_amount' => 150.00,
        ]))->assertStatus(201);
        $paidOrderId = (int) $paidRes->json('order.id');

        $shipAdj = $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'shipping_adjustment',
            'settlement_channel' => 'bkash',
            'adjustment_amount' => 150.00,
            'reason' => 'Delivery delayed beyond SLA',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $shipJe = JournalEntry::findOrFail($shipAdj->json('data.journal_entry_id'));
        $this->assertEquals(150.00, $this->jeNetForAccount($shipJe, '4030'));
        $this->assertEquals(0.00, $this->jeNetForAccount($shipJe, '4095'));
        $this->assertEquals(-150.00, $this->jeNetForAccount($shipJe, '1030'));

        // 2. Unpaid COD order (1000) -> receivable_adjustment via receivable_credit reduces AR 1120 without cash
        $codRes = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
        ]))->assertStatus(201);
        $codOrderId = (int) $codRes->json('order.id');

        $arAdj = $this->postJson('/api/admin/adjustments', [
            'order_id' => $codOrderId,
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 250.00,
            'reason' => 'Approved COD invoice discount',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $arJe = JournalEntry::findOrFail($arAdj->json('data.journal_entry_id'));
        $this->assertEquals(250.00, $this->jeNetForAccount($arJe, '4095'));
        $this->assertEquals(-250.00, $this->jeNetForAccount($arJe, '1120'));

        $codOrder = Order::findOrFail($codOrderId);
        $this->assertEquals(250.00, (float) $codOrder->non_cash_credited_amount);
        $this->assertEquals(750.00, (float) $codOrder->outstanding_balance);

        // Collecting remaining 750 settles the order cleanly
        $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $codOrderId,
            'amount' => 750.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(201);

        $codOrder->refresh();
        $this->assertEquals('paid', $codOrder->payment_status);
        $this->assertEquals(0.00, (float) $codOrder->outstanding_balance);

        // 3. POS Cash Adjustment updates cash_refunds_amount + PosCashMovement (F-09)
        $register = PosRegister::firstOrCreate(['code' => 'REG-P43'], ['name' => 'P43 Reg', 'is_active' => true]);
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->admin->id,
            'opening_balance' => 500.00,
            'expected_cash_balance' => 500.00,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'customer_name' => 'POS P43 Buyer',
            'customer_phone' => '01788881111',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $posRes->json('order.id'),
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 200.00,
            'reason' => 'Scratch discount at counter',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $session->refresh();
        $this->assertEquals(200.00, round((float) $session->cash_refunds_amount, 2));
        $this->assertEquals(1300.00, round((float) $session->expected_cash_balance, 2));
        $this->assertTrue(
            PosCashMovement::where('pos_register_session_id', $session->id)->where('type', 'cash_out')->exists()
        );
    }

    public function test_reversal_blocks_if_store_credit_spent_and_cancellation_nets_multiple_adjustments(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201);
        $orderId = (int) $res->json('order.id');

        // 1. Issue store_credit_conversion of 400 -> reverse cleanly before spent
        $adj1 = $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'store_credit_conversion',
            'settlement_channel' => 'store_credit',
            'adjustment_amount' => 400.00,
            'reason' => 'Goodwill credit #1',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $this->assertEquals(400.00, StoreCreditService::getBalance($this->customer));

        $rev1 = $this->postJson("/api/admin/adjustments/{$adj1->json('data.id')}/reverse", [
            'reason' => 'Issued on wrong customer',
        ])->assertStatus(200);
        $this->assertEquals('reversed', $rev1->json('data.status'));
        $this->assertEquals(0.00, StoreCreditService::getBalance($this->customer));

        // 2. Re-issue 400 store credit, customer spends 150 -> reversal must fail cleanly with 422!
        $adj2 = $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'store_credit_conversion',
            'settlement_channel' => 'store_credit',
            'adjustment_amount' => 400.00,
            'reason' => 'Goodwill credit #2',
            'issue_immediately' => true,
        ])->assertStatus(201);

        StoreCreditService::debit($this->customer, 150.00, 'Spent on new order', 'Order', '999999', $this->admin);
        $this->postJson("/api/admin/adjustments/{$adj2->json('data.id')}/reverse", [
            'reason' => 'Attempt clawback after spend',
        ])->assertStatus(422);

        // 3. Multiple adjustments up to remaining cap, over-cap rejected, and postOrderCancellation nets remaining revenue
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 700.00, // 400 + 700 = 1100 > 1000 paid!
            'reason' => 'Excessive adjustment',
            'issue_immediately' => true,
        ])->assertStatus(422);

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 300.00, // 400 + 300 = 700 <= 1000
            'reason' => 'Valid second partial adjustment',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $order = Order::findOrFail($orderId);
        $cancelJe = AccountingService::postOrderCancellation($order);
        $this->assertNotNull($cancelJe);
        // Remaining revenue after 400 + 300 prior adjustments is 300!
        $this->assertEquals(300.00, $this->jeNetForAccount($cancelJe, '4010'));
    }

    public function test_legacy_return_restores_prior_order_store_credit_and_period_lock_rolls_back(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Customer has 300 store credit applied to 1000 order -> payable total becomes 700, paid 700 cash
        StoreCreditService::credit($this->customer, 300.00, 'Loyalty grant', 'credit', 'Seed', '1', $this->admin);
        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_number' => 'ORD-P43-SC-' . uniqid(),
            'order_source' => 'online',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000099',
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
        StoreCreditService::applyToOrder($order, 300.00, $this->customer);
        $order->recordPayment(700.00, 'cash', 'full_payment', 'manual');

        $returnService = app(OrderReturnService::class);
        $ret = $returnService->createReturn($order, ['return_type' => 'customer_return'], $this->admin);
        $returnService->processRefund($ret, ['refund_amount' => 700.00, 'refund_method' => 'cash'], $this->admin);

        // Both RefundAdjustment created AND original 300 store credit restored (G-04 parity!)
        $this->assertEquals(1, RefundAdjustment::where('order_return_id', $ret->id)->where('status', 'issued')->count());
        $this->assertEquals(300.00, StoreCreditService::getBalance($this->customer));

        $res2 = $this->postJson('/api/admin/orders', $this->adminOrderPayload(['order_status' => 'pending']))->assertStatus(201);

        // Period lock rollback on adjustment creation leaves 0 artifacts
        $today = now()->toDateString();
        $period = AccountingPeriod::where('start_date', '<=', $today)->where('end_date', '>=', $today)->first();
        if (!$period) {
            $fy = FiscalYear::create([
                'name' => 'FY P43 Lock ' . uniqid(),
                'start_date' => now()->startOfYear()->toDateString(),
                'end_date' => now()->endOfYear()->toDateString(),
                'is_closed' => false,
            ]);
            $period = AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 98,
                'period_name' => 'Locked P43 Month',
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->endOfMonth()->toDateString(),
                'status' => 'open',
            ]);
        }
        PeriodLockGuard::closePeriod($period, $this->admin->id);

        $beforeAdjCount = RefundAdjustment::count();
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $res2->json('order.id'),
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 100.00,
            'reason' => 'Locked period rollback check',
            'issue_immediately' => true,
        ])->assertStatus(422);

        $this->assertEquals($beforeAdjCount, RefundAdjustment::count());
    }

    public function test_global_document_search_and_rbac_boundaries(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(201);
        $orderId = (int) $res->json('order.id');

        $adjRes = $this->postJson('/api/admin/adjustments', [
            'order_id' => $orderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 125.00,
            'reason' => 'Search indexing check',
            'issue_immediately' => true,
        ])->assertStatus(201);
        $adjNumber = $adjRes->json('data.adjustment_number');

        $searchRes = $this->getJson('/api/admin/search/documents?q=' . urlencode($adjNumber) . '&type=refund_adjustment')
            ->assertStatus(200);
        $this->assertEquals(1, count($searchRes->json('results')));
        $this->assertEquals($adjNumber, $searchRes->json('results.0.document_number'));

        // Customer & suspended admin blocked (403)
        $suspendedAdmin = User::factory()->create(['role' => 'admin', 'status' => 'suspended']);
        foreach ([$this->customer, $suspendedAdmin] as $unauth) {
            Sanctum::actingAs($unauth);
            $this->getJson('/api/admin/adjustments')->assertStatus(403);
            $this->postJson('/api/admin/adjustments', [])->assertStatus(403);
        }
    }

    public function test_api_enforces_channel_matrix_caps_idempotency_and_duplicate_reversal_guards(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $paidRes = $this->postJson('/api/admin/orders', $this->adminOrderPayload(['payment_status' => 'paid']))->assertStatus(201);
        $paidOrderId = (int) $paidRes->json('order.id');
        $paidTotal = (float) Order::findOrFail($paidOrderId)->total_amount;

        // 1. Incompatible category/channel pairs rejected cleanly (422) even if UI bypassed
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'return_refund',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 10,
            'reason' => 'Invalid combo test',
        ])->assertStatus(422);

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 10,
            'reason' => 'Invalid combo test 2',
        ])->assertStatus(422);

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'store_credit_conversion',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 10,
            'reason' => 'Invalid combo test 3',
        ])->assertStatus(422);

        // 2. Cap enforcement: monetary amount > remaining_monetary_refundable returns 422
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => $paidTotal + 50,
            'reason' => 'Over cap refund test',
            'issue_immediately' => true,
        ])->assertStatus(422);

        // 3. Non-finance staff (orders.manage only) blocked (403) when issue_immediately=true, allowed for draft
        Sanctum::actingAs($this->staff, ['admin:access']);
        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 20,
            'reason' => 'Unauthorized issue attempt',
            'issue_immediately' => true,
        ])->assertStatus(403);

        $this->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'adjustment_amount' => 20,
            'reason' => 'Authorized draft save',
            'issue_immediately' => false,
        ])->assertStatus(201);

        // 4. Idempotency key deduplicates adjustment creation & JE posting
        Sanctum::actingAs($this->admin, ['admin:access']);
        $idemCreate = 'audit-idem-create-' . $paidOrderId;
        $first = $this->withHeaders(['X-Idempotency-Key' => $idemCreate])->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 100,
            'reason' => 'Idempotent adjustment issue',
            'issue_immediately' => true,
        ])->assertStatus(201);

        $second = $this->withHeaders(['X-Idempotency-Key' => $idemCreate])->postJson('/api/admin/adjustments', [
            'order_id' => $paidOrderId,
            'category' => 'price_adjustment',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 100,
            'reason' => 'Idempotent adjustment issue',
            'issue_immediately' => true,
        ])->assertStatus(201);
        $this->flushHeaders();

        $adjId = (int) $first->json('data.id');
        $this->assertSame($adjId, (int) $second->json('data.id'));
        $this->assertEquals(100.00, (float) Order::findOrFail($paidOrderId)->amount_refunded);

        // 5. Reversal permission + full reversal + duplicate reversal idempotency (no double credit)
        Sanctum::actingAs($this->staff, ['admin:access']);
        $this->postJson("/api/admin/adjustments/{$adjId}/reverse", ['reason' => 'No perm test'])->assertStatus(403);

        Sanctum::actingAs($this->admin, ['admin:access']);
        $jeTotalBefore = JournalEntry::count();
        $firstReverse = $this->postJson("/api/admin/adjustments/{$adjId}/reverse", ['reason' => 'First full reversal'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'reversed');
        $revJeId = (int) $firstReverse->json('data.reversal_journal_entry_id');
        $this->assertGreaterThan(0, $revJeId);

        // Duplicate reverse call is idempotent and never double-posts compensating JE or reduces amount_refunded again
        $secondReverse = $this->postJson("/api/admin/adjustments/{$adjId}/reverse", ['reason' => 'Duplicate attempt'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'reversed');
        $this->assertSame($revJeId, (int) $secondReverse->json('data.reversal_journal_entry_id'));

        $this->assertEquals(0.00, (float) Order::findOrFail($paidOrderId)->amount_refunded);
        $this->assertEquals($jeTotalBefore + 1, JournalEntry::count());
    }
}
