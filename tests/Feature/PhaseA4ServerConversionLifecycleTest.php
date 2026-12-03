<?php

namespace Tests\Feature;

use App\Jobs\DispatchServerConversionJob;
use App\Models\Category;
use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\OrderReturnService;
use App\Services\RefundAdjustmentService;
use App\Services\StoreCreditService;
use App\Services\Tracking\ConversionDispatcherService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhaseA4ServerConversionLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private function seedEnabledIntegrations(): void
    {
        Integration::updateOrCreate(
            ['provider' => 'ga4'],
            [
                'name' => 'Google Analytics 4 (GA4)',
                'category' => 'analytics',
                'is_enabled' => true,
                'is_test_mode' => false,
                'credentials' => [
                    'measurement_id' => 'G-A4LIFECYCLE',
                    'api_secret' => 'ga4_secret_token_a4',
                ],
                'settings' => ['debug_mode' => false],
            ]
        );

        Integration::updateOrCreate(
            ['provider' => 'meta_pixel'],
            [
                'name' => 'Meta Pixel',
                'category' => 'analytics',
                'is_enabled' => true,
                'is_test_mode' => false,
                'credentials' => [
                    'pixel_id' => '1806216353748383',
                    'access_token' => 'meta_access_token_a4',
                ],
                'settings' => [],
            ]
        );
    }

    private function createProduct(float $price = 1200.00): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'a4-lifecycle-cat'],
            ['name' => 'Phase A4 Lifecycle Category']
        );

        return Product::create([
            'name' => 'A4 Test Serum',
            'slug' => 'a4-serum-' . uniqid(),
            'sku' => 'A4SRM-' . uniqid(),
            'price' => $price,
            'cost_price' => 500.00,
            'stock_quantity' => 50,
            'description' => 'Phase A4 test product',
            'category_id' => $category->id,
            'is_active' => true,
        ]);
    }

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);
    }

    public function test_cod_lifecycle_separates_order_placed_from_paid_purchase_without_duplicates(): void
    {
        $this->seedEnabledIntegrations();
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        $product = $this->createProduct(1500.00);
        $admin = $this->createAdmin();

        // 1. Storefront COD order placement emits order_placed ONLY (never purchase)
        $placeRes = $this->postJson('/api/orders', [
            'customer_name' => 'Farhana Kabir',
            'customer_email' => 'farhana.' . uniqid() . '@example.com',
            'customer_phone' => '01755667788',
            'shipping_address' => [
                'address_line1' => 'House 12, Road 4, Dhanmondi',
                'city' => 'Dhaka',
                'postal_code' => '1209',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '987654321.1700000100',
            'ga_session_id' => '1700000200',
            'fbp' => 'fb.1.1700000100.11223344',
            'fbclid' => 'fbclid_cod_test',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $placeRes->assertStatus(201);
        $orderId = (int) $placeRes->json('order.id');
        $orderNumber = (string) $placeRes->json('order.order_number');
        $this->assertSame("order_placed_{$orderNumber}", $placeRes->json('order.event_id'));

        $dispatches = ConversionDispatch::where('order_id', $orderId)->get();
        $this->assertCount(2, $dispatches);
        $this->assertSame(['order_placed', 'order_placed'], $dispatches->pluck('event_name')->all());
        $this->assertSame(['sent', 'sent'], $dispatches->pluck('status')->all());

        // 2. Collecting COD payment via Admin transitions unpaid -> paid and emits Purchase ONCE
        Sanctum::actingAs($admin, ['admin:access']);
        $payRes = $this->postJson("/api/admin/orders/{$orderId}/payments", [
            'notes' => 'COD delivered and collected',
        ]);
        $payRes->assertOk();

        $purchaseDispatches = ConversionDispatch::where('order_id', $orderId)
            ->where('event_name', ConversionDispatch::EVENT_PURCHASE)
            ->get();
        $this->assertCount(2, $purchaseDispatches);
        $this->assertSame(['sent', 'sent'], $purchaseDispatches->pluck('status')->all());

        // Repeat payment recalculation does NOT generate duplicate Purchase dispatches
        $order = Order::findOrFail($orderId);
        $order->recalculatePaymentStatus();
        $this->assertSame(
            2,
            ConversionDispatch::where('order_id', $orderId)->where('event_name', ConversionDispatch::EVENT_PURCHASE)->count()
        );
    }

    public function test_zero_value_store_credit_order_emits_purchase_immediately(): void
    {
        $this->seedEnabledIntegrations();
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        $product = $this->createProduct(1000.00);
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        StoreCreditService::credit($customer, 5000.00, 'Phase A4 test wallet');

        Sanctum::actingAs($customer, ['customer:access']);
        $res = $this->postJson('/api/orders', [
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '01799887766',
            'shipping_address' => [
                'address_line1' => 'Banani Road 11',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'use_store_credit' => true,
            'analytics_consent' => true,
            'marketing_consent' => false,
            'ga_client_id' => '555666777.1700000500',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $res->assertStatus(201);
        $orderId = (int) $res->json('order.id');
        $order = Order::findOrFail($orderId);
        $this->assertSame('paid', $order->payment_status);

        $ga4Purchase = ConversionDispatch::where('order_id', $orderId)
            ->where('provider', ConversionDispatch::PROVIDER_GA4_MP)
            ->firstOrFail();
        $metaPurchase = ConversionDispatch::where('order_id', $orderId)
            ->where('provider', ConversionDispatch::PROVIDER_META_CAPI)
            ->firstOrFail();

        $this->assertSame(ConversionDispatch::EVENT_PURCHASE, $ga4Purchase->event_name);
        $this->assertSame(ConversionDispatch::STATUS_SENT, $ga4Purchase->status);
        // marketing_consent=false -> Meta is explicitly skipped_no_consent
        $this->assertSame(ConversionDispatch::STATUS_SKIPPED_NO_CONSENT, $metaPurchase->status);
    }

    public function test_unpaid_cancellation_and_zero_collection_rto_never_emit_ga4_refund(): void
    {
        $this->seedEnabledIntegrations();
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        $product = $this->createProduct(1100.00);
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        Sanctum::actingAs($customer, ['customer:access']);

        // 1. Customer cancels unpaid COD order -> emits order_cancelled, NEVER refund
        $res1 = $this->postJson('/api/orders', [
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '01611223344',
            'shipping_address' => [
                'address_line1' => 'Mirpur 10',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '321321321.1700000700',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $order1 = Order::findOrFail((int) $res1->json('order.id'));
        $this->postJson("/api/orders/{$order1->order_number}/cancel")->assertOk();

        $this->assertSame(0, ConversionDispatch::where('order_id', $order1->id)->where('event_name', ConversionDispatch::EVENT_REFUND)->count());
        $this->assertSame(
            2,
            ConversionDispatch::where('order_id', $order1->id)->where('event_name', ConversionDispatch::EVENT_ORDER_CANCELLED)->count()
        );

        // 2. Courier RTO on unpaid COD order -> emits delivery_failed, NEVER refund
        $res2 = $this->postJson('/api/orders', [
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '01611223344',
            'shipping_address' => [
                'address_line1' => 'Uttara Sector 7',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '654654654.1700000800',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $order2 = Order::findOrFail((int) $res2->json('order.id'));
        $order2->update(['order_status' => 'shipped']);
        $shipment = Shipment::create([
            'order_id' => $order2->id,
            'provider' => 'steadfast',
            'tracking_code' => 'SF-' . uniqid(),
            'status' => 'in_transit',
            'recipient_name' => $customer->name,
            'recipient_phone' => '01611223344',
            'recipient_address' => 'Uttara Sector 7, Dhaka',
            'cod_amount' => (float) $order2->total_amount,
            'courier_charge' => 60.00,
        ]);

        app(OrderReturnService::class)->handleCourierRtoEvent($shipment, [
            'collected_amount' => 0,
            'reason' => 'Customer unreachable',
        ]);

        $this->assertSame(0, ConversionDispatch::where('order_id', $order2->id)->where('event_name', ConversionDispatch::EVENT_REFUND)->count());
        $this->assertSame(
            2,
            ConversionDispatch::where('order_id', $order2->id)->where('event_name', ConversionDispatch::EVENT_DELIVERY_FAILED)->count()
        );
    }

    public function test_refund_adjustment_emits_ga4_refund_only_for_realized_cash_or_store_credit_not_waivers_or_reversals(): void
    {
        $this->seedEnabledIntegrations();
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        $product = $this->createProduct(2000.00);
        $admin = $this->createAdmin();
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        Sanctum::actingAs($customer, ['customer:access']);

        // Paid COD order (total >= 2000 + shipping)
        $orderRes = $this->postJson('/api/orders', [
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '01911223344',
            'shipping_address' => [
                'address_line1' => 'Gulshan 2',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'analytics_consent' => true,
            'marketing_consent' => false,
            'ga_client_id' => '777888999.1700000900',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $order = Order::findOrFail((int) $orderRes->json('order.id'));

        // Unpaid order gets a receivable_credit waiver -> MUST NOT emit GA4 refund
        $adjService = app(RefundAdjustmentService::class);
        $waiver = $adjService->createAndIssue($order, [
            'category' => 'price_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 150.00,
            'reason' => 'Unpaid goodwill waiver',
        ], $admin);
        $this->assertSame('issued', $waiver->status);
        $this->assertSame(0, ConversionDispatch::where('order_id', $order->id)->where('event_name', ConversionDispatch::EVENT_REFUND)->count());

        // Collect remaining payment so order is paid
        Sanctum::actingAs($admin, ['admin:access']);
        $this->postJson("/api/admin/orders/{$order->id}/payments", [])->assertOk();
        $order->refresh();

        // Realized bank partial refund -> emits GA4 refund of exact 300.00
        $cashAdj = $adjService->createAndIssue($order, [
            'category' => 'price_adjustment',
            'settlement_channel' => 'bank_transfer',
            'adjustment_amount' => 300.00,
            'reason' => 'Packaging damage partial refund',
        ], $admin);

        $cashDispatch = ConversionDispatch::where('refund_adjustment_id', $cashAdj->id)->firstOrFail();
        $this->assertSame(ConversionDispatch::EVENT_REFUND, $cashDispatch->event_name);
        $this->assertSame(ConversionDispatch::STATUS_SENT, $cashDispatch->status);
        $this->assertSame(300.0, (float) $cashDispatch->value);

        // Realized store credit refund -> verifies store_credit_transaction_id is present & emits GA4 refund of 200.00
        $creditAdj = $adjService->createAndIssue($order->fresh(), [
            'category' => 'price_adjustment',
            'settlement_channel' => 'store_credit',
            'adjustment_amount' => 200.00,
            'reason' => 'Wallet adjustment',
        ], $admin);
        $this->assertNotNull($creditAdj->store_credit_transaction_id);

        $creditDispatch = ConversionDispatch::where('refund_adjustment_id', $creditAdj->id)->firstOrFail();
        $this->assertSame(ConversionDispatch::STATUS_SENT, $creditDispatch->status);
        $this->assertSame(200.0, (float) $creditDispatch->value);

        // Accounting reversal of cashAdj must NOT emit any additional refund dispatch
        $adjService->reverse($cashAdj, 'Mistaken entry reversal', $admin);
        $this->assertSame(
            2,
            ConversionDispatch::where('order_id', $order->id)->where('event_name', ConversionDispatch::EVENT_REFUND)->count()
        );
    }

    public function test_atomic_claim_and_recovery_command_handle_stale_and_retryable_dispatches_without_duplicates(): void
    {
        $this->seedEnabledIntegrations();
        $product = $this->createProduct(1000.00);
        Queue::fake();

        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::sequence()
                ->push('Rate limited', 429)
                ->push('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        $orderRes = $this->postJson('/api/orders', [
            'customer_name' => 'Recovery User',
            'customer_email' => 'rec.' . uniqid() . '@example.com',
            'customer_phone' => '01888990011',
            'shipping_address' => [
                'address_line1' => 'Bashundhara R/A',
                'city' => 'Dhaka',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '444555666.1700000950',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $orderId = (int) $orderRes->json('order.id');
        Queue::assertPushedOn('tracking', DispatchServerConversionJob::class);

        $ga4Dispatch = ConversionDispatch::where('order_id', $orderId)
            ->where('provider', ConversionDispatch::PROVIDER_GA4_MP)
            ->firstOrFail();
        $metaDispatch = ConversionDispatch::where('order_id', $orderId)
            ->where('provider', ConversionDispatch::PROVIDER_META_CAPI)
            ->firstOrFail();

        $dispatcher = app(ConversionDispatcherService::class);

        // First GA4 attempt gets 429 -> failed with future next_retry_at
        $attempt1 = $dispatcher->processDispatch($ga4Dispatch->id);
        $this->assertSame(ConversionDispatch::STATUS_FAILED, $attempt1->status);
        $this->assertSame(1, $attempt1->attempts);
        $this->assertNotNull($attempt1->next_retry_at);

        // Future retry + fresh (<2m) pending metaDispatch are NOT picked up prematurely by recovery
        $dispatcher->recoverPendingAndRetryable();
        $this->assertSame(ConversionDispatch::STATUS_FAILED, $ga4Dispatch->fresh()->status);
        $this->assertSame(ConversionDispatch::STATUS_PENDING, $metaDispatch->fresh()->status);
        $this->assertSame(1, $ga4Dispatch->fresh()->attempts);
        $this->assertSame(0, $metaDispatch->fresh()->attempts);

        // Simulate retry window reached for GA4 AND worker-down stale pending (>2m) for Meta
        $ga4Dispatch->update(['next_retry_at' => now()->subSeconds(5)]);
        ConversionDispatch::where('id', $metaDispatch->id)->update(['created_at' => now()->subMinutes(3)]);

        $this->artisan('analytics:retry-conversions')->assertSuccessful();

        $ga4Dispatch->refresh();
        $metaDispatch->refresh();
        $this->assertSame(ConversionDispatch::STATUS_SENT, $ga4Dispatch->status);
        $this->assertSame(ConversionDispatch::STATUS_SENT, $metaDispatch->status);

        // Re-claiming already-sent dispatch returns null (zero duplicate external events)
        $this->assertNull($dispatcher->processDispatch($ga4Dispatch->id));
    }
}
