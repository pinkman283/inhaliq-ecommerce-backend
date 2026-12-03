<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use App\Models\Product;
use App\Services\Tracking\ConversionDispatcherService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhaseA5TrackingConfigAndQueueTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_tracking_endpoint_exposes_ga4_server_and_dedup_booleans_without_secrets(): void
    {
        Integration::updateOrCreate(
            ['provider' => 'google_tag_manager'],
            [
                'name' => 'GTM',
                'category' => 'analytics',
                'is_enabled' => true,
                'credentials' => ['container_id' => 'GTM-A5TEST1'],
                'settings' => ['data_layer_name' => 'inhaliqDL'],
            ]
        );

        Integration::updateOrCreate(
            ['provider' => 'ga4'],
            [
                'name' => 'GA4',
                'category' => 'analytics',
                'is_enabled' => true,
                'credentials' => [
                    'measurement_id' => 'G-A5PUBLIC1',
                    'api_secret' => 'a5_secret_should_never_leak',
                ],
                'settings' => [
                    'disable_browser_when_gtm_active' => true,
                    'track_purchase' => true,
                ],
            ]
        );

        $res = $this->getJson('/api/integrations/tracking')->assertOk();
        $res->assertJsonPath('ga4.enabled', true);
        $res->assertJsonPath('ga4.measurement_id', 'G-A5PUBLIC1');
        $res->assertJsonPath('ga4.server_enabled', true);
        $res->assertJsonPath('ga4.settings.disable_browser_when_gtm_active', true);

        $this->assertStringNotContainsString('a5_secret_should_never_leak', $res->getContent());
    }

    public function test_database_queue_worker_processes_enqueued_tracking_job_end_to_end(): void
    {
        config([
            'queue.default' => 'database',
            'services.tracking.queue_connection' => 'database',
            'services.tracking.queue_name' => 'tracking',
        ]);

        Integration::updateOrCreate(
            ['provider' => 'ga4'],
            [
                'name' => 'GA4',
                'category' => 'analytics',
                'is_enabled' => true,
                'is_test_mode' => false,
                'credentials' => [
                    'measurement_id' => 'G-A5QUEUE11',
                    'api_secret' => 'ga4_queue_secret_123',
                ],
                'settings' => ['debug_mode' => false],
            ]
        );

        Integration::updateOrCreate(
            ['provider' => 'meta_pixel'],
            [
                'name' => 'Meta',
                'category' => 'analytics',
                'is_enabled' => true,
                'is_test_mode' => false,
                'credentials' => [
                    'pixel_id' => '1806216353748383',
                    'access_token' => 'meta_queue_token_123',
                ],
                'settings' => [],
            ]
        );

        $cat = Category::firstOrCreate(['slug' => 'a5-queue-cat'], ['name' => 'A5 Queue']);
        $prod = Product::create([
            'name' => 'A5 Queue Item',
            'slug' => 'a5-q-' . uniqid(),
            'sku' => 'A5Q-' . uniqid(),
            'price' => 800.00,
            'cost_price' => 300.00,
            'stock_quantity' => 10,
            'category_id' => $cat->id,
            'is_active' => true,
        ]);

        $order = Order::create([
            'order_number' => 'ORD-A5-Q-' . rand(1000, 9999),
            'customer_name' => 'Queue Runner',
            'customer_email' => 'queue@example.com',
            'customer_phone' => '01711002200',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 800.00,
            'total_amount' => 800.00,
            'order_status' => 'pending',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'origin_type' => 'web',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '123456.17000001',
            'fbp' => 'fb.1.17000001.9999',
        ]);
        $order->items()->create([
            'product_id' => $prod->id,
            'product_name' => $prod->name,
            'unit_price' => 800.00,
            'quantity' => 1,
            'total_price' => 800.00,
        ]);

        $jobsBefore = DB::table('jobs')->where('queue', 'tracking')->count();

        app(ConversionDispatcherService::class)->enqueueOrderEvent($order, ConversionDispatch::EVENT_PURCHASE);

        $jobsQueued = DB::table('jobs')->where('queue', 'tracking')->count();
        $this->assertSame($jobsBefore + 2, $jobsQueued);

        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
        ]);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'tracking',
            '--stop-when-empty' => true,
            '--tries' => 4,
        ]);

        $dispatches = ConversionDispatch::where('order_id', $order->id)->get();
        $this->assertCount(2, $dispatches);
        $this->assertSame(['sent', 'sent'], $dispatches->pluck('status')->all());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'tracking')->count());
    }
}
