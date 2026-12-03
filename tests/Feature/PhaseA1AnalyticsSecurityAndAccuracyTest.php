<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\Order;
use App\Models\StorefrontPageView;
use App\Models\TrafficSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhaseA1AnalyticsSecurityAndAccuracyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_acquisition_report_returns_honest_zeros_and_real_order_channels_without_fabrication(): void
    {
        $admin = User::create([
            'name' => 'A1 Analyst Admin',
            'email' => 'a1-analyst-' . uniqid() . '@inhaliq.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['admin:access']);

        // Clear any pre-existing telemetry in test txn scope
        StorefrontPageView::query()->delete();
        TrafficSession::query()->delete();

        $today = now()->toDateString();

        // Create 2 Facebook-attributed web orders cleanly inside today's range
        Order::create([
            'order_number' => 'ORD-A1-FB-' . strtoupper(uniqid()),
            'order_source' => 'online',
            'origin_type' => 'web',
            'source_domain' => 'www.inhaliq.com',
            'acquisition_channel' => 'fb',
            'utm_source' => 'facebook',
            'customer_name' => 'FB Buyer',
            'customer_email' => 'fb-a1-' . uniqid() . '@example.com',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka'],
            'subtotal' => 1500,
            'total_amount' => 1560,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'delivered',
        ]);

        $res = $this->getJson("/api/admin/reports/acquisition/detailed?start_date={$today}&end_date={$today}");
        $res->assertStatus(200);
        $data = $res->json();

        // No synthetic 694/day baseline or fake device splits when telemetry is absent
        $this->assertSame(0, $data['summary_kpis']['unique_visitors']);
        $this->assertSame(0, $data['summary_kpis']['sessions_clicks']);
        $this->assertSame(0.0, (float) $data['summary_kpis']['conversion_rate']);
        $this->assertSame(0, $data['device_sessions']['total']);
        $this->assertSame(0, $data['device_sessions']['desktop']['count']);
        $this->assertSame([], $data['page_views_performance']);

        // Attributed orders map to their REAL channel (Facebook), never hardcoded 50%/50% Organic/Direct
        $fbRow = collect($data['channel_breakdown'])->firstWhere('channel', 'Facebook');
        $this->assertNotNull($fbRow);
        $this->assertGreaterThanOrEqual(1, $fbRow['orders_placed']);
        $this->assertGreaterThanOrEqual(1560.0, (float) $fbRow['total_revenue']);

        // AdminController::analytics() returns real monthly buckets matching current month (not hardcoded Mar..Aug 14200..39800)
        $dashRes = $this->getJson('/api/admin/analytics');
        $dashRes->assertStatus(200);
        $trend = $dashRes->json('sales_trend');
        $this->assertCount(6, $trend);
        $this->assertSame(now()->format('M'), $trend[5]['month']);
        $this->assertArrayHasKey('cogs', $trend[5]);
        $this->assertArrayHasKey('expenses', $trend[5]);
    }

    public function test_acquisition_and_analytics_endpoints_reject_unauthorized_staff(): void
    {
        $customer = User::create([
            'name' => 'Regular Customer',
            'email' => 'cust-a1-' . uniqid() . '@example.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);
        Sanctum::actingAs($customer);

        $this->getJson('/api/admin/reports/acquisition/detailed')->assertStatus(403);
        $this->getJson('/api/admin/analytics')->assertStatus(403);
    }

    public function test_ga4_measurement_id_integration_validation_and_public_tracking_contract(): void
    {
        $admin = User::create([
            'name' => 'Settings Admin',
            'email' => 'settings-a1-' . uniqid() . '@inhaliq.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['admin:access']);

        // Reject invalid GA4 Measurement IDs
        $badRes = $this->putJson('/api/admin/integrations/ga4', [
            'is_enabled' => true,
            'credentials' => ['measurement_id' => 'UA-12345-1'],
        ]);
        $badRes->assertStatus(422);

        // Save valid GA4 Measurement ID
        $goodRes = $this->putJson('/api/admin/integrations/ga4', [
            'is_enabled' => true,
            'credentials' => ['measurement_id' => 'G-INHALIQ2026'],
            'settings' => [
                'auto_pageview' => true,
                'track_purchase' => true,
                'track_add_to_cart' => false,
            ],
        ]);
        $goodRes->assertStatus(200);

        $publicRes = $this->getJson('/api/integrations/tracking');
        $publicRes->assertStatus(200);
        $publicRes->assertJsonPath('ga4.enabled', true);
        $publicRes->assertJsonPath('ga4.measurement_id', 'G-INHALIQ2026');
        $publicRes->assertJsonPath('ga4.settings.track_add_to_cart', false);
        $publicRes->assertJsonPath('ga4.settings.track_purchase', true);
    }

    public function test_telemetry_pageview_enforces_validation_sanitization_deduplication_and_rate_limit(): void
    {
        Cache::flush();

        // 1. Validation rejects malformed session_id and javascript: path
        $this->postJson('/api/telemetry/pageview', [
            'session_id' => '<script>alert(1)</script>',
            'url_path' => '/products',
        ])->assertStatus(422);

        $this->postJson('/api/telemetry/pageview', [
            'session_id' => 'valid-session-id-12345',
            'url_path' => 'javascript:alert(1)',
        ])->assertStatus(422);

        // 2. Bot user-agent is ignored without inserting fake traffic
        $botRes = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])
            ->postJson('/api/telemetry/pageview', [
                'session_id' => 'bot-session-id-12345',
                'url_path' => '/products/pod-kit',
            ]);
        $botRes->assertStatus(200)->assertJson(['recorded' => false, 'reason' => 'bot_ignored']);
        $this->assertDatabaseMissing('traffic_sessions', ['session_id' => 'bot-session-id-12345']);

        // 3. Valid browser pageview records sanitized URL/referrer and deduplicates immediate repeat
        $sid = 'uat-sess-' . uniqid();
        $first = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0'])
            ->postJson('/api/telemetry/pageview', [
                'session_id' => $sid,
                'visitor_id' => 'uat-vis-12345',
                'url_path' => '/products/caliburn-g3?token=secret_123',
                'page_title' => '<b>Caliburn G3</b>',
                'referrer' => 'https://l.facebook.com/l.php?fb_secret=xyz',
                'utm_source' => 'fb',
            ]);
        $first->assertStatus(200)->assertJson(['recorded' => true, 'channel' => 'Facebook']);

        $this->assertDatabaseHas('storefront_page_views', [
            'session_id' => $sid,
            'url_path' => '/products/caliburn-g3',
            'page_title' => 'Caliburn G3',
            'page_type' => 'Product',
        ]);
        $this->assertDatabaseHas('traffic_sessions', [
            'session_id' => $sid,
            'referrer_source' => 'https://l.facebook.com/l.php',
            'channel' => 'Facebook',
        ]);

        // Duplicate same session+path within 5s must be deduplicated cleanly
        $dup = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome/130.0'])
            ->postJson('/api/telemetry/pageview', [
                'session_id' => $sid,
                'visitor_id' => 'uat-vis-12345',
                'url_path' => '/products/caliburn-g3',
            ]);
        $dup->assertStatus(200)->assertJson(['recorded' => false, 'deduplicated' => true]);

        // 4. Sliding-window rate limit triggers 429 above 30 session attempts/min
        $got429 = false;
        for ($i = 0; $i < 35; $i++) {
            $r = $this->postJson('/api/telemetry/pageview', [
                'session_id' => $sid,
                'url_path' => "/products/item-{$i}",
            ]);
            if ($r->status() === 429) {
                $got429 = true;
                break;
            }
        }
        $this->assertTrue($got429, 'Expected telemetry rate limiter to enforce HTTP 429 on flood.');
    }
}
