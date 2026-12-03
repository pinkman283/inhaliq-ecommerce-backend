<?php

namespace Tests\Unit;

use App\Models\Lead;
use App\Models\Order;
use App\Models\TrafficSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PhaseA2ModelsAndSchemaTest extends TestCase
{
    public function test_orders_table_has_phase_a2_attribution_columns_and_model_casts(): void
    {
        $expectedColumns = [
            'utm_term',
            'utm_content',
            'fbclid',
            'gclid',
            'ttclid',
            'landing_page',
            'first_touch_channel',
            'first_touch_source',
            'first_touch_medium',
            'first_touch_campaign',
            'first_touch_term',
            'first_touch_content',
            'first_touch_referrer_host',
            'first_touch_landing_page',
            'first_touch_at',
            'last_touch_at',
        ];

        $this->assertTrue(Schema::hasColumns('orders', $expectedColumns));

        $order = new Order([
            'utm_term' => 'ceramic vape',
            'utm_content' => 'hero_banner',
            'fbclid' => 'fb.1.12345',
            'gclid' => 'gclid_abc',
            'ttclid' => 'ttclid_xyz',
            'landing_page' => '/products/starter-kit',
            'first_touch_channel' => 'TikTok',
            'first_touch_source' => 'tiktok',
            'first_touch_medium' => 'paid_social',
            'first_touch_campaign' => 'winter_drop',
            'first_touch_term' => 'pod',
            'first_touch_content' => 'ugc_01',
            'first_touch_referrer_host' => 'tiktok.com',
            'first_touch_landing_page' => '/collections/new',
            'first_touch_at' => '2026-12-01T10:00:00Z',
            'last_touch_at' => '2026-12-03T12:00:00Z',
        ]);

        $this->assertSame('TikTok', $order->first_touch_channel);
        $this->assertSame('/products/starter-kit', $order->landing_page);
        $this->assertInstanceOf(Carbon::class, $order->first_touch_at);
        $this->assertInstanceOf(Carbon::class, $order->last_touch_at);
    }

    public function test_leads_table_has_phase_a2_attribution_columns_and_model_casts(): void
    {
        $expectedColumns = [
            'acquisition_channel',
            'utm_source',
            'utm_medium',
            'utm_campaign',
            'utm_term',
            'utm_content',
            'fbclid',
            'gclid',
            'ttclid',
            'referrer_host',
            'landing_page',
            'first_touch_channel',
            'first_touch_source',
            'first_touch_campaign',
            'first_touch_landing_page',
            'first_touch_at',
            'last_touch_at',
        ];

        $this->assertTrue(Schema::hasColumns('leads', $expectedColumns));

        $lead = new Lead([
            'acquisition_channel' => 'Google Ads',
            'utm_source' => 'google',
            'utm_medium' => 'cpc',
            'utm_campaign' => 'search_brand',
            'utm_term' => 'inhaliq',
            'utm_content' => 'rsa_1',
            'gclid' => 'CjwKCAiA',
            'referrer_host' => 'google.com',
            'landing_page' => '/products/pro-pod',
            'first_touch_channel' => 'Meta Ads',
            'first_touch_source' => 'facebook',
            'first_touch_campaign' => 'retarget',
            'first_touch_landing_page' => '/',
            'first_touch_at' => '2026-12-02T08:00:00Z',
            'last_touch_at' => '2026-12-03T12:00:00Z',
        ]);

        $this->assertSame('Google Ads', $lead->acquisition_channel);
        $this->assertSame('Meta Ads', $lead->first_touch_channel);
        $this->assertInstanceOf(Carbon::class, $lead->first_touch_at);
    }

    public function test_traffic_sessions_table_has_phase_a2_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('traffic_sessions', [
            'utm_term',
            'utm_content',
            'ttclid',
        ]));

        $session = new TrafficSession([
            'utm_term' => 'mesh coil',
            'utm_content' => 'video_2',
            'ttclid' => 'tt_999',
        ]);

        $this->assertSame('mesh coil', $session->utm_term);
        $this->assertSame('video_2', $session->utm_content);
        $this->assertSame('tt_999', $session->ttclid);
    }
}
