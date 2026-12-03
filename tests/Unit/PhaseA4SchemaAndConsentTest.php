<?php

namespace Tests\Unit;

use App\Models\ConversionDispatch;
use App\Models\Order;
use App\Services\OrderAttributionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PhaseA4SchemaAndConsentTest extends TestCase
{
    public function test_phase_a4_schema_has_consent_columns_and_conversion_dispatches_table(): void
    {
        $this->assertTrue(Schema::hasColumns('orders', [
            'analytics_consent',
            'marketing_consent',
            'fbp',
        ]));

        $this->assertTrue(Schema::hasColumns('conversion_dispatches', [
            'order_id',
            'refund_adjustment_id',
            'order_return_id',
            'provider',
            'event_name',
            'event_id',
            'transaction_id',
            'currency',
            'value',
            'idempotency_key',
            'status',
            'attempts',
            'http_status',
            'request_payload',
            'response_excerpt',
            'last_error',
            'next_retry_at',
            'dispatched_at',
        ]));
    }

    public function test_order_hides_fbp_and_exposes_deterministic_event_ids(): void
    {
        $order = new Order([
            'order_number' => 'ORD-A4-EVENT-1',
            'fbp' => 'fb.1.1700000000.1234567890',
            'analytics_consent' => true,
            'marketing_consent' => true,
        ]);

        $publicArray = $order->toArray();
        $this->assertArrayNotHasKey('fbp', $publicArray);
        $this->assertSame('purchase_ORD-A4-EVENT-1', $order->purchaseEventId());
        $this->assertSame('order_placed_ORD-A4-EVENT-1', $order->orderPlacedEventId());

        $adminArray = $order->makeVisible(['fbp'])->toArray();
        $this->assertSame('fb.1.1700000000.1234567890', $adminArray['fbp']);

        $dispatch = new ConversionDispatch([
            'provider' => ConversionDispatch::PROVIDER_GA4_MP,
            'event_name' => 'purchase',
            'event_id' => 'purchase_ORD-A4-EVENT-1',
            'status' => ConversionDispatch::STATUS_PENDING,
        ]);
        $this->assertSame('ga4_mp', $dispatch->provider);
        $this->assertSame('pending', $dispatch->status);
    }

    public function test_attribution_service_enforces_separate_analytics_and_marketing_consent(): void
    {
        $rules = OrderAttributionService::attributionValidationRules();
        $this->assertArrayHasKey('analytics_consent', $rules);
        $this->assertArrayHasKey('marketing_consent', $rules);
        $this->assertArrayHasKey('fbp', $rules);

        $request = Request::create('/api/orders', 'POST', [], [], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0',
        ]);

        // 1. Analytics only (marketing denied): keeps GA IDs, strips fbp & click IDs
        $analyticsOnly = [
            'analytics_consent' => true,
            'marketing_consent' => false,
            'ga_client_id' => '111222333.1700000000',
            'ga_session_id' => '1700009999',
            'telemetry_session_id' => 'sess_a4_valid_1',
            'fbp' => 'fb.1.1700000000.999999999',
            'fbclid' => 'fbclid_secret_123',
            'gclid' => 'gclid_secret_123',
            'ttclid' => 'ttclid_secret_123',
        ];
        $v1 = Validator::make($analyticsOnly, $rules)->validate();
        $resolved1 = OrderAttributionService::resolveFromRequest($request, $v1, 'web');

        $this->assertTrue($resolved1['analytics_consent']);
        $this->assertFalse($resolved1['marketing_consent']);
        $this->assertSame('111222333.1700000000', $resolved1['ga_client_id']);
        $this->assertSame('1700009999', $resolved1['ga_session_id']);
        $this->assertSame('sess_a4_valid_1', $resolved1['telemetry_session_id']);
        $this->assertNull($resolved1['fbp']);
        $this->assertNull($resolved1['fbclid']);
        $this->assertNull($resolved1['gclid']);
        $this->assertNull($resolved1['ttclid']);

        // 2. Marketing only (analytics denied): keeps fbp & click IDs, strips GA/telemetry IDs
        $marketingOnly = [
            'analytics_consent' => false,
            'marketing_consent' => true,
            'ga_client_id' => '111222333.1700000000',
            'ga_session_id' => '1700009999',
            'telemetry_session_id' => 'sess_a4_valid_2',
            'fbp' => 'fb.1.1700000000.999999999',
            'fbclid' => 'fbclid_valid_456',
        ];
        $v2 = Validator::make($marketingOnly, $rules)->validate();
        $resolved2 = OrderAttributionService::resolveFromRequest($request, $v2, 'web');

        $this->assertFalse($resolved2['analytics_consent']);
        $this->assertTrue($resolved2['marketing_consent']);
        $this->assertNull($resolved2['ga_client_id']);
        $this->assertNull($resolved2['ga_session_id']);
        $this->assertNull($resolved2['telemetry_session_id']);
        $this->assertSame('fb.1.1700000000.999999999', $resolved2['fbp']);
        $this->assertSame('fbclid_valid_456', $resolved2['fbclid']);

        // 3. POS / Admin orders force all consent and identifier fields to null
        $posResolved = OrderAttributionService::resolveFromRequest($request, $marketingOnly, 'pos');
        $this->assertNull($posResolved['analytics_consent']);
        $this->assertNull($posResolved['marketing_consent']);
        $this->assertNull($posResolved['fbp']);
        $this->assertNull($posResolved['ga_client_id']);
    }
}
