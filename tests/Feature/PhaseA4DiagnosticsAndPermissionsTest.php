<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhaseA4DiagnosticsAndPermissionsTest extends TestCase
{
    use DatabaseTransactions;

    private function createOrderWithDispatches(): array
    {
        $category = Category::firstOrCreate(
            ['slug' => 'a4-diag-cat'],
            ['name' => 'Phase A4 Diag Category']
        );
        $product = Product::create([
            'name' => 'A4 Diag Product',
            'slug' => 'a4-diag-' . uniqid(),
            'sku' => 'A4DIAG-' . uniqid(),
            'price' => 900.00,
            'cost_price' => 400.00,
            'stock_quantity' => 20,
            'category_id' => $category->id,
            'is_active' => true,
        ]);

        $order = Order::create([
            'order_number' => 'ORD-A4-DIAG-' . rand(1000, 9999),
            'customer_name' => 'Nadia Hasan',
            'customer_email' => 'nadia.secret@example.com',
            'customer_phone' => '01733445566',
            'shipping_address' => ['address_line1' => 'House 7', 'city' => 'Dhaka', 'country' => 'Bangladesh'],
            'subtotal' => 900.00,
            'total_amount' => 900.00,
            'order_status' => 'delivered',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'origin_type' => 'web',
            'analytics_consent' => true,
            'marketing_consent' => true,
            'ga_client_id' => '111222333.1700000333',
            'fbp' => 'fb.1.1700000333.88990011',
            'ip_address' => '103.55.66.77',
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 900.00,
            'quantity' => 1,
            'total_price' => 900.00,
        ]);

        $failedDispatch = ConversionDispatch::create([
            'order_id' => $order->id,
            'provider' => ConversionDispatch::PROVIDER_GA4_MP,
            'event_name' => ConversionDispatch::EVENT_PURCHASE,
            'idempotency_key' => 'ga4_mp:purchase:order:' . $order->id,
            'event_id' => 'purchase_' . $order->order_number,
            'transaction_id' => $order->order_number,
            'currency' => 'BDT',
            'value' => 900.00,
            'status' => ConversionDispatch::STATUS_FAILED,
            'attempts' => 1,
            'http_status' => 503,
            'last_error' => 'Temporary upstream timeout',
            'request_payload' => [
                'event_name' => 'purchase',
                'has_client_id' => true,
                'value' => 900.00,
            ],
        ]);

        return [$order, $failedDispatch];
    }

    public function test_diagnostics_rbac_permits_analytics_view_read_only_and_restricts_retry_or_config_to_settings_manage(): void
    {
        $baselineFailed = ConversionDispatch::where('status', ConversionDispatch::STATUS_FAILED)->count();
        [$order, $failedDispatch] = $this->createOrderWithDispatches();

        $noAccessStaff = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['products.view'],
        ]);
        Sanctum::actingAs($noAccessStaff, ['admin:access']);
        $this->getJson('/api/admin/integrations/conversion-dispatches')->assertStatus(403);

        $analyst = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['analytics.view'],
        ]);
        Sanctum::actingAs($analyst, ['admin:access']);

        $diagRes = $this->getJson('/api/admin/integrations/conversion-dispatches')->assertOk();
        $diagRes->assertJsonPath('dispatches.data.0.id', $failedDispatch->id);
        $diagRes->assertJsonPath('summary.failed', $baselineFailed + 1);

        // Must NOT expose any customer email, phone, IP, or SHA-256 PII hashes
        $rawDiag = json_encode($diagRes->json());
        $this->assertStringNotContainsString('nadia.secret@example.com', $rawDiag);
        $this->assertStringNotContainsString('01733445566', $rawDiag);
        $this->assertStringNotContainsString('103.55.66.77', $rawDiag);

        // Read-only analyst cannot retry, recover, or mutate integration config
        $this->postJson("/api/admin/integrations/conversion-dispatches/{$failedDispatch->id}/retry")->assertStatus(403);
        $this->postJson('/api/admin/integrations/conversion-dispatches/recover')->assertStatus(403);
        $this->postJson('/api/admin/integrations/ga4/test')->assertStatus(403);

        // Order viewer sees sanitized conversion dispatches & masked fbp on order detail
        $orderViewer = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view'],
        ]);
        Sanctum::actingAs($orderViewer, ['admin:access']);
        $orderRes = $this->getJson("/api/admin/orders/{$order->id}")->assertOk();
        $orderRes->assertJsonPath('has_fbp', true);
        $orderRes->assertJsonPath('fbp', 'fb.••••0011');
        $this->assertStringNotContainsString('1700000333.88990011', json_encode($orderRes->json()));
        $orderRes->assertJsonPath('analytics_consent', true);
        $orderRes->assertJsonPath('marketing_consent', true);
        $orderRes->assertJsonPath('conversion_dispatches.0.id', $failedDispatch->id);

        // Authorized analytics.view user receives full unmasked fbp
        Sanctum::actingAs($analyst, ['admin:access']);
        $analyst->permissions = ['orders.view', 'analytics.view'];
        $analyst->save();
        $this->getJson("/api/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('fbp', 'fb.1.1700000333.88990011');
    }

    public function test_settings_manager_can_configure_live_test_and_retry_without_leaking_secrets(): void
    {
        [$order, $failedDispatch] = $this->createOrderWithDispatches();

        $settingsAdmin = User::factory()->create([
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['settings.manage'],
        ]);
        Sanctum::actingAs($settingsAdmin, ['admin:access']);

        // Configure GA4 with Measurement ID & MP API Secret
        $this->putJson('/api/admin/integrations/ga4', [
            'is_enabled' => true,
            'is_test_mode' => false,
            'credentials' => [
                'measurement_id' => 'G-A4ADMIN99',
                'api_secret' => 'ga4_top_secret_987654',
            ],
            'settings' => [
                'debug_mode' => false,
                'track_purchase' => true,
            ],
        ])->assertOk();

        // Configure Meta Pixel with CAPI Token
        $this->putJson('/api/admin/integrations/meta_pixel', [
            'is_enabled' => true,
            'is_test_mode' => true,
            'credentials' => [
                'pixel_id' => '1806216353748383',
                'access_token' => 'meta_top_secret_abcdef_123456',
                'test_event_code' => 'TEST999',
            ],
            'settings' => ['track_purchase' => true],
        ])->assertOk();

        // Public tracking endpoint MUST NEVER expose api_secret or access_token
        $publicScripts = $this->getJson('/api/integrations/tracking')->assertOk()->getContent();
        $this->assertStringNotContainsString('ga4_top_secret_987654', $publicScripts);
        $this->assertStringNotContainsString('meta_top_secret_abcdef_123456', $publicScripts);
        $this->assertStringNotContainsString('TEST999', $publicScripts);

        // Live endpoint tests against Http::fake()
        Http::fake([
            'https://www.google-analytics.com/debug/mp/collect*' => Http::response(['validationMessages' => []], 200),
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
            'https://graph.facebook.com/v26.0/*' => Http::response(['events_received' => 1], 200),
        ]);

        $this->postJson('/api/admin/integrations/ga4/test')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson('/api/admin/integrations/meta_pixel/test', ['is_test_mode' => true])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Manual retry succeeds on failed dispatch, then rejects repeat retry on already-sent dispatch
        $this->postJson("/api/admin/integrations/conversion-dispatches/{$failedDispatch->id}/retry")
            ->assertOk()
            ->assertJsonPath('dispatch.status', ConversionDispatch::STATUS_SENT);

        $this->postJson("/api/admin/integrations/conversion-dispatches/{$failedDispatch->id}/retry")
            ->assertStatus(422);

        Http::assertSent(fn ($req) => str_contains($req->url(), '/debug/mp/collect'));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'https://graph.facebook.com/v26.0/1806216353748383/events'));
    }
}
