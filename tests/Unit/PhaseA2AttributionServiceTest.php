<?php

namespace Tests\Unit;

use App\Services\OrderAttributionService;
use Illuminate\Http\Request;
use Tests\TestCase;

class PhaseA2AttributionServiceTest extends TestCase
{
    public function test_determine_display_channel_recognizes_ttclid_and_click_ids(): void
    {
        $this->assertSame('TikTok', OrderAttributionService::determineDisplayChannel(null, null, null, null, null, 'ttclid_12345'));
        $this->assertSame('Google Ads', OrderAttributionService::determineDisplayChannel(null, null, null, null, 'gbraid_abc', null));
        $this->assertSame('Facebook', OrderAttributionService::determineDisplayChannel(null, null, null, 'fb.1.123', null, null));
        $this->assertSame('Instagram', OrderAttributionService::determineDisplayChannel('https://l.instagram.com/?u=test', null, null));
        $this->assertSame('Direct', OrderAttributionService::determineDisplayChannel('https://inhaliq.com/products', null, null));
    }

    public function test_sanitize_path_strips_scheme_host_and_query_params(): void
    {
        $this->assertSame('/products/starter-kit', OrderAttributionService::sanitizePath('https://inhaliq.com/products/starter-kit?fbclid=secret&email=pii@example.com'));
        $this->assertSame('/collections/pods', OrderAttributionService::sanitizePath('collections/pods?utm_source=meta'));
        $this->assertSame('/', OrderAttributionService::sanitizePath('https://inhaliq.com'));
        $this->assertNull(OrderAttributionService::sanitizePath("  \x00 \n "));
        $this->assertNull(OrderAttributionService::sanitizePath(null));
    }

    public function test_resolve_from_request_preserves_distinct_first_and_last_touch_without_inventing_missing_first_touch(): void
    {
        $request = Request::create('/api/orders', 'POST', [], [], [], [
            'HTTP_REFERER' => 'https://www.google.com/search?q=inhaliq',
            'HTTP_HOST' => 'inhaliq.com',
        ]);

        $resolved = OrderAttributionService::resolveFromRequest($request, [
            'utm_source' => 'google',
            'utm_medium' => 'cpc',
            'utm_campaign' => 'brand_search',
            'utm_term' => 'inhaliq pod',
            'utm_content' => 'rsa_headline_a',
            'gclid' => 'CjwKCAiA_last',
            'landing_page' => '/products/pro-pod?gclid=CjwKCAiA_last',
            'first_touch_source' => 'tiktok',
            'first_touch_medium' => 'paid_social',
            'first_touch_campaign' => 'winter_launch',
            'first_touch_term' => 'vape kit',
            'first_touch_content' => 'ugc_creator_1',
            'first_touch_referrer' => 'https://www.tiktok.com/@creator/video/1',
            'first_touch_landing_page' => '/collections/new?ttclid=tt123',
            'first_touch_ttclid' => 'tt123',
            'first_touch_at' => '2026-12-01T10:00:00Z',
            'last_touch_at' => '2026-12-03T12:30:00Z',
        ]);

        $this->assertSame('web', $resolved['origin_type']);
        $this->assertSame('google_ads', $resolved['acquisition_channel']);
        $this->assertSame('google', $resolved['utm_source']);
        $this->assertSame('inhaliq pod', $resolved['utm_term']);
        $this->assertSame('rsa_headline_a', $resolved['utm_content']);
        $this->assertSame('/products/pro-pod', $resolved['landing_page']);

        $this->assertSame('tiktok', $resolved['first_touch_channel']);
        $this->assertSame('tiktok', $resolved['first_touch_source']);
        $this->assertSame('paid_social', $resolved['first_touch_medium']);
        $this->assertSame('winter_launch', $resolved['first_touch_campaign']);
        $this->assertSame('vape kit', $resolved['first_touch_term']);
        $this->assertSame('ugc_creator_1', $resolved['first_touch_content']);
        $this->assertSame('www.tiktok.com', $resolved['first_touch_referrer_host']);
        $this->assertSame('/collections/new', $resolved['first_touch_landing_page']);
        $this->assertNotNull($resolved['first_touch_at']);
        $this->assertNotNull($resolved['last_touch_at']);

        // When no first-touch fields are provided, service must NOT invent first_touch_*
        $noFirstTouch = OrderAttributionService::resolveFromRequest($request, [
            'utm_source' => 'facebook',
        ]);
        $this->assertNull($noFirstTouch['first_touch_channel']);
        $this->assertNull($noFirstTouch['first_touch_source']);
        $this->assertNull($noFirstTouch['first_touch_at']);
    }

    public function test_resolve_for_lead_and_gbraid_wbraid_fallback(): void
    {
        $request = Request::create('/api/leads/capture', 'POST', [], [], [], [
            'HTTP_REFERER' => 'https://l.facebook.com/',
        ]);

        $leadAttr = OrderAttributionService::resolveForLead($request, [
            'wbraid' => 'wbraid_xyz',
            'landing_page' => '/checkout?wbraid=wbraid_xyz',
            'first_touch_referrer' => 'https://instagram.com/p/123',
            'first_touch_landing_page' => '/products/starter',
            'first_touch_at' => '2026-12-01T08:15:00Z',
        ]);

        $this->assertSame('google_ads', $leadAttr['acquisition_channel']);
        $this->assertSame('wbraid_xyz', $leadAttr['gclid']);
        $this->assertSame('/checkout', $leadAttr['landing_page']);
        $this->assertSame('ig', $leadAttr['first_touch_channel']);
        $this->assertSame('/products/starter', $leadAttr['first_touch_landing_page']);
        $this->assertNotNull($leadAttr['first_touch_at']);
    }
}
