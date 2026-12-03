<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderAttributionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderAttributionTest extends TestCase
{
    use DatabaseTransactions;

    private function createTestProduct(): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'attr-test-cat'],
            ['name' => 'Attribution Test Category']
        );

        return Product::create([
            'name' => 'Attribution Test Device',
            'slug' => 'attr-device-' . uniqid(),
            'sku' => 'ATTR-' . uniqid(),
            'price' => 1200.00,
            'cost_price' => 700.00,
            'stock_quantity' => 50,
            'description' => 'Test product for attribution feature tests',
            'category_id' => $category->id,
            'is_active' => true,
        ]);
    }

    public function test_attribution_service_classifies_channels_and_sanitizes_hosts(): void
    {
        $this->assertSame('Facebook', OrderAttributionService::determineDisplayChannel('https://l.facebook.com', null, null));
        $this->assertSame('fb', OrderAttributionService::toCompactSlug('Facebook'));

        $this->assertSame('Instagram', OrderAttributionService::determineDisplayChannel(null, 'ig', 'paid', null, null));
        $this->assertSame('ig', OrderAttributionService::toCompactSlug('Instagram'));

        $this->assertSame('Google Ads', OrderAttributionService::determineDisplayChannel(null, null, null, null, 'gclid-123'));
        $this->assertSame('google_ads', OrderAttributionService::toCompactSlug('Google Ads'));

        $this->assertSame('www.inhaliq.com', OrderAttributionService::extractHost('https://www.inhaliq.com:443/products?x=1'));

        $req = Request::create('/api/orders', 'POST', [], [], [], [
            'HTTP_ORIGIN' => 'https://urban-edition-bd.inhaliq.com',
            'HTTP_X_API_KEY' => 'inh_live_test_key',
        ]);
        $resolved = OrderAttributionService::resolveFromRequest($req, [
            'utm_source' => 'facebook',
            'utm_campaign' => 'winter',
        ]);

        $this->assertSame('api', $resolved['origin_type']);
        $this->assertSame('urban-edition-bd.inhaliq.com', $resolved['source_domain']);
        $this->assertSame('fb', $resolved['acquisition_channel']);
        $this->assertSame('winter', $resolved['utm_campaign']);
    }

    public function test_storefront_checkout_persists_server_verified_attribution_and_ignores_spoofed_origin(): void
    {
        $product = $this->createTestProduct();

        $response = $this->withHeaders([
            'Origin' => 'https://www.inhaliq.com',
            'Referer' => 'https://l.facebook.com/',
        ])->postJson('/api/orders', [
            'customer_name' => 'Tariq Hasan',
            'customer_email' => 'tariq-' . uniqid() . '@example.com',
            'customer_phone' => '01711223344',
            'shipping_address' => [
                'address_line1' => 'House 12, Road 4, Mirpur',
                'city' => 'Dhaka',
                'postal_code' => '1216',
                'country' => 'Bangladesh',
            ],
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'utm_source' => 'fb',
            'utm_campaign' => 'launch_promo',
            // Attempted spoofing must not override server-resolved origin_type/source_domain
            'origin_type' => 'pos',
            'source_domain' => 'evil.example.com',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(201);
        $orderId = $response->json('order.id');
        $order = Order::findOrFail($orderId);

        $this->assertSame('online', $order->order_source);
        $this->assertSame('web', $order->origin_type);
        $this->assertSame('www.inhaliq.com', $order->source_domain);
        $this->assertSame('fb', $order->acquisition_channel);
        $this->assertSame('launch_promo', $order->utm_campaign);
        $this->assertSame('l.facebook.com', $order->referrer_host);
    }

    public function test_admin_orders_endpoint_filters_by_acquisition_channel_and_origin_type(): void
    {
        $admin = User::create([
            'name' => 'Orders Admin',
            'email' => 'admin-attr-' . uniqid() . '@inhaliq.com',
            'password' => bcrypt('Secret123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['admin:access']);

        $fbOrder = Order::create([
            'order_number' => 'ORD-FB-' . strtoupper(uniqid()),
            'order_source' => 'online',
            'origin_type' => 'api',
            'source_domain' => 'urban-edition-bd.inhaliq.com',
            'acquisition_channel' => 'fb',
            'customer_name' => 'FB Buyer',
            'customer_email' => 'fb@example.com',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1060,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $webDirectOrder = Order::create([
            'order_number' => 'ORD-WEB-' . strtoupper(uniqid()),
            'order_source' => 'online',
            'origin_type' => 'web',
            'source_domain' => 'www.inhaliq.com',
            'acquisition_channel' => 'direct',
            'customer_name' => 'Web Buyer',
            'customer_email' => 'web@example.com',
            'shipping_address' => ['address_line1' => 'Dhaka', 'city' => 'Dhaka'],
            'subtotal' => 900,
            'total_amount' => 960,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $fbFilterRes = $this->getJson('/api/admin/orders?acquisition_channel=fb');
        $fbFilterRes->assertStatus(200);
        $fbIds = collect($fbFilterRes->json('data'))->pluck('id')->all();
        $this->assertContains($fbOrder->id, $fbIds);
        $this->assertNotContains($webDirectOrder->id, $fbIds);

        $webFilterRes = $this->getJson('/api/admin/orders?source=web');
        $webFilterRes->assertStatus(200);
        $webIds = collect($webFilterRes->json('data'))->pluck('id')->all();
        $this->assertContains($webDirectOrder->id, $webIds);
        $this->assertNotContains($fbOrder->id, $webIds);
    }
}
