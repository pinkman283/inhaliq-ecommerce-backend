<?php

namespace Tests\Unit;

use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Tracking\Ga4MeasurementProtocolService;
use App\Services\Tracking\MetaConversionsApiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseA4ConversionClientsTest extends TestCase
{
    use DatabaseTransactions;

    private function makeOrder(array $overrides = []): Order
    {
        $order = new Order(array_merge([
            'order_number' => 'ORD-A4-TEST-100',
            'customer_name' => 'Amina Rahman',
            'customer_email' => 'amina@example.com',
            'customer_phone' => '01712345678',
            'shipping_address' => ['city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 1500.00,
            'shipping_amount' => 80.00,
            'tax_amount' => 0.00,
            'discount_amount' => 100.00,
            'total_amount' => 1480.00,
            'coupon_code' => 'EID100',
            'source_domain' => 'inhaliq.com',
            'landing_page' => '/products/serum',
            'ip_address' => '103.10.20.30',
            'ga_client_id' => '1234567890.1700000123',
            'ga_session_id' => '1700000999',
            'fbp' => 'fb.1.1700000123.555666777',
            'fbclid' => 'fbclid_abc_123',
            'analytics_consent' => true,
            'marketing_consent' => true,
        ], $overrides));

        $item = new OrderItem([
            'product_id' => 42,
            'product_name' => 'Glow Serum',
            'variant_name' => '30ml',
            'unit_price' => 1500.00,
            'quantity' => 1,
        ]);
        $order->setRelation('items', collect([$item]));

        return $order;
    }

    public function test_ga4_mp_builds_zero_pii_payload_and_switches_debug_vs_live_endpoints(): void
    {
        Http::fake([
            'https://www.google-analytics.com/debug/mp/collect*' => Http::response([
                'validationMessages' => [
                    ['description' => 'Invalid currency format', 'validationCode' => 'VALUE_INVALID'],
                ],
            ], 200),
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $ga4Integration = new Integration([
            'provider' => 'ga4',
            'is_enabled' => true,
            'is_test_mode' => false,
            'credentials' => [
                'measurement_id' => 'G-A4TEST123',
                'api_secret' => 'super_secret_ga4_token',
            ],
            'settings' => ['debug_mode' => false],
        ]);

        $service = new Ga4MeasurementProtocolService();
        $order = $this->makeOrder();

        // 1. Live Purchase dispatch
        $res = $service->sendOrderEvent($order, ConversionDispatch::EVENT_PURCHASE, 'purchase_ORD-A4-TEST-100', [], $ga4Integration);
        $this->assertTrue($res['ok']);
        $this->assertSame(204, $res['http_status']);
        $this->assertFalse($res['debug_mode']);

        Http::assertSent(function ($request) {
            if (!str_starts_with($request->url(), 'https://www.google-analytics.com/mp/collect')) {
                return false;
            }
            $raw = json_encode($request->data());
            return str_contains($request->url(), 'measurement_id=G-A4TEST123')
                && str_contains($request->url(), 'api_secret=super_secret_ga4_token')
                && !str_contains($raw, 'amina@example.com')
                && !str_contains($raw, '01712345678')
                && !str_contains($raw, '103.10.20.30')
                && ($request['client_id'] ?? null) === '1234567890.1700000123'
                && ($request['events'][0]['name'] ?? null) === 'purchase'
                && ($request['events'][0]['params']['transaction_id'] ?? null) === 'ORD-A4-TEST-100'
                && ($request['events'][0]['params']['currency'] ?? null) === 'BDT'
                && ($request['events'][0]['params']['session_id'] ?? null) === 1700000999;
        });

        // Summary persisted for diagnostics contains zero secrets or PII
        $summaryJson = json_encode($res['sanitized_payload']);
        $this->assertStringNotContainsString('super_secret_ga4_token', $summaryJson);
        $this->assertStringNotContainsString('amina', $summaryJson);

        // 2. Partial refund without items omits items per GA4 MP spec
        $refundPayload = $service->buildOrderPayload(
            $order,
            ConversionDispatch::EVENT_REFUND,
            'refund_10_ORD-A4-TEST-100',
            ['value' => 250.00]
        );
        $this->assertSame('refund', $refundPayload['events'][0]['name']);
        $this->assertSame(250.0, $refundPayload['events'][0]['params']['value']);
        $this->assertArrayNotHasKey('items', $refundPayload['events'][0]['params']);

        // 3. Debug endpoint catches GA4 validationMessages as failed validation
        $debugRes = $service->testConnection([
            'measurement_id' => 'G-A4TEST123',
            'api_secret' => 'super_secret_ga4_token',
        ]);
        $this->assertFalse($debugRes['ok']);
        $this->assertCount(1, $debugRes['validation_messages']);
    }

    public function test_meta_capi_uses_configured_graph_version_hashes_bd_pii_and_gates_test_code(): void
    {
        config(['services.meta.graph_version' => 'v26.0']);

        Http::fake([
            'https://graph.facebook.com/v26.0/*' => Http::response([
                'events_received' => 1,
                'fbtrace_id' => 'trace_abc',
            ], 200),
        ]);

        $metaIntegration = new Integration([
            'provider' => 'meta_pixel',
            'is_enabled' => true,
            'is_test_mode' => true,
            'credentials' => [
                'pixel_id' => '1806216353748383',
                'access_token' => 'meta_secret_token_xyz',
                'test_event_code' => 'TEST12345',
            ],
            'settings' => [],
        ]);

        $service = new MetaConversionsApiService();
        $order = $this->makeOrder();

        $res = $service->sendOrderEvent($order, ConversionDispatch::EVENT_ORDER_PLACED, 'order_placed_ORD-A4-TEST-100', [
            'user_agent' => 'InhaliqTestUA/1.0',
        ], $metaIntegration);

        $this->assertTrue($res['ok']);
        $this->assertSame('v26.0', $res['graph_version']);

        $expectedEmailHash = hash('sha256', 'amina@example.com');
        $expectedPhoneHash = hash('sha256', '8801712345678');

        Http::assertSent(function ($request) use ($expectedEmailHash, $expectedPhoneHash) {
            if (!str_contains($request->url(), 'https://graph.facebook.com/v26.0/1806216353748383/events')) {
                return false;
            }
            $data = $request['data'][0] ?? [];
            $userData = $data['user_data'] ?? [];
            return $request->hasHeader('Authorization', 'Bearer meta_secret_token_xyz')
                && ($request['test_event_code'] ?? null) === 'TEST12345'
                && ($data['event_name'] ?? null) === 'OrderPlaced'
                && ($data['event_id'] ?? null) === 'order_placed_ORD-A4-TEST-100'
                && ($data['custom_data']['currency'] ?? null) === 'BDT'
                && ($userData['em'][0] ?? null) === $expectedEmailHash
                && ($userData['ph'][0] ?? null) === $expectedPhoneHash
                && ($userData['fbp'] ?? null) === 'fb.1.1700000123.555666777'
                && str_starts_with((string) ($userData['fbc'] ?? ''), 'fb.1.');
        });

        // Summary stored in conversion_dispatches contains ZERO hashes, IP, email, or access token
        $summary = $res['sanitized_payload'];
        $summaryJson = json_encode($summary);
        $this->assertTrue($summary['has_em']);
        $this->assertTrue($summary['has_ph']);
        $this->assertTrue($summary['is_test_event']);
        $this->assertStringNotContainsString($expectedEmailHash, $summaryJson);
        $this->assertStringNotContainsString($expectedPhoneHash, $summaryJson);
        $this->assertStringNotContainsString('meta_secret_token_xyz', $summaryJson);
        $this->assertStringNotContainsString('103.10.20.30', $summaryJson);

        // When is_test_mode=false, test_event_code must NOT be attached and synthetic guest.store email is skipped
        $metaIntegration->is_test_mode = false;
        $guestOrder = $this->makeOrder([
            'customer_email' => '01712345678@guest.store',
            'marketing_consent' => true,
        ]);
        $livePayload = $service->buildOrderPayload($guestOrder, ConversionDispatch::EVENT_PURCHASE, 'purchase_ORD-A4-TEST-100', [], $metaIntegration);
        $this->assertArrayNotHasKey('test_event_code', $livePayload);
        $this->assertArrayNotHasKey('em', $livePayload['data'][0]['user_data']);
        $this->assertSame('Purchase', $livePayload['data'][0]['event_name']);

        // When marketing_consent=false, sendOrderEvent returns skipped_no_consent and makes no HTTP call
        $unconsentedOrder = $this->makeOrder(['marketing_consent' => false]);
        $skipped = $service->sendOrderEvent($unconsentedOrder, ConversionDispatch::EVENT_PURCHASE, 'purchase_ORD-A4-TEST-100', [], $metaIntegration);
        $this->assertFalse($skipped['ok']);
        $this->assertSame(ConversionDispatch::STATUS_SKIPPED_NO_CONSENT, $skipped['skipped_status']);
    }

    public function test_clients_treat_429_and_5xx_as_retryable_and_4xx_as_terminal_with_redacted_secrets(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'Bad secret_tok_999 payload']], 400)
                ->push(['error' => ['message' => 'Rate limited']], 429)
                ->push('Server Error', 502),
        ]);

        $meta = new MetaConversionsApiService();
        $res400 = $meta->dispatchPayload('12345', 'secret_tok_999', ['data' => []]);
        $this->assertFalse($res400['ok']);
        $this->assertFalse($res400['retryable']);
        $this->assertSame(400, $res400['http_status']);
        $this->assertStringNotContainsString('secret_tok_999', (string) $res400['error']);

        $res429 = $meta->dispatchPayload('12345', 'secret_tok_999', ['data' => []]);
        $this->assertFalse($res429['ok']);
        $this->assertTrue($res429['retryable']);

        $res502 = $meta->dispatchPayload('12345', 'secret_tok_999', ['data' => []]);
        $this->assertFalse($res502['ok']);
        $this->assertTrue($res502['retryable']);
    }
}
