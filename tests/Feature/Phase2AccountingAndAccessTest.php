<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\Category;
use App\Models\CustomerPayment;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAccessToken;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\Shipment;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\GuestOrderAccessService;
use App\Services\SalesInvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase2AccountingAndAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $customer;
    protected User $otherCustomer;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = User::create([
            'name' => 'Phase2 Super Admin',
            'email' => 'phase2.admin.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->customer = User::create([
            'name' => 'Phase2 Customer',
            'email' => 'phase2.cust.' . Str::random(8) . '@example.com',
            'phone' => '017' . random_int(10000000, 99999999),
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $this->otherCustomer = User::create([
            'name' => 'Phase2 Stranger',
            'email' => 'phase2.other.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'phase2-test-cat'],
            ['name' => 'Phase 2 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $category->id,
            'name' => 'Phase2 Test Device ' . Str::random(5),
            'slug' => 'phase2-dev-' . Str::random(8),
            'sku' => 'PH2-' . strtoupper(Str::random(6)),
            'price' => 1000.00,
            'cost_price' => 500.00,
            'stock_quantity' => 100,
            'is_active' => true,
        ]);

        // Ensure core GL accounts exist for standalone Order / Payment unit tests
        $requiredAccounts = [
            ['code' => '1010', 'name' => 'Cash on Hand', 'type' => 'asset'],
            ['code' => '1020', 'name' => 'Bank Accounts', 'type' => 'asset'],
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset'],
            ['code' => '1200', 'name' => 'Inventory Asset', 'type' => 'asset'],
            ['code' => '2100', 'name' => 'Tax Payable', 'type' => 'liability'],
            ['code' => '4000', 'name' => 'Sales Revenue', 'type' => 'revenue'],
            ['code' => '4100', 'name' => 'Sales Returns', 'type' => 'revenue'],
            ['code' => '5000', 'name' => 'Cost of Goods Sold', 'type' => 'expense'],
        ];
        foreach ($requiredAccounts as $acc) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $acc['code']],
                ['account_name' => $acc['name'], 'account_type' => $acc['type'], 'is_active' => true]
            );
        }
    }

    private function createAdminOrder(float $price = 1000.00, string $paymentMethod = 'cash_on_delivery', string $paymentStatus = 'pending'): Order
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        $res = $this->postJson('/api/admin/orders', [
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => $this->customer->phone,
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'House 42, Road 7',
                'city' => 'Dhaka',
                'postal_code' => '1212',
                'country' => 'Bangladesh',
            ],
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'order_status' => 'pending',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'quantity' => 1,
                ],
            ],
        ]);

        $res->assertStatus(201);
        $orderId = (int) $res->json('order.id');
        $order = Order::with(['items', 'salesInvoice', 'payments'])->findOrFail($orderId);
        if (!$order->user_id) {
            $order->user_id = $this->customer->id;
            $order->saveQuietly();
        }

        return $order;
    }

    public function test_crit01_refund_order_payment_never_triggers_collection_journal_entry_or_inflates_paid_amount(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash_on_delivery', 'pending');
        $baselineJeCount = JournalEntry::whereIn('reference_type', ['OrderPayment', 'CustomerPayment', 'OrderRefund'])->count();

        $refundPayment = OrderPayment::create([
            'order_id' => $order->id,
            'payment_number' => OrderPayment::generatePaymentNumber(),
            'payment_method' => 'cash_on_delivery',
            'provider' => 'manual',
            'type' => 'refund',
            'amount' => 400.00,
            'currency' => 'BDT',
            'status' => 'completed',
            'paid_at' => now(),
            'notes' => 'CRIT-01 regression check refund row',
        ]);

        $this->assertEquals(
            0,
            JournalEntry::where('reference_type', 'OrderPayment')->where('reference_id', $refundPayment->id)->count(),
            'Refund OrderPayment must NEVER post an OrderPayment collection JournalEntry.'
        );
        $this->assertEquals(
            $baselineJeCount,
            JournalEntry::whereIn('reference_type', ['OrderPayment', 'CustomerPayment', 'OrderRefund'])->count()
        );

        // Even calling AccountingService::postOrderPayment directly must ignore refund rows
        $this->assertNull(app(AccountingService::class)->postOrderPayment($refundPayment));

        $order->refresh();
        $this->assertEquals(0.00, $order->paid_amount);
        $this->assertNotEquals('paid', $order->payment_status);
    }

    public function test_crit01_admin_order_refund_endpoint_posts_only_refund_journal_entry_and_no_opay_je(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash', 'paid');

        // Confirm it had initial Order Sale JE
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $refundRes = $this->postJson("/api/admin/orders/{$order->id}/refund", [
            'amount' => 300.00,
            'reason' => 'Damaged accessory refund',
        ]);
        $refundRes->assertStatus(200);

        $refundPayments = OrderPayment::where('order_id', $order->id)->where('type', 'refund')->get();
        $this->assertCount(1, $refundPayments);

        $this->assertEquals(
            0,
            JournalEntry::where('reference_type', 'OrderPayment')->where('reference_id', $refundPayments->first()->id)->count(),
            'Refund flow must not generate OPAY collection journal entry.'
        );
        $this->assertEquals(
            1,
            JournalEntry::where('reference_type', 'OrderRefund')->where('reference_id', $order->id)->count()
        );
    }

    public function test_crit02_record_customer_payment_posts_single_authoritative_gl_entry_and_guards_overpayment_and_idempotency(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash_on_delivery', 'pending');
        $expectedTotal = (float) $order->total_amount;
        $partialAmount = round($expectedTotal / 2, 2);
        $remainingAmount = round($expectedTotal - $partialAmount, 2);

        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        // 1. Partial payment via receivables endpoint with idempotency key
        $idemKey = 'test-cpay-' . Str::random(10);
        $payload = [
            'order_id' => $order->id,
            'amount' => $partialAmount,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'reference_number' => 'REF-001',
            'notes' => 'Partial advance settlement',
        ];

        $res1 = $this->postJson('/api/admin/accounting/receivables/payment', $payload, [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $res1->assertStatus(201);

        $customerPaymentId = (int) $res1->json('payment.id');
        $this->assertGreaterThan(0, $customerPaymentId);

        // Replay with exact same X-Idempotency-Key returns same payment and posts ZERO additional JEs
        $resReplay = $this->postJson('/api/admin/accounting/receivables/payment', $payload, [
            'X-Idempotency-Key' => $idemKey,
        ]);
        $resReplay->assertStatus(201);
        $this->assertEquals($customerPaymentId, (int) $resReplay->json('payment.id'));

        $this->assertCount(1, CustomerPayment::where('order_id', $order->id)->get());
        $this->assertCount(1, OrderPayment::where('order_id', $order->id)->where('type', 'partial_payment')->get());
        $this->assertEquals(
            1,
            JournalEntry::where('reference_type', 'CustomerPayment')->where('reference_id', $customerPaymentId)->count(),
            'Must create exactly 1 CustomerPayment GL JournalEntry.'
        );

        $orderPayment = OrderPayment::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(
            0,
            JournalEntry::where('reference_type', 'OrderPayment')->where('reference_id', $orderPayment->id)->count(),
            'Must NOT create duplicate OPAY JournalEntry alongside CPAY JournalEntry.'
        );

        // Calling AccountingService directly again is idempotent for both CPAY and CPAY-tagged OPAY
        app(AccountingService::class)->postCustomerPayment(CustomerPayment::findOrFail($customerPaymentId));
        $this->assertNull(app(AccountingService::class)->postOrderPayment($orderPayment));
        $this->assertEquals(
            1,
            JournalEntry::where('reference_type', 'CustomerPayment')->where('reference_id', $customerPaymentId)->count()
        );

        $order->refresh();
        $this->assertEquals('partially_paid', $order->payment_status);
        $this->assertEquals('partially_paid', $order->salesInvoice?->payment_status_snapshot);

        // 2. Overpayment beyond remaining balance must fail cleanly with 422
        $overpayRes = $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $order->id,
            'amount' => $remainingAmount + 50.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);
        $overpayRes->assertStatus(422);
        $this->assertCount(1, CustomerPayment::where('order_id', $order->id)->get());

        // 3. Collect exact remaining balance -> order & invoice become 'paid'
        $finalRes = $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $order->id,
            'amount' => $remainingAmount,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ], [
            'X-Idempotency-Key' => 'test-cpay-final-' . Str::random(8),
        ]);
        $finalRes->assertStatus(201);

        $order->refresh();
        $this->assertEquals('paid', $order->payment_status);
        $this->assertEquals('paid', $order->salesInvoice?->payment_status_snapshot);

        // 4. Subsequent collection against already-paid order must fail cleanly with 422
        $doubleCollectRes = $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $order->id,
            'amount' => 10.00,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);
        $doubleCollectRes->assertStatus(422);
    }

    public function test_admin_order_detail_and_search_resolve_numeric_id_order_number_and_invoice_number(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash_on_delivery', 'pending');
        $invoiceNumber = $order->salesInvoice?->invoice_number;
        $this->assertNotEmpty($invoiceNumber);

        // Non-privileged customer gets 403
        Sanctum::actingAs($this->customer, ['*']);
        $this->getJson("/api/admin/orders/{$order->id}")->assertStatus(403);

        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        // Show by numeric id
        $byId = $this->getJson("/api/admin/orders/{$order->id}");
        $byId->assertStatus(200)
            ->assertJsonPath('id', $order->id)
            ->assertJsonPath('order_number', $order->order_number)
            ->assertJsonPath('invoice_number', $invoiceNumber);

        // Show by order_number
        $byOrderNum = $this->getJson("/api/admin/orders/{$order->order_number}");
        $byOrderNum->assertStatus(200)
            ->assertJsonPath('id', $order->id)
            ->assertJsonPath('invoice_number', $invoiceNumber);

        // Unknown order returns 404
        $this->getJson('/api/admin/orders/ORD-DOES-NOT-EXIST-9999')->assertStatus(404);

        // Search orders index by invoice_number, order_number, and numeric id
        $searchInv = $this->getJson('/api/admin/orders?search=' . urlencode((string) $invoiceNumber));
        $searchInv->assertStatus(200);
        $this->assertContains($order->id, collect($searchInv->json('data'))->pluck('id')->all());

        $searchOrd = $this->getJson('/api/admin/orders?search=' . urlencode($order->order_number));
        $searchOrd->assertStatus(200);
        $this->assertContains($order->id, collect($searchOrd->json('data'))->pluck('id')->all());

        $searchNumeric = $this->getJson('/api/admin/orders?search=' . $order->id);
        $searchNumeric->assertStatus(200);
        $this->assertContains($order->id, collect($searchNumeric->json('data'))->pluck('id')->all());

        // Search sales index and export CSV by invoice_number
        $salesSearch = $this->getJson('/api/admin/sales?search=' . urlencode((string) $invoiceNumber));
        $salesSearch->assertStatus(200);
        $this->assertContains($order->id, collect($salesSearch->json('sales.data'))->pluck('id')->all());

        $exportRes = $this->get('/api/admin/sales/export?search=' . urlencode((string) $invoiceNumber));
        $exportRes->assertStatus(200);
        $csv = $exportRes->streamedContent();
        $this->assertStringContainsString('"Invoice #","Order #"', $csv);
        $this->assertStringContainsString((string) $invoiceNumber, $csv);
        $this->assertStringContainsString($order->order_number, $csv);
    }

    public function test_customer_invoice_endpoint_enforces_auth_immutability_and_read_only_safety(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash_on_delivery', 'pending');
        $originalCustomerName = $order->customer_name;
        $invoiceNumber = (string) $order->salesInvoice?->invoice_number;
        $this->assertNotEmpty($invoiceNumber);

        // Modify live Order customer_name afterward to prove invoice endpoint returns immutable snapshot
        $order->update(['customer_name' => 'Edited Order Contact']);

        // 1. Unauthenticated caller without email/phone gets 403
        auth()->forgetGuards();
        $unauth = $this->getJson("/api/orders/{$order->order_number}/invoice");
        $unauth->assertStatus(403);

        // 2. Unrelated customer gets 403
        Sanctum::actingAs($this->otherCustomer, ['*']);
        $stranger = $this->getJson("/api/orders/{$order->order_number}/invoice");
        $stranger->assertStatus(403);

        // 3. Cryptographic guest access token via X-Order-Access-Token header grants 200; query params rejected
        auth()->forgetGuards();
        $this->getJson("/api/orders/{$order->order_number}/invoice?email=" . urlencode($this->customer->email))->assertStatus(403);
        $this->getJson("/api/orders/{$order->order_number}/invoice?phone=" . urlencode($this->customer->phone))->assertStatus(403);

        $guestTokenData = app(GuestOrderAccessService::class)->issueTokenForOrder($order, OrderAccessToken::SCOPE_ORDER_AND_INVOICE);
        $guestTokenRes = $this->getJson("/api/orders/{$order->order_number}/invoice", [
            'X-Order-Access-Token' => $guestTokenData['raw_token'],
        ]);
        $guestTokenRes->assertStatus(200)
            ->assertJsonPath('invoice_number', $invoiceNumber)
            ->assertJsonPath('order_number', $order->order_number)
            ->assertJsonPath('customer.name', $originalCustomerName);

        // 4. Owner customer calling repeatedly produces 0 extra SalesInvoices and 0 extra JEs
        $invCountBefore = SalesInvoice::count();
        $jeCountBefore = JournalEntry::count();

        Sanctum::actingAs($this->customer, ['*']);
        for ($i = 0; $i < 3; $i++) {
            $ownerRes = $this->getJson("/api/orders/{$order->order_number}/invoice");
            $ownerRes->assertStatus(200)
                ->assertJsonPath('invoice_number', $invoiceNumber)
                ->assertJsonPath('customer.name', $originalCustomerName);
        }

        $this->assertEquals($invCountBefore, SalesInvoice::count());
        $this->assertEquals($jeCountBefore, JournalEntry::count());

        // 5. Draft / unissued invoice must return 404 and never auto-issue on customer read
        $draftOrder = Order::withoutEvents(function () {
            return Order::create([
                'user_id' => $this->customer->id,
                'order_number' => 'ORD-DRAFT-' . strtoupper(Str::random(6)),
                'customer_name' => $this->customer->name,
                'customer_email' => $this->customer->email,
                'customer_phone' => $this->customer->phone,
                'shipping_address' => ['full_name' => 'Draft', 'address_line1' => 'Rd 1', 'city' => 'Dhaka', 'postal_code' => '1200', 'country' => 'Bangladesh'],
                'subtotal' => 250.00,
                'total_amount' => 250.00,
                'payment_method' => 'cash_on_delivery',
                'payment_status' => 'unpaid',
                'order_status' => 'pending',
            ]);
        });
        app(SalesInvoiceService::class)->createDraftForOrder($draftOrder);

        $invBeforeDraftRead = SalesInvoice::where('status', '!=', SalesInvoice::STATUS_DRAFT)->count();
        $this->getJson("/api/orders/{$draftOrder->order_number}/invoice")->assertStatus(404);
        $this->assertEquals($invBeforeDraftRead, SalesInvoice::where('status', '!=', SalesInvoice::STATUS_DRAFT)->count());
    }

    public function test_email_templates_point_to_dashboard_and_dynamic_tracking_url(): void
    {
        $order = $this->createAdminOrder(1000.00, 'cash_on_delivery', 'pending');

        $deliveredHtml = view('emails.order_delivered', ['order' => $order])->render();
        $this->assertStringContainsString('/dashboard', $deliveredHtml);
        $this->assertStringNotContainsString('/account', $deliveredHtml);

        $shipmentWithUrl = new Shipment([
            'provider' => 'pathao',
            'tracking_code' => 'PAT-12345',
            'tracking_url' => 'https://merchant.pathao.com/tracking/PAT-12345',
            'cod_amount' => 1000,
        ]);
        $dispatchedHtml = view('emails.order_dispatched', [
            'order' => $order,
            'shipment' => $shipmentWithUrl,
        ])->render();
        $this->assertStringContainsString('https://merchant.pathao.com/tracking/PAT-12345', $dispatchedHtml);
        $this->assertStringNotContainsString('steadfast.com.bd/t/PAT-12345', $dispatchedHtml);
    }
}
