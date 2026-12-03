<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\TrafficSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhaseA3DeviceAndReportingTest extends TestCase
{
    use DatabaseTransactions;

    private function createTestProduct(): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'a3-device-cat'],
            ['name' => 'Phase A3 Category']
        );

        return Product::create([
            'name' => 'Phase A3 Pod Device',
            'slug' => 'a3-pod-' . uniqid(),
            'sku' => 'A3POD-' . uniqid(),
            'price' => 1500.00,
            'cost_price' => 900.00,
            'stock_quantity' => 50,
            'description' => 'Product for Phase A3 tests',
            'category_id' => $category->id,
            'is_active' => true,
        ]);
    }

    public function test_telemetry_and_checkout_persist_device_os_browser_and_ga_identifiers_while_protecting_public_order_response(): void
    {
        $product = $this->createTestProduct();
        $sessionId = 'a3_sess_' . uniqid();
        $androidChromeUa = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

        // 1. Consented telemetry captures device, OS, browser, and GA4 IDs
        $telemetryRes = $this->withHeaders([
            'User-Agent' => $androidChromeUa,
        ])->postJson('/api/telemetry/pageview', [
            'session_id' => $sessionId,
            'visitor_id' => 'a3_vis_' . uniqid(),
            'url_path' => '/products/a3-pod',
            'page_title' => 'A3 Pod',
            'utm_source' => 'tiktok',
            'ttclid' => 'tt_a3_1',
            'ga_client_id' => '1122334455.1700000001',
            'ga_session_id' => '1700000500',
        ]);

        $telemetryRes->assertOk();
        $session = TrafficSession::where('session_id', $sessionId)->firstOrFail();
        $this->assertSame('mobile', $session->device_type);
        $this->assertSame('Android', $session->os);
        $this->assertSame('Chrome', $session->browser);
        $this->assertSame('1122334455.1700000001', $session->ga_client_id);
        $this->assertSame('1700000500', $session->ga_session_id);

        // 2. Checkout stores device/OS/browser + GA4 identifiers onto orders, keeping them hidden on public response
        $orderRes = $this->withHeaders([
            'User-Agent' => $androidChromeUa,
            'Origin' => 'https://www.inhaliq.com',
        ])->postJson('/api/orders', [
            'customer_name' => 'A3 Mobile Buyer',
            'customer_email' => 'a3-mobile-' . uniqid() . '@example.com',
            'customer_phone' => '01722334455',
            'shipping_address' => [
                'address_line1' => 'Mirpur DOHS',
                'city' => 'Dhaka',
                'postal_code' => '1216',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'telemetry_session_id' => $sessionId,
            'ga_client_id' => '1122334455.1700000001',
            'ga_session_id' => '1700000500',
            'utm_source' => 'tiktok',
            'ttclid' => 'tt_a3_1',
            'landing_page' => '/products/a3-pod',
            'first_touch_source' => 'facebook',
            'first_touch_campaign' => 'initial_ad',
            'first_touch_landing_page' => '/',
            'first_touch_at' => '2026-12-01T10:00:00Z',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $orderRes->assertStatus(201);
        $orderPayload = $orderRes->json('order');
        $this->assertSame('mobile', $orderPayload['device_type']);
        $this->assertSame('Android', $orderPayload['os']);
        $this->assertSame('Chrome', $orderPayload['browser']);
        // Pseudonymous telemetry/GA IDs must NOT leak on public storefront checkout response
        $this->assertArrayNotHasKey('ga_client_id', $orderPayload);
        $this->assertArrayNotHasKey('ga_session_id', $orderPayload);
        $this->assertArrayNotHasKey('telemetry_session_id', $orderPayload);

        // 3. Unauthorized customer gets 403; authorized admin receives all attribution, device & GA4 IDs
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        Sanctum::actingAs($customer);
        $this->getJson('/api/admin/orders/' . $orderPayload['id'])->assertStatus(403);

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);

        $adminOrderRes = $this->getJson('/api/admin/orders/' . $orderPayload['id']);
        $adminOrderRes->assertOk();
        $adminOrderRes->assertJsonPath('device_type', 'mobile');
        $adminOrderRes->assertJsonPath('os', 'Android');
        $adminOrderRes->assertJsonPath('browser', 'Chrome');
        $adminOrderRes->assertJsonPath('ga_client_id', '1122334455.1700000001');
        $adminOrderRes->assertJsonPath('ga_session_id', '1700000500');
        $adminOrderRes->assertJsonPath('telemetry_session_id', $sessionId);
    }

    public function test_acquisition_report_returns_real_lead_channels_os_browser_order_devices_and_first_touch_rollups(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        Sanctum::actingAs($admin, ['admin:access']);

        // Create real attributed TikTok Mobile Safari order & Meta Lead today
        $macSafariOrder = Order::create([
            'order_number' => 'ORD-A3-RPT-' . uniqid(),
            'order_source' => 'online',
            'origin_type' => 'web',
            'source_domain' => 'www.inhaliq.com',
            'acquisition_channel' => 'tiktok',
            'utm_source' => 'tiktok',
            'ttclid' => 'tt_rpt_1',
            'landing_page' => '/products/starter-kit',
            'first_touch_channel' => 'ig',
            'first_touch_source' => 'instagram',
            'first_touch_landing_page' => '/collections/pods',
            'first_touch_at' => now()->subDay(),
            'customer_name' => 'Report Buyer',
            'customer_email' => 'rpt@example.com',
            'customer_phone' => '01755667788',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 2200,
            'total_amount' => 2260,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'confirmed',
            'device_type' => 'mobile',
            'os' => 'iOS',
            'browser' => 'Safari',
        ]);

        Lead::create([
            'name' => 'Lead FB',
            'phone' => '01700000001',
            'acquisition_channel' => 'fb',
            'utm_source' => 'facebook',
            'total_amount' => 1500,
            'status' => 'new',
            'source' => 'checkout_abandonment',
        ]);

        $today = now()->toDateString();
        $res = $this->getJson("/api/admin/reports/acquisition/detailed?start_date={$today}&end_date={$today}");
        $res->assertOk();

        $data = $res->json();

        // Leads must be attributed under Facebook instead of hardcoded under Direct
        $fbRow = collect($data['channel_breakdown'])->firstWhere('channel', 'Facebook');
        $ttRow = collect($data['channel_breakdown'])->firstWhere('channel', 'TikTok');
        $this->assertNotNull($fbRow);
        $this->assertGreaterThanOrEqual(1, $fbRow['leads_created']);
        $this->assertNotNull($ttRow);
        $this->assertGreaterThanOrEqual(1, $ttRow['orders_placed']);

        // Order-level device, OS, browser, first-touch, and landing page rollups reflect real data
        $this->assertGreaterThanOrEqual(1, $data['order_devices']['mobile']['count']);
        $this->assertContains('iOS', collect($data['os_breakdown'])->pluck('name')->all());
        $this->assertContains('Safari', collect($data['browser_breakdown'])->pluck('name')->all());
        $this->assertContains('Instagram', collect($data['first_touch_channels'])->pluck('channel')->all());
        $this->assertContains('/collections/pods', collect($data['top_landing_pages'])->pluck('landing_page')->all());
        $this->assertSame($macSafariOrder->os, 'iOS');
    }
}
