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

class PhaseA2JourneyAttributionTest extends TestCase
{
    use DatabaseTransactions;

    private function createTestProduct(): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'a2-journey-cat'],
            ['name' => 'Phase A2 Journey Category']
        );

        return Product::create([
            'name' => 'Phase A2 Pod Kit',
            'slug' => 'a2-pod-' . uniqid(),
            'sku' => 'A2POD-' . uniqid(),
            'price' => 1450.00,
            'cost_price' => 800.00,
            'stock_quantity' => 40,
            'description' => 'Test product for A2 journey attribution',
            'category_id' => $category->id,
            'is_active' => true,
        ]);
    }

    public function test_guest_checkout_persists_full_first_and_last_touch_journey_on_order(): void
    {
        $product = $this->createTestProduct();

        $response = $this->withHeaders([
            'Origin' => 'https://www.inhaliq.com',
            'Referer' => 'https://www.google.com/search?q=inhaliq',
        ])->postJson('/api/orders', [
            'customer_name' => 'Amina Rahman',
            'customer_email' => 'amina-' . uniqid() . '@example.com',
            'customer_phone' => '01811223344',
            'shipping_address' => [
                'address_line1' => 'Road 11, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'utm_source' => 'google',
            'utm_medium' => 'cpc',
            'utm_campaign' => 'brand_search',
            'utm_term' => 'inhaliq pod dhaka',
            'utm_content' => 'rsa_ad_2',
            'gbraid' => 'gbraid_guest_01',
            'referrer' => 'https://www.google.com/search?q=inhaliq',
            'landing_page' => '/products/a2-pod?gbraid=gbraid_guest_01',
            'first_touch_source' => 'tiktok',
            'first_touch_medium' => 'paid_social',
            'first_touch_campaign' => 'winter_teaser',
            'first_touch_term' => 'starter kit',
            'first_touch_content' => 'video_creator_3',
            'first_touch_referrer' => 'https://www.tiktok.com/@creator/video/99',
            'first_touch_landing_page' => '/collections/pods?ttclid=tt_init_99',
            'first_touch_ttclid' => 'tt_init_99',
            'first_touch_at' => '2026-12-01T09:00:00Z',
            'last_touch_at' => '2026-12-03T11:30:00Z',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(201);
        $orderId = $response->json('order.id');
        $order = Order::findOrFail($orderId);

        $this->assertSame('google_ads', $order->acquisition_channel);
        $this->assertSame('google', $order->utm_source);
        $this->assertSame('inhaliq pod dhaka', $order->utm_term);
        $this->assertSame('rsa_ad_2', $order->utm_content);
        $this->assertSame('gbraid_guest_01', $order->gclid);
        $this->assertSame('/products/a2-pod', $order->landing_page);

        $this->assertSame('tiktok', $order->first_touch_channel);
        $this->assertSame('tiktok', $order->first_touch_source);
        $this->assertSame('winter_teaser', $order->first_touch_campaign);
        $this->assertSame('starter kit', $order->first_touch_term);
        $this->assertSame('video_creator_3', $order->first_touch_content);
        $this->assertSame('www.tiktok.com', $order->first_touch_referrer_host);
        $this->assertSame('/collections/pods', $order->first_touch_landing_page);
        $this->assertNotNull($order->first_touch_at);
        $this->assertNotNull($order->last_touch_at);
    }

    public function test_authenticated_checkout_also_preserves_first_and_last_touch_attribution(): void
    {
        $product = $this->createTestProduct();
        $customer = User::factory()->create(['role' => 'customer']);
        Sanctum::actingAs($customer);

        $response = $this->postJson('/api/orders', [
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '01911223344',
            'shipping_address' => [
                'address_line1' => 'House 7, Dhanmondi',
                'city' => 'Dhaka',
                'postal_code' => '1209',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'ttclid' => 'ttclid_logged_in_user',
            'utm_campaign' => 'tiktok_retarget',
            'landing_page' => '/checkout',
            'first_touch_fbclid' => 'fb.1.first_touch_meta',
            'first_touch_campaign' => 'meta_prospecting',
            'first_touch_landing_page' => '/products/starter',
            'first_touch_at' => '2026-12-01T14:00:00Z',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(201);
        $order = Order::findOrFail($response->json('order.id'));

        $this->assertSame($customer->id, $order->user_id);
        $this->assertSame('tiktok', $order->acquisition_channel);
        $this->assertSame('ttclid_logged_in_user', $order->ttclid);
        $this->assertSame('fb', $order->first_touch_channel);
        $this->assertSame('meta_prospecting', $order->first_touch_campaign);
    }

    public function test_lead_capture_persists_attribution_and_preserves_first_touch_on_subsequent_updates(): void
    {
        $first = $this->withHeaders([
            'Referer' => 'https://l.facebook.com/',
        ])->postJson('/api/leads/capture', [
            'name' => 'Farhan Lead',
            'phone' => '01611009988',
            'email' => 'farhan@example.com',
            'utm_source' => 'fb',
            'utm_medium' => 'paid_social',
            'utm_campaign' => 'lead_retarget',
            'utm_term' => 'vape_bundle',
            'utm_content' => 'carousel_1',
            'fbclid' => 'fb.1.lead_click',
            'landing_page' => '/checkout',
            'first_touch_source' => 'youtube',
            'first_touch_campaign' => 'creator_review',
            'first_touch_landing_page' => '/products/pod-kit',
            'first_touch_at' => '2026-12-01T07:00:00Z',
            'total_amount' => 1450,
        ]);

        $first->assertOk();
        $leadId = $first->json('lead_id');
        $lead = Lead::findOrFail($leadId);

        $this->assertSame('fb', $lead->acquisition_channel);
        $this->assertSame('fb.1.lead_click', $lead->fbclid);
        $this->assertSame('youtube', $lead->first_touch_channel);
        $this->assertSame('creator_review', $lead->first_touch_campaign);
        $this->assertSame('/products/pod-kit', $lead->first_touch_landing_page);

        // Subsequent keystroke autosave without first_touch payload must not erase original attribution
        $second = $this->postJson('/api/leads/capture', [
            'lead_id' => $leadId,
            'name' => 'Farhan Lead Updated',
            'phone' => '01611009988',
            'address' => 'Banani Block C',
        ]);

        $second->assertOk();
        $lead->refresh();
        $this->assertSame('fb', $lead->acquisition_channel);
        $this->assertSame('youtube', $lead->first_touch_channel);
        $this->assertSame('creator_review', $lead->first_touch_campaign);
    }

    public function test_telemetry_pageview_records_tiktok_and_utm_term_content_into_session(): void
    {
        $sessionId = 'a2_sess_' . uniqid();

        $res = $this->postJson('/api/telemetry/pageview', [
            'session_id' => $sessionId,
            'visitor_id' => 'a2_vis_' . uniqid(),
            'url_path' => '/products/pod-x?ttclid=secret',
            'page_title' => 'Pod X',
            'utm_source' => 'tiktok',
            'utm_medium' => 'paid_social',
            'utm_campaign' => 'ramadan_drop',
            'utm_term' => 'pod_x_kw',
            'utm_content' => 'spark_ad_4',
            'ttclid' => 'tt_telemetry_999',
        ]);

        $res->assertOk();
        $res->assertJsonPath('channel', 'TikTok');

        $session = TrafficSession::where('session_id', $sessionId)->firstOrFail();
        $this->assertSame('TikTok', $session->channel);
        $this->assertSame('pod_x_kw', $session->utm_term);
        $this->assertSame('spark_ad_4', $session->utm_content);
        $this->assertSame('tt_telemetry_999', $session->ttclid);
        $this->assertSame('/products/pod-x', $session->landing_page);
    }
}
