<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConversionDispatch;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\OrderTimelineEvent;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\RefundAdjustment;
use App\Models\SalesInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase1OrderDetailEnrichmentTest extends TestCase
{
    use DatabaseTransactions;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::firstOrCreate(
            ['slug' => 'phase1-detail-cat'],
            ['name' => 'Phase 1 Detail Category', 'is_active' => true]
        );

        $this->product = Product::create([
            'name' => 'Phase 1 Pod Kit ' . uniqid(),
            'slug' => 'p1-pod-' . uniqid(),
            'sku' => 'P1-SKU-' . strtoupper(Str::random(5)),
            'category_id' => $category->id,
            'price' => 300.00,
            'cost_price' => 150.00,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);
    }

    public function test_store_credit_order_and_invoice_distinguish_gross_credit_and_net_collectible(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);

        $customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'customer_id' => 'CUS-' . rand(20000, 99999),
        ]);

        // Reproduces real Order #500 scenario: Subtotal 300 + Shipping 60 - Store Credit 300 = Total 60
        $order = Order::create([
            'order_number' => 'ORD-P1-SC-' . strtoupper(Str::random(6)),
            'user_id' => $customer->id,
            'customer_name' => 'Tareq Mahmud',
            'customer_email' => 'tareq-' . uniqid() . '@example.com',
            'customer_phone' => '017' . rand(10000000, 99999999),
            'shipping_address' => [
                'full_name' => 'Tareq Mahmud',
                'address_line1' => 'House 10, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'subtotal' => 300.00,
            'discount_amount' => 0.00,
            'shipping_amount' => 60.00,
            'tax_amount' => 0.00,
            'store_credit_amount' => 300.00,
            'total_amount' => 60.00,
            'cogs_amount' => 150.00,
            'gross_profit' => 150.00,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'quantity' => 1,
            'unit_price' => 300.00,
            'original_unit_price' => 320.00,
            'is_price_overridden' => true,
            'override_reason' => 'VIP seasonal pricing',
            'cogs_unit_cost' => 150.00,
            'cogs_total' => 150.00,
            'gross_profit' => 150.00,
            'total_price' => 300.00,
            'net_total' => 300.00,
        ]);

        $invoice = SalesInvoice::create([
            'invoice_number' => 'INV-P1-' . strtoupper(Str::random(6)),
            'order_id' => $order->id,
            'status' => SalesInvoice::STATUS_ISSUED,
            'order_number_snapshot' => $order->order_number,
            'order_source' => 'online',
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'shipping_address' => $order->shipping_address,
            'billing_address' => $order->shipping_address,
            'subtotal' => 300.00,
            'discount_amount' => 0.00,
            'tax_amount' => 0.00,
            'shipping_amount' => 60.00,
            'total_amount' => 60.00,
            'currency' => 'BDT',
            'payment_status_snapshot' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'issued_at' => now(),
        ]);

        $showRes = $this->getJson("/api/admin/orders/{$order->id}")->assertOk();

        $this->assertEquals(300.00, (float) $showRes->json('financial_summary.subtotal'));
        $this->assertEquals(60.00, (float) $showRes->json('financial_summary.shipping_amount'));
        $this->assertEquals(300.00, (float) $showRes->json('financial_summary.store_credit_amount'));
        $this->assertEquals(360.00, (float) $showRes->json('financial_summary.gross_total'));
        $this->assertEquals(60.00, (float) $showRes->json('financial_summary.net_total'));
        $this->assertEquals(60.00, (float) $showRes->json('financial_summary.effective_collectible_total'));
        $this->assertEquals(0.00, (float) $showRes->json('financial_summary.paid_amount'));
        $this->assertEquals(0.00, (float) $showRes->json('financial_summary.refunded_amount'));
        $this->assertEquals(60.00, (float) $showRes->json('financial_summary.outstanding_balance'));
        $this->assertEquals(360.00, (float) $showRes->json('gross_total'));
        $this->assertEquals(60.00, (float) $showRes->json('outstanding_balance'));
        $this->assertTrue((bool) $showRes->json('items.0.is_price_overridden'));
        $this->assertEquals(320.00, (float) $showRes->json('items.0.original_unit_price'));

        // Confirm historical DB record remains untouched
        $this->assertEquals(60.00, (float) $order->fresh()->total_amount);

        // Invoice payload parity
        $invRes = $this->getJson("/api/admin/sales/invoice/{$order->id}")->assertOk();
        $invRes->assertJsonPath('invoice_number', $invoice->invoice_number);
        $this->assertEquals(300.00, (float) $invRes->json('financials.subtotal'));
        $this->assertEquals(60.00, (float) $invRes->json('financials.shipping_amount'));
        $this->assertEquals(300.00, (float) $invRes->json('financials.store_credit_amount'));
        $this->assertEquals(360.00, (float) $invRes->json('financials.gross_total'));
        $this->assertEquals(60.00, (float) $invRes->json('financials.total_amount'));
        $this->assertEquals(60.00, (float) $invRes->json('financials.outstanding_balance'));
    }

    public function test_partial_payment_non_cash_waiver_refund_and_cancelled_balance_accuracy(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);

        $order = Order::create([
            'order_number' => 'ORD-P1-FIN-' . strtoupper(Str::random(6)),
            'customer_name' => 'Karim Rahman',
            'customer_email' => 'karim-' . uniqid() . '@example.com',
            'customer_phone' => '018' . rand(10000000, 99999999),
            'shipping_address' => ['address_line1' => 'Mirpur', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 1000.00,
            'discount_amount' => 100.00,
            'shipping_amount' => 60.00,
            'tax_amount' => 40.00,
            'store_credit_amount' => 0.00,
            'total_amount' => 1000.00,
            'non_cash_credited_amount' => 250.00,
            'amount_refunded' => 100.00,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'partially_paid',
            'order_status' => 'delivered',
        ]);

        OrderPayment::create([
            'order_id' => $order->id,
            'payment_number' => 'PAY-P1-' . strtoupper(Str::random(6)),
            'payment_method' => 'cash_on_delivery',
            'provider' => 'manual',
            'transaction_id' => 'COD-REF-1',
            'amount' => 400.00,
            'currency' => 'BDT',
            'status' => 'completed',
            'type' => 'partial_payment',
            'collected_at' => now(),
            'created_by_user_id' => $admin->id,
        ]);

        $res = $this->getJson("/api/admin/orders/{$order->id}")->assertOk();
        $this->assertEquals(1000.00, (float) $res->json('financial_summary.gross_total'));
        $this->assertEquals(250.00, (float) $res->json('financial_summary.non_cash_credited_amount'));
        $this->assertEquals(750.00, (float) $res->json('financial_summary.effective_collectible_total'));
        $this->assertEquals(400.00, (float) $res->json('financial_summary.paid_amount'));
        $this->assertEquals(100.00, (float) $res->json('financial_summary.refunded_amount'));
        $this->assertEquals(300.00, (float) $res->json('financial_summary.net_collected_amount'));
        $this->assertEquals(350.00, (float) $res->json('financial_summary.outstanding_balance'));
        $this->assertEquals(300.00, (float) $res->json('financial_summary.remaining_monetary_refundable'));
        $this->assertSame([], $res->json('valid_transitions')); // delivered is terminal

        // Cancelled unpaid order must show 0.00 outstanding collectible
        $cancelled = Order::create([
            'order_number' => 'ORD-P1-CAN-' . strtoupper(Str::random(6)),
            'customer_name' => 'Cancelled Buyer',
            'customer_email' => 'can-' . uniqid() . '@example.com',
            'shipping_address' => ['address_line1' => 'Uttara', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 500.00,
            'total_amount' => 500.00,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'cancelled',
        ]);

        $canRes = $this->getJson("/api/admin/orders/{$cancelled->id}")->assertOk();
        $this->assertEquals(0.00, (float) $canRes->json('financial_summary.outstanding_balance'));
    }

    public function test_show_enriches_customer_history_risk_timeline_readonly_and_pos_relations(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);

        $phone = '019' . rand(10000000, 99999999);
        Order::create([
            'order_number' => 'ORD-HIST-1-' . strtoupper(Str::random(5)),
            'customer_name' => 'Repeat Risk Buyer',
            'customer_email' => 'repeat@example.com',
            'customer_phone' => $phone,
            'shipping_address' => ['address_line1' => 'Gulshan', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 400,
            'total_amount' => 400,
            'order_status' => 'cancelled',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
        ]);
        Order::create([
            'order_number' => 'ORD-HIST-2-' . strtoupper(Str::random(5)),
            'customer_name' => 'Repeat Risk Buyer',
            'customer_email' => 'repeat@example.com',
            'customer_phone' => $phone,
            'shipping_address' => ['address_line1' => 'Gulshan', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 400,
            'total_amount' => 400,
            'order_status' => 'returned',
            'payment_status' => 'refunded',
            'payment_method' => 'cash_on_delivery',
        ]);

        $register = PosRegister::firstOrCreate(
            ['code' => 'REG-P1-' . strtoupper(Str::random(4))],
            ['name' => 'Flagship Register 1', 'is_active' => true]
        );
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $admin->id,
            'opening_cash' => 1000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $order = Order::create([
            'order_number' => 'ORD-P1-POS-' . strtoupper(Str::random(5)),
            'order_source' => 'pos',
            'pos_register_session_id' => $session->id,
            'cashier_user_id' => $admin->id,
            'customer_name' => 'Repeat Risk Buyer',
            'customer_email' => 'repeat@example.com',
            'customer_phone' => $phone,
            'shipping_address' => ['address_line1' => 'Gulshan', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 500,
            'total_amount' => 500,
            'order_status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
        ]);

        $ret = OrderReturn::create([
            'return_number' => 'RET-P1-' . strtoupper(Str::random(5)),
            'order_id' => $order->id,
            'return_type' => 'customer_return',
            'status' => 'initiated',
        ]);
        OrderReturnItem::create([
            'order_return_id' => $ret->id,
            'product_id' => $this->product->id,
            'quantity_returned' => 1,
            'unit_price' => 300,
        ]);

        $res = $this->getJson("/api/admin/orders/{$order->id}")->assertOk();

        $res->assertJsonPath('risk_level', 'high');
        $res->assertJsonPath('fraud_score', 85);
        $res->assertJsonPath('customer_order_count', 3);
        $res->assertJsonPath('customer_return_count', 2);
        $res->assertJsonPath('valid_transitions', ['confirmed', 'processing', 'cancelled']);
        $res->assertJsonPath('pos_register_session.pos_register.name', 'Flagship Register 1');
        $res->assertJsonPath('cashier_user.name', $admin->name);
        $this->assertNotEmpty($res->json('returns.0.items'));
        $this->assertNotEmpty($res->json('timeline_events'));
        // Verify GET /show remained read-only and did NOT insert rows into order_timeline_events
        $this->assertSame(0, OrderTimelineEvent::where('order_id', $order->id)->count());
    }

    public function test_permission_gating_restricts_ip_telemetry_financial_cogs_and_customer_profile(): void
    {
        $customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
            'customer_id' => 'CUS-' . rand(20000, 99999),
        ]);

        $order = Order::create([
            'order_number' => 'ORD-P1-SEC-' . strtoupper(Str::random(6)),
            'user_id' => $customer->id,
            'customer_name' => 'Sensitive Customer',
            'customer_email' => 'sensitive-' . uniqid() . '@example.com',
            'customer_phone' => '017' . rand(10000000, 99999999),
            'shipping_address' => ['address_line1' => 'Dhanmondi', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 600.00,
            'total_amount' => 600.00,
            'cogs_amount' => 250.00,
            'gross_profit' => 350.00,
            'order_status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'ip_address' => '103.99.88.77',
            'telemetry_session_id' => 'sess_secret_001',
            'ga_client_id' => '998877.1700000001',
            'ga_session_id' => '1700000999',
            'fbp' => 'fb.1.1700000001.123456',
            'analytics_consent' => true,
            'marketing_consent' => true,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'quantity' => 2,
            'unit_price' => 300.00,
            'cogs_unit_cost' => 125.00,
            'cogs_total' => 250.00,
            'gross_profit' => 350.00,
            'total_price' => 600.00,
        ]);

        ConversionDispatch::create([
            'order_id' => $order->id,
            'provider' => ConversionDispatch::PROVIDER_GA4_MP,
            'event_name' => ConversionDispatch::EVENT_PURCHASE,
            'idempotency_key' => 'ga4_mp:p1:' . $order->id,
            'event_id' => 'purchase_' . $order->order_number,
            'status' => ConversionDispatch::STATUS_SENT,
            'attempts' => 1,
        ]);

        $je = JournalEntry::create([
            'entry_number' => 'JE-P1-' . strtoupper(Str::random(5)),
            'entry_date' => now()->toDateString(),
            'narration' => 'P1 Adj JE',
            'status' => 'posted',
            'created_by_user_id' => $customer->id,
        ]);

        RefundAdjustment::create([
            'adjustment_number' => 'ADJ-P1-' . strtoupper(Str::random(5)),
            'status' => 'issued',
            'category' => 'price_adjustment',
            'settlement_channel' => 'cash',
            'order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'order_total_snapshot' => 600.00,
            'eligible_balance_snapshot' => 600.00,
            'adjustment_amount' => 50.00,
            'currency' => 'BDT',
            'reason' => 'Goodwill',
            'journal_entry_id' => $je->id,
        ]);

        // 1. Minimal orders.view staff: allowed core order & A4 conversion diagnostics, NO IP/GA/COGS/User/GL
        $viewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view'],
        ]);
        Sanctum::actingAs($viewer, ['admin:access']);
        $viewRes = $this->getJson("/api/admin/orders/{$order->id}")->assertOk();

        $viewPayload = $viewRes->json();
        $this->assertArrayNotHasKey('ip_address', $viewPayload);
        $this->assertArrayNotHasKey('telemetry_session_id', $viewPayload);
        $this->assertArrayNotHasKey('ga_client_id', $viewPayload);
        $this->assertArrayNotHasKey('ga_session_id', $viewPayload);
        $this->assertArrayNotHasKey('cogs_amount', $viewPayload);
        $this->assertArrayNotHasKey('gross_profit', $viewPayload);
        $this->assertArrayNotHasKey('financial_diagnostics', $viewPayload);
        $this->assertArrayNotHasKey('user', $viewPayload);
        $this->assertArrayNotHasKey('cogs_unit_cost', $viewPayload['items'][0]);
        $this->assertArrayNotHasKey('journal_entry', $viewPayload['adjustments'][0]);
        $this->assertSame([], $viewPayload['valid_transitions']);
        $this->assertTrue((bool) $viewPayload['has_fbp']);
        $this->assertSame('fb.••••3456', $viewPayload['fbp']);
        $this->assertArrayNotHasKey('request_payload', $viewPayload['conversion_dispatches'][0]);

        // 2. security.ip_block + orders.view: unlocks ip_address only
        $secStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view', 'security.ip_block'],
        ]);
        Sanctum::actingAs($secStaff, ['admin:access']);
        $secPayload = $this->getJson("/api/admin/orders/{$order->id}")->assertOk()->json();
        $this->assertSame('103.99.88.77', $secPayload['ip_address']);
        $this->assertArrayNotHasKey('ga_client_id', $secPayload);
        $this->assertArrayNotHasKey('financial_diagnostics', $secPayload);

        // 3. orders.view + analytics.view: unlocks telemetry IDs & IP
        $analyst = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view', 'analytics.view'],
        ]);
        Sanctum::actingAs($analyst, ['admin:access']);
        $anaPayload = $this->getJson("/api/admin/orders/{$order->id}")->assertOk()->json();
        $this->assertSame('103.99.88.77', $anaPayload['ip_address']);
        $this->assertSame('sess_secret_001', $anaPayload['telemetry_session_id']);
        $this->assertSame('998877.1700000001', $anaPayload['ga_client_id']);
        $this->assertArrayNotHasKey('financial_diagnostics', $anaPayload);

        // 4. orders.view + finance.drilldown + accounting.view + customers.view: unlocks COGS/GL/Customer
        $finStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view', 'finance.drilldown', 'accounting.view', 'customers.view'],
        ]);
        Sanctum::actingAs($finStaff, ['admin:access']);
        $finPayload = $this->getJson("/api/admin/orders/{$order->id}")->assertOk()->json();
        $this->assertEquals(250.00, (float) $finPayload['financial_diagnostics']['cogs_amount']);
        $this->assertEquals(350.00, (float) $finPayload['financial_diagnostics']['gross_profit']);
        $this->assertEquals(125.00, (float) $finPayload['items'][0]['cogs_unit_cost']);
        $this->assertSame($je->entry_number, $finPayload['adjustments'][0]['journal_entry']['entry_number']);
        $this->assertSame($customer->customer_id, $finPayload['user']['customer_id']);
        $this->assertArrayNotHasKey('password', $finPayload['user']);
    }
}
