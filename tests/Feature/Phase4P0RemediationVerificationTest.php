<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DocumentSequenceService;
use App\Services\InventoryCostingService;
use App\Services\OrderReturnService;
use App\Services\PeriodLockGuard;
use App\Services\SalesInvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class Phase4P0RemediationVerificationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $customer;
    private Category $category;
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

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase4-p0-cat'],
            ['name' => 'Phase 4 P0 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $this->category->id,
            'name' => 'P0 Hardware Unit ' . uniqid(),
            'slug' => 'p0-hw-' . uniqid(),
            'sku' => 'P0HW-' . strtoupper(uniqid()),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $this->product->id,
            'unit_cost' => 400.00,
            'initial_quantity' => 10,
            'remaining_quantity' => 10,
            'is_depleted' => false,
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
            ['4010', 'Online Sales Revenue', 'revenue'],
            ['4020', 'POS & In-Store Sales Revenue', 'revenue'],
            ['4030', 'Shipping & Delivery Income', 'revenue'],
            ['4090', 'Sales Discounts', 'revenue'],
            ['4095', 'Sales Returns & Refunds', 'revenue'],
            ['5010', 'Cost of Goods Sold - Online', 'cogs'],
            ['5020', 'Cost of Goods Sold - POS', 'cogs'],
        ] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'is_system' => true, 'is_active' => true]
            );
        }

        $bankCoa = ChartOfAccount::where('account_code', '1020')->firstOrFail();
        $this->bankAccount = BankAccount::firstOrCreate(
            ['account_name' => 'Phase4 P0 Test Bank'],
            ['account_type' => 'bank', 'chart_of_account_id' => $bankCoa->id, 'opening_balance' => 0.00, 'is_active' => true]
        );
    }

    private function lockCurrentAccountingPeriod(): AccountingPeriod
    {
        $today = now()->toDateString();
        $period = AccountingPeriod::where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->first();

        if (!$period) {
            $fy = FiscalYear::create([
                'name' => 'FY Lock Test ' . uniqid(),
                'start_date' => now()->startOfYear()->toDateString(),
                'end_date' => now()->endOfYear()->toDateString(),
                'is_closed' => false,
            ]);
            $period = AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 99,
                'period_name' => 'Locked Test Month',
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->endOfMonth()->toDateString(),
                'status' => 'open',
            ]);
        }

        PeriodLockGuard::closePeriod($period, $this->admin->id);

        return $period->fresh();
    }

    private function assertEntryBalanced(JournalEntry $je): void
    {
        $lines = JournalEntryLine::where('journal_entry_id', $je->id)->get();
        $this->assertGreaterThan(0, $lines->count(), "JE {$je->entry_number} must have lines.");
        $debits = round((float) $lines->sum('debit'), 2);
        $credits = round((float) $lines->sum('credit'), 2);
        $this->assertEquals($debits, $credits, "JE {$je->entry_number} must balance (Dr {$debits} != Cr {$credits}).");
    }

    private function accountDeltaForOrderTree(Order $order, string $accountCode): float
    {
        $returnIds = $order->returns()->pluck('id')->all();
        $jeIds = JournalEntry::where('status', 'posted')
            ->where(function ($q) use ($order, $returnIds) {
                $q->where(fn ($sub) => $sub->where('reference_type', 'Order')->where('reference_id', $order->id))
                    ->orWhere(fn ($sub) => $sub->where('reference_type', 'OrderPayment')->whereIn('reference_id', $order->payments()->pluck('id')->all()))
                    ->orWhere(fn ($sub) => $sub->where('reference_type', 'OrderCancellation')->where('reference_id', $order->id));

                if (!empty($returnIds)) {
                    $q->orWhere(fn ($sub) => $sub->whereIn('reference_type', ['OrderReturn', 'OrderReturnQC', 'OrderRefund'])->whereIn('reference_id', $returnIds));
                }
            })
            ->pluck('id');

        $accountId = ChartOfAccount::where('account_code', $accountCode)->value('id');
        if (!$accountId || $jeIds->isEmpty()) {
            return 0.0;
        }

        $row = JournalEntryLine::whereIn('journal_entry_id', $jeIds)
            ->where('chart_of_account_id', $accountId)
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')
            ->first();

        return round((float) ($row->net ?? 0), 2);
    }

    private function adminOrderPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Walk-in Admin Customer',
            'customer_email' => 'admin.order.test@example.com',
            'customer_phone' => '01711112222',
            'shipping_address' => [
                'full_name' => 'Walk-in Admin Customer',
                'address_line1' => 'House 12, Road 4, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'order_status' => 'pending',
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ], $overrides);
    }

    public function test_f01_admin_order_paid_prepaid_posts_correct_clearing_and_never_double_decrements_stock(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Prepaid admin order created pending, then delivered -> Sale JE must debit 2020 so 2020 nets to 0
        $idemKey = 'p0-f01-prepaid-' . uniqid();
        $payload = $this->adminOrderPayload([
            'order_status' => 'pending',
            'payment_method' => 'bkash',
            'payment_status' => 'paid',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2],
            ],
        ]);

        $res = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/orders', $payload)
            ->assertStatus(201);

        $orderId = (int) $res->json('order.id');
        $order = Order::with('payments')->findOrFail($orderId);

        // Idempotent replay with identical key+payload returns same order without duplicating payments/JEs
        $replay = $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/orders', $payload)
            ->assertStatus(201);
        $this->assertEquals($orderId, (int) $replay->json('order.id'));
        $this->assertEquals(1, OrderPayment::where('order_id', $orderId)->where('status', 'completed')->count());

        // Mismatched payload under same idempotency key must fail cleanly with 409 Conflict
        $this->withHeaders(['X-Idempotency-Key' => $idemKey])
            ->postJson('/api/admin/orders', $this->adminOrderPayload([
                'order_status' => 'pending',
                'payment_method' => 'bkash',
                'payment_status' => 'paid',
                'items' => [['product_id' => $this->product->id, 'quantity' => 3]],
            ]))
            ->assertStatus(409);

        $this->flushHeaders();

        // Single inventory decrement occurs cleanly on order creation (10 -> 8), never duplicated later on delivery
        $this->assertEquals(8, (int) $this->product->fresh()->stock_quantity);

        // Payment clearing JE should be Dr 1030 / Cr 2020
        $this->assertEquals(2000.00, $this->accountDeltaForOrderTree($order, '1030'));
        $this->assertEquals(-2000.00, $this->accountDeltaForOrderTree($order, '2020'));

        // Deliver order via valid AdminOrderController transitions -> stock MUST remain 8 (no double-decrement) & Sale JE Dr 2020 / Cr 4010
        $this->patchJson("/api/admin/orders/{$orderId}/status", ['order_status' => 'processing'])->assertStatus(200);
        $this->patchJson("/api/admin/orders/{$orderId}/status", ['order_status' => 'shipped'])->assertStatus(200);
        $this->patchJson("/api/admin/orders/{$orderId}/status", ['order_status' => 'delivered'])->assertStatus(200);

        $order->refresh();
        $this->assertEquals(8, (int) $this->product->fresh()->stock_quantity);
        $this->assertEquals(800.00, round((float) $order->cogs_amount, 2));
        $this->assertEquals(0.00, $this->accountDeltaForOrderTree($order, '2020'), '2020 Customer Advances must clear to 0 on delivery.');
        $this->assertEquals(2000.00, $this->accountDeltaForOrderTree($order, '1030'));
        $this->assertEquals(-2000.00, $this->accountDeltaForOrderTree($order, '4010'));

        // 2. Zero-cost product admin order created delivered -> decrements once & is idempotent on repeat COGS call
        $zeroCostProduct = Product::create([
            'category_id' => $this->category->id,
            'name' => 'Zero Cost Promo Item ' . uniqid(),
            'slug' => 'zero-cost-' . uniqid(),
            'sku' => 'ZCP-' . strtoupper(uniqid()),
            'price' => 500.00,
            'cost_price' => 0.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        $zcRes = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Immediate Delivered Customer',
            'order_status' => 'delivered',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'paid',
            'items' => [
                ['product_id' => $zeroCostProduct->id, 'quantity' => 2],
            ],
        ]))->assertStatus(201);

        $zcOrder = Order::findOrFail($zcRes->json('order.id'));
        $this->assertEquals(3, (int) $zeroCostProduct->fresh()->stock_quantity);
        $this->assertGreaterThanOrEqual(
            1,
            InventoryMovement::where('reference_type', 'Order')
                ->where('reference_id', $zcOrder->order_number)
                ->where('movement_type', 'online_sale')
                ->count()
        );

        // Repeat fulfillOrderAndComputeCogs must be idempotent even when cogs_amount == 0
        app(InventoryCostingService::class)->fulfillOrderAndComputeCogs($zcOrder->fresh());
        $this->assertEquals(3, (int) $zeroCostProduct->fresh()->stock_quantity);

        // 3. Closed period rollback during delivered admin order creation leaves zero partial artifacts
        $this->lockCurrentAccountingPeriod();
        $beforeCount = Order::count();
        $beforeStock = (int) $this->product->fresh()->stock_quantity;

        $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Locked Period Order',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]))->assertStatus(422);

        $this->assertEquals($beforeCount, Order::count());
        $this->assertEquals($beforeStock, (int) $this->product->fresh()->stock_quantity);
    }

    public function test_f02_direct_refunded_status_and_delivered_invoice_archival_or_cancellation_are_blocked(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. store() rejects order_status = 'refunded'
        $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Bypass Attempt',
            'order_status' => 'refunded',
            'payment_method' => 'cash',
        ]))->assertStatus(422);

        // Create and deliver real order
        $createRes = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Delivered Safeguard Customer',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]))->assertStatus(201);

        $orderId = (int) $createRes->json('order.id');
        $order = Order::with('salesInvoice')->findOrFail($orderId);
        $this->assertEquals('issued', $order->salesInvoice->status);

        // 2. Direct 'refunded' status via update() and updateStatus() blocked
        $this->patchJson("/api/admin/orders/{$orderId}/status", ['order_status' => 'refunded'])
            ->assertStatus(422);
        $this->putJson("/api/admin/orders/{$orderId}", ['order_status' => 'refunded'])
            ->assertStatus(422);

        // 3. Delivered -> cancelled blocked via controller and directly via SalesInvoiceService
        $this->patchJson("/api/admin/orders/{$orderId}/status", ['order_status' => 'cancelled'])
            ->assertStatus(422);
        $this->assertEquals('issued', $order->salesInvoice->fresh()->status);

        $threw = false;
        try {
            app(SalesInvoiceService::class)->cancelForOrder($order->fresh(), 'Bypass test');
        } catch (LogicException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'SalesInvoiceService::cancelForOrder must reject delivered orders.');
        $this->assertEquals('issued', $order->salesInvoice->fresh()->status);

        // 4. Delivered / GL-posted order archival / deletion blocked (single + bulk)
        $this->deleteJson("/api/admin/orders/{$orderId}")->assertStatus(422);
        $this->postJson('/api/admin/orders/bulk-delete', ['ids' => [$orderId]])->assertStatus(422);
        $this->assertNull(Order::withTrashed()->findOrFail($orderId)->deleted_at);

        // 5. Resetting payment_status back to pending when OrderPayment exists is blocked
        $this->putJson("/api/admin/orders/{$orderId}", ['payment_status' => 'pending'])
            ->assertStatus(422);
    }

    public function test_f03_order_cancellation_nets_prior_partial_returns_qc_and_refunds_without_double_reversal(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        // Order of 2 units (subtotal 2000, COGS 800), delivered & paid by cash
        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Partial Return Netting Customer',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ]))->assertStatus(201);

        $order = Order::with(['items', 'payments'])->findOrFail($res->json('order.id'));
        $orderItem = $order->items->first();
        $returnService = app(OrderReturnService::class);

        // Partial return of 1 unit (1000 revenue, 400 COGS restocked), refunded 1000 via cash
        $ret = $returnService->createReturn($order, [
            'return_type' => 'customer_return',
            'return_reason' => 'Damaged box on 1 unit',
            'items' => [['order_item_id' => $orderItem->id, 'quantity_returned' => 1]],
        ], $this->admin);

        $ret = $returnService->receiveReturn($ret, [], $this->admin);
        $retItem = $ret->items()->first();
        $ret = $returnService->inspectAndDispose($ret, [
            [
                'id' => $retItem->id,
                'condition' => 'good',
                'disposition' => 'restock_sellable',
                'restocked_quantity' => 1,
            ],
        ], $this->admin);
        $ret = $returnService->processRefund($ret, [
            'refund_amount' => 1000.00,
            'refund_method' => 'cash',
        ], $this->admin);

        // Pre-cancellation remaining balances on Order GL tree:
        // Cash (1010) = +1000 (2000 in - 1000 refunded)
        // Revenue/Contra (4010 + 4095) net = -1000 (-2000 rev + 1000 return)
        // Inventory (1200) net = -400 (-800 sale + 400 restock)
        $cancelJe = AccountingService::postOrderCancellation($order->fresh(), 'Remaining order cancelled');
        $this->assertEntryBalanced($cancelJe);

        // Calling again must be strictly idempotent (returns same JE, no double reversal)
        $repeatJe = AccountingService::postOrderCancellation($order->fresh(), 'Duplicate retry');
        $this->assertEquals($cancelJe->id, $repeatJe->id);

        // Verify exact netting across the ENTIRE Order tree (Sale + Return/QC/Refund + Cancellation):
        // Remaining 1000 Cash was NOT refunded yet (+1000 on 1010) and is offset by -1000 on clearing/advance (1100/2020)
        $this->assertEquals(1000.00, $this->accountDeltaForOrderTree($order, '1010'), 'Unrefunded cash stays in 1010.');
        $clearingNet = $this->accountDeltaForOrderTree($order, '1100')
            + $this->accountDeltaForOrderTree($order, '1120')
            + $this->accountDeltaForOrderTree($order, '2020');
        $this->assertEquals(-1000.00, round($clearingNet, 2), 'Unrefunded portion reverses on clearing/AR without fabricating extra cash outflow.');
        $this->assertEquals(0.00, $this->accountDeltaForOrderTree($order, '1200'), 'Inventory 1200 must net cleanly to 0 without double restock.');
        $this->assertEquals(0.00, $this->accountDeltaForOrderTree($order, '5010'), 'COGS 5010 must net cleanly to 0.');
        $netRevAndContra = $this->accountDeltaForOrderTree($order, '4010') + $this->accountDeltaForOrderTree($order, '4095');
        $this->assertEquals(0.00, round($netRevAndContra, 2), 'Net revenue (4010 + 4095) must net cleanly to 0.');
    }

    public function test_f04_pos_split_payment_creates_multi_leg_payments_multi_debit_je_session_buckets_and_rolls_back_on_lock(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $register = PosRegister::firstOrCreate(
            ['code' => 'REG-P0-TEST'],
            ['name' => 'POS P0 Test Register', 'is_active' => true]
        );
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->admin->id,
            'opening_balance' => 500.00,
            'expected_cash_balance' => 500.00,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        // 1. Mismatched split total must fail cleanly with 422
        $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'customer_name' => 'Split Mismatch',
            'customer_phone' => '01777778888',
            'order_status' => 'delivered',
            'payment_method' => 'split',
            'payment_status' => 'paid',
            'payments' => [
                ['method' => 'cash', 'amount' => 300.00],
                ['method' => 'credit_card', 'amount' => 500.00],
            ],
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(422);

        // 2. Valid 3-way split (300 cash + 500 card + 200 mobile_money = 1000)
        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'customer_name' => 'Split Tender VIP',
            'customer_phone' => '01788889999',
            'order_status' => 'delivered',
            'payment_method' => 'split',
            'payment_status' => 'paid',
            'payments' => [
                ['method' => 'cash', 'amount' => 300.00],
                ['method' => 'credit_card', 'amount' => 500.00],
                ['method' => 'mobile_money', 'amount' => 200.00],
            ],
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $order = Order::with('payments')->findOrFail($posRes->json('order.id'));
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals(3, $order->payments->count());

        // Check GL lines: 1010=+300, 1020=+500, 1030=+200, 4020=-1000
        $this->assertEquals(300.00, $this->accountDeltaForOrderTree($order, '1010'));
        $this->assertEquals(500.00, $this->accountDeltaForOrderTree($order, '1020'));
        $this->assertEquals(200.00, $this->accountDeltaForOrderTree($order, '1030'));
        $this->assertEquals(-1000.00, $this->accountDeltaForOrderTree($order, '4020'));

        // Check POS register session buckets & expected cash (500 + 300 = 800)
        $session->refresh();
        $this->assertEquals(300.00, round((float) $session->cash_sales_amount, 2));
        $this->assertEquals(500.00, round((float) $session->card_sales_amount, 2));
        $this->assertEquals(200.00, round((float) $session->mobile_sales_amount, 2));
        $this->assertEquals(800.00, round((float) $session->expected_cash_balance, 2));

        // 3. Closed period rollback on POS checkout must NOT swallow exception and must rollback stock & session
        $this->lockCurrentAccountingPeriod();
        $ordersBefore = Order::count();
        $stockBefore = (int) $this->product->fresh()->stock_quantity;

        $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'customer_name' => 'Locked Period POS',
            'customer_phone' => '01799990000',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->assertEquals($ordersBefore, Order::count());
        $this->assertEquals($stockBefore, (int) $this->product->fresh()->stock_quantity);
        $session->refresh();
        $this->assertEquals(300.00, round((float) $session->cash_sales_amount, 2));
        $this->assertEquals(800.00, round((float) $session->expected_cash_balance, 2));
    }

    public function test_f05_cancelled_return_blocks_receiving_qc_duplicate_qc_and_direct_model_mutation(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $res = $this->postJson('/api/admin/orders', $this->adminOrderPayload([
            'customer_name' => 'Return Cancel Guard Customer',
            'order_status' => 'delivered',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ]))->assertStatus(201);

        $order = Order::with('items')->findOrFail($res->json('order.id'));
        $item = $order->items->first();
        $returnService = app(OrderReturnService::class);

        // 1. Cancel return then verify receive, QC, and direct Eloquent status mutation all fail
        $cancelledRet = $returnService->createReturn($order, [
            'return_type' => 'customer_return',
            'return_reason' => 'Changed mind',
            'items' => [['order_item_id' => $item->id, 'quantity_returned' => 1]],
        ], $this->admin);

        $this->postJson("/api/admin/returns/{$cancelledRet->id}/cancel", ['reason' => 'Cancel before receipt'])
            ->assertStatus(200);

        $this->postJson("/api/admin/returns/{$cancelledRet->id}/receive")->assertStatus(422);
        $this->postJson("/api/admin/returns/{$cancelledRet->id}/qc", [
            'items' => [
                [
                    'id' => $cancelledRet->items()->first()->id,
                    'condition' => 'good',
                    'disposition' => 'restock_sellable',
                    'restocked_quantity' => 1,
                ],
            ],
        ])->assertStatus(422);

        $threw = false;
        try {
            $cancelledRet->fresh()->update(['status' => 'received']);
        } catch (LogicException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Cancelled OrderReturn model update must throw LogicException.');

        // 2. Duplicate receive, empty QC, and duplicate QC on active return fail with 422
        $activeRet = $returnService->createReturn($order, [
            'return_type' => 'customer_return',
            'return_reason' => 'Actual return',
            'items' => [['order_item_id' => $item->id, 'quantity_returned' => 1]],
        ], $this->admin);
        $activeRetItemId = $activeRet->items()->first()->id;

        $this->postJson("/api/admin/returns/{$activeRet->id}/receive")->assertStatus(200);
        $this->postJson("/api/admin/returns/{$activeRet->id}/receive")->assertStatus(422);

        // Empty QC items payload rejected
        $this->postJson("/api/admin/returns/{$activeRet->id}/qc", ['items' => []])->assertStatus(422);

        // Valid QC once succeeds, repeat QC rejected
        $this->postJson("/api/admin/returns/{$activeRet->id}/qc", [
            'items' => [
                [
                    'id' => $activeRetItemId,
                    'condition' => 'good',
                    'disposition' => 'restock_sellable',
                    'restocked_quantity' => 1,
                ],
            ],
        ])->assertStatus(200);

        $this->postJson("/api/admin/returns/{$activeRet->id}/qc", [
            'items' => [
                [
                    'id' => $activeRetItemId,
                    'condition' => 'good',
                    'disposition' => 'restock_sellable',
                    'restocked_quantity' => 1,
                ],
            ],
        ])->assertStatus(422);
    }

    public function test_rbac_unprivileged_and_inactive_staff_blocked_from_financial_endpoints(): void
    {
        $inactiveAdmin = User::factory()->create([
            'role' => 'admin',
            'status' => 'suspended',
        ]);

        foreach ([$this->customer, $inactiveAdmin] as $unauthorizedUser) {
            Sanctum::actingAs($unauthorizedUser);

            $this->postJson('/api/admin/orders', $this->adminOrderPayload())->assertStatus(403);

            $this->postJson('/api/admin/pos/checkout', [
                'customer_name' => 'Forbidden POS',
                'customer_phone' => '01700000000',
                'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            ])->assertStatus(403);

            $this->postJson('/api/admin/returns/1/receive')->assertStatus(403);
            $this->postJson('/api/admin/accounting/reconciliation/courier-settlement', [])->assertStatus(403);
        }
    }
}
