<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\Category;
use App\Models\CustomerPayment;
use App\Models\IdempotencyKey;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAccessToken;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\GuestOrderAccessService;
use App\Services\IdempotencyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase26SecurityAndIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $admin;
    protected User $customer;
    protected User $otherCustomer;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::create([
            'name' => 'Phase26 Super Admin',
            'email' => 'phase26.super.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->admin = User::create([
            'name' => 'Phase26 Admin',
            'email' => 'phase26.admin.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);

        $this->customer = User::create([
            'name' => 'Phase26 Customer',
            'email' => 'phase26.cust.' . Str::random(8) . '@example.com',
            'phone' => '017' . random_int(10000000, 99999999),
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $this->otherCustomer = User::create([
            'name' => 'Phase26 Other Customer',
            'email' => 'phase26.other.' . Str::random(8) . '@example.com',
            'phone' => '018' . random_int(10000000, 99999999),
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'phase26-cat'],
            ['name' => 'Phase 2.6 Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $category->id,
            'name' => 'Phase26 Device ' . Str::random(5),
            'slug' => 'phase26-dev-' . Str::random(8),
            'sku' => 'P26-' . strtoupper(Str::random(6)),
            'price' => 1000.00,
            'cost_price' => 500.00,
            'stock_quantity' => 100,
            'is_active' => true,
        ]);
    }

    private function createOrderForCustomer(string $paymentMethod = 'cash_on_delivery', string $paymentStatus = 'pending'): Order
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $res = $this->postJson('/api/admin/orders', [
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => $this->customer->phone,
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'Secret Street 99',
                'city' => 'Dhaka',
                'postal_code' => '1212',
                'country' => 'Bangladesh',
            ],
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'order_status' => 'pending',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ]);
        $res->assertStatus(201);

        $order = Order::with(['items', 'salesInvoice', 'payments'])->findOrFail((int) $res->json('order.id'));
        $order->user_id = $this->customer->id;
        $order->saveQuietly();

        return $order->fresh(['items', 'salesInvoice', 'payments']);
    }

    public function test_staff_authorization_matrix_for_order_and_invoice_access(): void
    {
        $order = $this->createOrderForCustomer();

        $staffOrdersView = User::create([
            'name' => 'Staff View',
            'email' => 'staff.view.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view'],
            'status' => 'active',
        ]);

        $staffOrdersManage = User::create([
            'name' => 'Staff Manage',
            'email' => 'staff.manage.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.manage'],
            'status' => 'active',
        ]);

        $staffNoPerms = User::create([
            'name' => 'Staff None',
            'email' => 'staff.none.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => [],
            'status' => 'active',
        ]);

        $staffUnrelatedPerms = User::create([
            'name' => 'Staff Products',
            'email' => 'staff.prod.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['products.view', 'blog.manage'],
            'status' => 'active',
        ]);

        $inactiveStaffWithOrdersPerm = User::create([
            'name' => 'Staff Inactive',
            'email' => 'staff.inact.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.manage'],
            'status' => 'suspended',
        ]);

        $routes = [
            "/api/orders/{$order->order_number}",
            "/api/orders/{$order->order_number}/invoice",
        ];

        // Allowed actors
        foreach ([$staffOrdersView, $staffOrdersManage, $this->admin, $this->superAdmin, $this->customer] as $allowedUser) {
            Sanctum::actingAs($allowedUser, ['*']);
            foreach ($routes as $url) {
                $this->getJson($url)->assertStatus(200);
            }
        }

        // Denied actors (no PII in error body)
        foreach ([$staffNoPerms, $staffUnrelatedPerms, $inactiveStaffWithOrdersPerm, $this->otherCustomer] as $deniedUser) {
            Sanctum::actingAs($deniedUser, ['*']);
            foreach ($routes as $url) {
                $res = $this->getJson($url);
                $res->assertStatus(403);
                $this->assertStringNotContainsString('Secret Street 99', $res->getContent());
                $this->assertStringNotContainsString((string) $order->salesInvoice?->invoice_number, $res->getContent());
            }
        }

        // Unauthenticated
        auth()->forgetGuards();
        foreach ($routes as $url) {
            $res = $this->getJson($url);
            $res->assertStatus(403);
            $this->assertStringNotContainsString('Secret Street 99', $res->getContent());
        }
    }

    public function test_guest_access_token_lifecycle_scope_expiry_revocation_and_privacy(): void
    {
        Mail::fake();
        auth()->forgetGuards();

        $guestEmail = 'guest.buyer.' . Str::random(6) . '@example.com';
        $guestPhone = '019' . random_int(10000000, 99999999);

        $checkoutRes = $this->postJson('/api/orders', [
            'customer_name' => 'Guest Privacy Buyer',
            'customer_email' => $guestEmail,
            'customer_phone' => $guestPhone,
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'full_name' => 'Guest Privacy Buyer',
                'address_line1' => 'Confidential Block C',
                'city' => 'Dhaka',
                'postal_code' => '1207',
                'country' => 'Bangladesh',
            ],
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ]);
        $checkoutRes->assertStatus(201);

        $orderNumber = (string) $checkoutRes->json('order.order_number');
        $rawToken = (string) $checkoutRes->json('guest_access_token');
        $this->assertSame(64, strlen($rawToken));

        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        // DB stores SHA-256 hash only, never raw token
        $tokenRow = OrderAccessToken::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(hash('sha256', $rawToken), $tokenRow->token_hash);
        $this->assertDatabaseMissing('order_access_tokens', ['token_hash' => $rawToken]);

        // Knowledge-based query params (?email=, ?phone=) and query-param ?token= are rejected cleanly (from attacker IP)
        $attacker = ['REMOTE_ADDR' => '203.0.113.10'];
        $this->withServerVariables($attacker)->getJson("/api/orders/{$orderNumber}?email=" . urlencode($guestEmail))->assertStatus(403);
        $this->withServerVariables($attacker)->getJson("/api/orders/{$orderNumber}?phone=" . urlencode($guestPhone))->assertStatus(403);
        $this->withServerVariables($attacker)->getJson("/api/orders/{$orderNumber}/invoice?email=" . urlencode($guestEmail))->assertStatus(403);
        $this->withServerVariables($attacker)->getJson("/api/orders/{$orderNumber}/invoice?phone=" . urlencode($guestPhone))->assertStatus(403);
        $this->withServerVariables($attacker)->getJson("/api/orders/{$orderNumber}/invoice?token=" . urlencode($rawToken))->assertStatus(403);

        // Valid X-Order-Access-Token grants read-only access with zero invoice/JE side effects (legitimate buyer IP)
        $buyer = ['REMOTE_ADDR' => '203.0.113.20'];
        $invBefore = SalesInvoice::count();
        $jeBefore = JournalEntry::count();

        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}", ['X-Order-Access-Token' => $rawToken])
            ->assertStatus(200)
            ->assertJsonPath('order_number', $orderNumber);

        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}/invoice", ['X-Order-Access-Token' => $rawToken])
            ->assertStatus(200)
            ->assertJsonPath('order_number', $orderNumber)
            ->assertJsonPath('customer.email', $guestEmail);

        $this->assertSame($invBefore, SalesInvoice::count());
        $this->assertSame($jeBefore, JournalEntry::count());
        $this->assertNotNull($tokenRow->fresh()->last_used_at);

        // Cross-order isolation: Order A's token cannot access Order B
        $otherOrder = $this->createOrderForCustomer();
        auth()->forgetGuards();
        $this->withServerVariables($buyer)->getJson("/api/orders/{$otherOrder->order_number}/invoice", ['X-Order-Access-Token' => $rawToken])
            ->assertStatus(403);

        // Scope restriction: invoice-scoped token authorizes /invoice but NOT order show
        $tokenService = app(GuestOrderAccessService::class);
        $invoiceOnly = $tokenService->issueTokenForOrder($order, OrderAccessToken::SCOPE_INVOICE);
        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}/invoice", ['X-Order-Access-Token' => $invoiceOnly['raw_token']])
            ->assertStatus(200);
        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}", ['X-Order-Access-Token' => $invoiceOnly['raw_token']])
            ->assertStatus(403);

        // Expired token rejected
        $tokenRow->update(['expires_at' => now()->subMinute()]);
        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}/invoice", ['X-Order-Access-Token' => $rawToken])
            ->assertStatus(403);

        // Revoked token rejected
        $tokenService->revokeAllForOrder($order);
        $this->withServerVariables($buyer)->getJson("/api/orders/{$orderNumber}/invoice", ['X-Order-Access-Token' => $invoiceOnly['raw_token']])
            ->assertStatus(403);

        // Guest access recovery endpoint emits email link for real email without revealing existence in HTTP response
        $reqMatch = $this->withServerVariables($buyer)->postJson("/api/orders/{$orderNumber}/guest-access-request", ['email' => $guestEmail]);
        $reqMatch->assertStatus(200);
        $this->assertStringNotContainsString($orderNumber, $reqMatch->getContent());
        Mail::assertSent(OrderConfirmationMail::class, function ($mail) use ($guestEmail, $orderNumber) {
            return $mail->hasTo($guestEmail) && str_contains((string) $mail->guestAccessUrl, "/order-confirmed?order_number={$orderNumber}#access_token=");
        });

        $reqMismatch = $this->postJson('/api/orders/ORD-NONEXISTENT-0001/guest-access-request', ['email' => 'wrong@example.com']);
        $reqMismatch->assertStatus(200);
        $this->assertSame($reqMatch->json('message'), $reqMismatch->json('message'));

        // Public track still omits invoice_number and PII
        $trackRes = $this->getJson("/api/orders/track/{$orderNumber}")->assertStatus(200);
        $this->assertNull($trackRes->json('invoice_number'));
    }

    public function test_idempotency_service_validates_request_hash_and_rejects_mismatched_reuse(): void
    {
        $orderA = $this->createOrderForCustomer();
        $orderB = $this->createOrderForCustomer();
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        $idemKey = 'hash-test-' . Str::random(10);
        $payloadA = [
            'order_id' => $orderA->id,
            'amount' => 400.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'notes' => 'First call',
        ];

        $res1 = $this->postJson('/api/admin/accounting/receivables/payment', $payloadA, [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $res1->assertStatus(201);
        $cpayId = (int) $res1->json('payment.id');

        // Reordered keys with identical values MUST replay cleanly
        $reorderedPayloadA = [
            'notes' => 'First call',
            'payment_date' => now()->toDateString(),
            'payment_method' => 'cash',
            'amount' => 400.00,
            'order_id' => $orderA->id,
        ];
        $replay = $this->postJson('/api/admin/accounting/receivables/payment', $reorderedPayloadA, [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $replay->assertStatus(201)->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($cpayId, (int) $replay->json('payment.id'));

        // Mismatch: different amount -> 409 Conflict
        $diffAmount = $this->postJson('/api/admin/accounting/receivables/payment', array_merge($payloadA, ['amount' => 300.00]), [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $diffAmount->assertStatus(409);

        // Mismatch: different order -> 409 Conflict
        $diffOrder = $this->postJson('/api/admin/accounting/receivables/payment', array_merge($payloadA, ['order_id' => $orderB->id]), [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $diffOrder->assertStatus(409);

        // Mismatch: different payment method -> 409 Conflict
        $diffMethod = $this->postJson('/api/admin/accounting/receivables/payment', array_merge($payloadA, ['payment_method' => 'bank_transfer']), [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $diffMethod->assertStatus(409);

        // Zero extra financial or idempotency mutations
        $this->assertCount(1, CustomerPayment::where('order_id', $orderA->id)->get());
        $this->assertCount(0, CustomerPayment::where('order_id', $orderB->id)->get());
        $this->assertSame(1, JournalEntry::where('reference_type', 'CustomerPayment')->where('reference_id', $cpayId)->count());
        $this->assertSame(1, IdempotencyKey::where('key', 'custpay:' . $idemKey)->count());

        // Failed initial call deletes key so corrected retry succeeds
        $retryKey = 'retry-' . Str::random(10);
        try {
            IdempotencyService::run($retryKey, ['step' => 1], function () {
                throw new \RuntimeException('Transient failure');
            });
            $this->fail('Expected exception not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Transient failure', $e->getMessage());
        }
        $this->assertNull(IdempotencyKey::where('key', $retryKey)->first());

        $retryOk = IdempotencyService::run($retryKey, ['step' => 1], fn () => response()->json(['ok' => true], 201));
        $this->assertSame(201, $retryOk->getStatusCode());
    }

    public function test_legacy_admin_record_payment_enforces_locking_overpayment_state_and_idempotency(): void
    {
        $order = $this->createOrderForCustomer('cash_on_delivery', 'pending');
        $total = (float) $order->total_amount;
        $firstHalf = round($total * 0.4, 2);
        $secondPart = round($total - $firstHalf, 2);

        // Restricted staff gets 403
        $limitedStaff = User::create([
            'name' => 'Limited',
            'email' => 'lim.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view'],
            'status' => 'active',
        ]);
        Sanctum::actingAs($limitedStaff, ['admin:access']);
        $this->postJson("/api/admin/orders/{$order->id}/payments", ['amount' => $firstHalf])->assertStatus(403);

        Sanctum::actingAs($this->admin, ['admin:access']);

        // 1. Partial COD payment succeeds (200) and syncs Order + Invoice
        $key1 = 'leg-' . Str::random(8);
        $res1 = $this->postJson("/api/admin/orders/{$order->id}/payments", [
            'amount' => $firstHalf,
            'reference' => 'COD-PART-1',
        ], ['X-Idempotency-Key' => $key1]);
        $res1->assertStatus(200);

        $order->refresh();
        $this->assertSame('partially_paid', $order->payment_status);
        $this->assertSame('partially_paid', $order->salesInvoice?->payment_status_snapshot);

        // Replay with same key returns cached response without duplicate OPAY or JE
        $resReplay = $this->postJson("/api/admin/orders/{$order->id}/payments", [
            'amount' => $firstHalf,
            'reference' => 'COD-PART-1',
        ], ['X-Idempotency-Key' => $key1]);
        $resReplay->assertStatus(200)->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertCount(1, OrderPayment::where('order_id', $order->id)->get());

        // Mismatched amount on same key -> 409 Conflict
        $this->postJson("/api/admin/orders/{$order->id}/payments", [
            'amount' => 100.00,
            'reference' => 'COD-PART-1',
        ], ['X-Idempotency-Key' => $key1])->assertStatus(409);

        // 2. Overpayment beyond remaining balance rejected with 422
        $this->postJson("/api/admin/orders/{$order->id}/payments", [
            'amount' => $secondPart + 25.00,
        ])->assertStatus(422);

        // 3. Collect exact remaining balance -> Order + Invoice become 'paid'
        $this->postJson("/api/admin/orders/{$order->id}/payments", [
            'amount' => $secondPart,
        ])->assertStatus(200);

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('paid', $order->salesInvoice?->payment_status_snapshot);

        // 4. Subsequent attempt on already-paid order -> 422
        $this->postJson("/api/admin/orders/{$order->id}/payments", ['amount' => 10.00])->assertStatus(422);

        // Verify GL JEs exist cleanly and are balanced
        $opayIds = OrderPayment::where('order_id', $order->id)->pluck('id')->all();
        $this->assertCount(2, $opayIds);
        $jes = JournalEntry::where('reference_type', 'OrderPayment')->whereIn('reference_id', $opayIds)->with('lines')->get();
        $this->assertCount(2, $jes);
        foreach ($jes as $je) {
            $this->assertEqualsWithDelta($je->lines->sum('debit'), $je->lines->sum('credit'), 0.01);
        }

        // 5. Cancelled order & online gateway order -> 422
        $cancelled = $this->createOrderForCustomer('cash_on_delivery', 'pending');
        Sanctum::actingAs($this->admin, ['admin:access']);
        $cancelled->update(['order_status' => 'cancelled']);
        $this->postJson("/api/admin/orders/{$cancelled->id}/payments", ['amount' => 100])->assertStatus(422);

        $online = $this->createOrderForCustomer('sslcommerz', 'pending');
        Sanctum::actingAs($this->admin, ['admin:access']);
        $this->postJson("/api/admin/orders/{$online->id}/payments", ['amount' => 100])->assertStatus(422);
    }

    public function test_dedicated_order_invoice_rate_limiter_protects_against_enumeration(): void
    {
        $order = $this->createOrderForCustomer();
        auth()->forgetGuards();
        $testIp = '198.51.100.' . random_int(10, 240);

        // 10 requests allowed for target order by guest IP; 11th triggers 429
        for ($i = 0; $i < 10; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
                ->getJson("/api/orders/{$order->order_number}/invoice");
            $this->assertSame(403, $res->status());
        }

        $throttled = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
            ->getJson("/api/orders/{$order->order_number}/invoice");
        $throttled->assertStatus(429);

        // Checkout rate limit (order-checkout) remains independent from order-invoice limit
        $checkout = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
            ->postJson('/api/orders', [
            'customer_name' => 'Independent Checkout User',
            'customer_email' => 'indep.' . Str::random(5) . '@example.com',
            'customer_phone' => '017' . random_int(10000000, 99999999),
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'full_name' => 'Independent Checkout User',
                'address_line1' => 'Rd 2',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ]);
        $checkout->assertStatus(201);
    }
}
