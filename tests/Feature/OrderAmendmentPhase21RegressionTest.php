<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Category;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\RefundAdjustment;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryCostingService;
use App\Services\OrderAmendmentService;
use App\Services\SalesInvoiceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class OrderAmendmentPhase21RegressionTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $customer;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('ecommerce_test', DB::selectOne('SELECT DATABASE() AS db')->db);

        $this->admin = User::firstOrCreate(
            ['email' => 'phase21_amend_admin@example.com'],
            [
                'name' => 'Phase21 Admin',
                'password' => Hash::make('Secret123!'),
                'role' => 'super_admin',
                'status' => 'active',
            ]
        );

        $this->customer = User::firstOrCreate(
            ['email' => 'phase21_amend_cust@example.com'],
            [
                'name' => 'Phase21 Customer',
                'password' => Hash::make('Secret123!'),
                'role' => 'customer',
                'status' => 'active',
            ]
        );

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase21-amend-cat'],
            ['name' => 'Phase21 Amend Cat']
        );

        if ((string) Setting::get('vat_enabled', '0') !== '0') {
            Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '0']);
        }
    }

    private function makeProductWithLayers(array $layersSpec, float $price = 500.00): Product
    {
        $totalQty = array_sum(array_column($layersSpec, 'qty'));
        $product = Product::create([
            'name' => 'P21 SKU ' . Str::random(5),
            'slug' => 'p21-sku-' . strtolower(Str::random(8)),
            'sku' => 'P21-' . strtoupper(Str::random(6)),
            'category_id' => $this->category->id,
            'price' => $price,
            'cost_price' => $layersSpec[0]['cost'] ?? 100.00,
            'stock_quantity' => $totalQty,
            'is_active' => true,
            'description' => 'Phase 2.1 test SKU',
        ]);

        foreach ($layersSpec as $idx => $spec) {
            $layer = InventoryCostLayer::create([
                'product_id' => $product->id,
                'variant_id' => null,
                'unit_cost' => $spec['cost'],
                'initial_quantity' => $spec['qty'],
                'remaining_quantity' => $spec['qty'],
                'is_depleted' => $spec['qty'] <= 0,
            ]);
            $layer->created_at = now()->subMinutes(10 - $idx);
            $layer->save();
        }

        return $product;
    }

    private function createOrder(
        array $itemsSpec,
        string $orderStatus = 'confirmed',
        string $paymentMethod = 'cash_on_delivery',
        float $prepaidAmount = 0.00,
        float $shipping = 0.00,
        float $discount = 0.00,
        ?Promotion $promo = null,
        array $promoDetails = [],
        string $orderSource = 'online'
    ): Order {
        $subtotal = 0.00;
        foreach ($itemsSpec as $spec) {
            $subtotal = round($subtotal + ($spec['unit_price'] * $spec['quantity']), 2);
        }
        $total = max(0.00, round($subtotal - $discount + $shipping, 2));

        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_source' => $orderSource,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01711000222',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'House 7, Gulshan',
                'city' => 'Dhaka',
                'postal_code' => '1212',
                'country' => 'Bangladesh',
            ],
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'shipping_amount' => $shipping,
            'tax_amount' => 0.00,
            'store_credit_amount' => 0.00,
            'total_amount' => $total,
            'payment_status' => 'pending',
            'payment_method' => $paymentMethod,
            'order_status' => $orderStatus,
            'promotion_id' => $promo?->id,
            'promotion_discount_details' => $promoDetails,
        ]);

        foreach ($itemsSpec as $spec) {
            /** @var Product $p */
            $p = $spec['product'];
            /** @var ?ProductVariant $v */
            $v = $spec['variant'] ?? null;
            $lineTotal = round($spec['unit_price'] * $spec['quantity'], 2);

            $order->items()->create([
                'product_id' => $p->id,
                'variant_id' => $v?->id,
                'product_name' => $p->name,
                'product_sku' => $v ? $v->sku : $p->sku,
                'variant_name' => $v?->name,
                'unit_price' => $spec['unit_price'],
                'original_unit_price' => $spec['unit_price'],
                'quantity' => $spec['quantity'],
                'total_price' => $lineTotal,
                'discount_amount' => 0.00,
                'tax_amount' => 0.00,
                'net_total' => $lineTotal,
            ]);
        }

        app(SalesInvoiceService::class)->issueForOrder($order, $this->admin->id);
        $order = InventoryCostingService::fulfillOrderAndComputeCogs($order);

        if ($prepaidAmount > 0) {
            $order->recordPayment(
                amount: $prepaidAmount,
                paymentMethod: $paymentMethod === 'cash_on_delivery' ? 'bkash' : $paymentMethod,
                type: $prepaidAmount >= $total ? 'full_payment' : 'partial_payment',
                provider: $paymentMethod === 'cash_on_delivery' ? 'bkash' : $paymentMethod,
                transactionId: 'P21-' . strtoupper(Str::random(6)),
                notes: 'Initial pre-delivery payment',
                userId: $this->admin->id,
                status: 'completed'
            );
        }

        return $order->fresh(['items.costLayers', 'salesInvoice', 'payments']);
    }

    public function test_non_cod_partial_payment_amendment_delivery_1100_routing_and_full_reconciliation(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $before = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk()->json('channels');
        $base1100Gl = (float) $before['accounts_receivable']['gl_balance'];
        $base1100Sub = (float) $before['accounts_receivable']['subledger_balance'];
        $base1120Gl = (float) $before['courier_cod_clearing']['gl_balance'];
        $base1120Sub = (float) $before['courier_cod_clearing']['subledger_balance'];
        $base2020Gl = (float) $before['customer_advances']['gl_balance'];
        $base2020Sub = (float) $before['customer_advances']['subledger_balance'];

        $product = $this->makeProductWithLayers([['qty' => 5, 'cost' => 200.00]], 500.00);

        // Non-COD (bkash) order: total 1000, partial advance 400 sitting in GL 2020
        $order = $this->createOrder(
            [['product' => $product, 'quantity' => 2, 'unit_price' => 500.00]],
            'confirmed',
            'bkash',
            400.00
        );

        // Pre-delivery check: 400 in 2020 (both GL & sub), 0 added to 1100 subledger!
        $preCheck = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk()->json('channels');
        $this->assertEqualsWithDelta($base2020Gl + 400.00, (float) $preCheck['customer_advances']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base2020Sub + 400.00, (float) $preCheck['customer_advances']['subledger_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Gl, (float) $preCheck['accounts_receivable']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Sub, (float) $preCheck['accounts_receivable']['subledger_balance'], 0.01);

        // Amend UP to 3 units (total 1500, partial paid 400, outstanding 1100) while still pre-delivery
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer added 3rd unit on partially prepaid bkash order',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_status', 'partially_paid')
            ->assertJsonPath('financial_summary.outstanding_balance', 1100);

        // Pre-delivery after upward amendment: 1100 still MUST NOT leak into A/R 1100 subledger!
        $midCheck = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk()->json('channels');
        $this->assertEqualsWithDelta($base2020Gl + 400.00, (float) $midCheck['customer_advances']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base2020Sub + 400.00, (float) $midCheck['customer_advances']['subledger_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Gl, (float) $midCheck['accounts_receivable']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Sub, (float) $midCheck['accounts_receivable']['subledger_balance'], 0.01);

        // Deliver without collecting 1100 yet -> ORD-SALE must Dr 2020 = 400 + Dr 1100 = 1100, NOT 1120!
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'shipped'])->assertOk();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'delivered'])->assertOk();
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');

        $this->assertSame(400.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2020')?->debit);
        $this->assertSame(1100.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1100')?->debit);
        $this->assertNull($saleJe->lines->first(fn ($l) => $l->account->account_code === '1120'));
        $this->assertSame(1500.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4010')?->credit);

        // Reconciliation after delivery: 2020 drops back to baseline, BOTH 1100 GL & 1100 subledger +1100, 1120 untouched!
        $delivCheck = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk()->json('channels');
        $this->assertEqualsWithDelta($base2020Gl, (float) $delivCheck['customer_advances']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base2020Sub, (float) $delivCheck['customer_advances']['subledger_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Gl + 1100.00, (float) $delivCheck['accounts_receivable']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Sub + 1100.00, (float) $delivCheck['accounts_receivable']['subledger_balance'], 0.01);
        $this->assertEqualsWithDelta($base1120Gl, (float) $delivCheck['courier_cod_clearing']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base1120Sub, (float) $delivCheck['courier_cod_clearing']['subledger_balance'], 0.01);

        // Collect remaining 1100 via A/R customer payment -> MUST credit 1100 (NOT 2020) and zero out both GL & subledger
        $bank = BankAccount::first();
        $this->postJson('/api/admin/accounting/receivables/payment', [
            'order_id' => $order->id,
            'amount' => 1100.00,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $bank?->id,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'AR-P21-01',
        ], ['X-Idempotency-Key' => 'p21-ar-' . Str::random(6)])->assertStatus(201);

        $finalCheck = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk()->json('channels');
        $this->assertEqualsWithDelta($base2020Gl, (float) $finalCheck['customer_advances']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base2020Sub, (float) $finalCheck['customer_advances']['subledger_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Gl, (float) $finalCheck['accounts_receivable']['gl_balance'], 0.01);
        $this->assertEqualsWithDelta($base1100Sub, (float) $finalCheck['accounts_receivable']['subledger_balance'], 0.01);
        $this->assertSame(1, JournalEntry::where('idempotency_key', "ORD-SALE-{$order->id}")->count());
    }

    public function test_inline_supplemental_payment_and_strict_fingerprint_conflicts(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $product = $this->makeProductWithLayers([['qty' => 6, 'cost' => 150.00]], 500.00);
        $order = $this->createOrder(
            [['product' => $product, 'quantity' => 2, 'unit_price' => 500.00]],
            'confirmed',
            'bkash',
            1000.00
        );

        // Amend up to 3 units (total 1500) WITH inline supplemental_payment of 500
        $httpKey = 'inline-sup-' . Str::random(8);
        $payload = [
            'reason' => 'Add 3rd unit with immediate bkash collection',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'supplemental_payment' => [
                'amount' => 500.00,
                'payment_method' => 'bkash',
                'transaction_id' => 'BK-INL-001',
            ],
        ];

        $res1 = $this->withHeader('X-Idempotency-Key', $httpKey)
            ->postJson("/api/admin/orders/{$order->id}/amendments", $payload)
            ->assertStatus(201);

        $res1->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('current_invoice.payment_status_snapshot', 'paid')
            ->assertJsonPath('financial_summary.paid_amount', 1500)
            ->assertJsonPath('financial_summary.outstanding_balance', 0);

        $this->assertSame(2, OrderPayment::where('order_id', $order->id)->where('status', 'completed')->count());

        // Identical HTTP replay -> cached 201 + X-Idempotency-Replayed
        $this->withHeader('X-Idempotency-Key', $httpKey)
            ->postJson("/api/admin/orders/{$order->id}/amendments", $payload)
            ->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true');

        // Changed supplemental_payment or changed reason with same HTTP key -> 409 Conflict
        $changedSup = $payload;
        $changedSup['supplemental_payment']['amount'] = 300.00;
        $this->withHeader('X-Idempotency-Key', $httpKey)
            ->postJson("/api/admin/orders/{$order->id}/amendments", $changedSup)
            ->assertStatus(409);

        // Direct service-level idempotency fingerprint check (including supplemental_payment, reason, price_override_reason)
        $srvKey = 'srv-fp-' . Str::random(8);
        $srv = app(OrderAmendmentService::class);
        $srvPayload = [
            'reason' => 'Service level inline supplemental test',
            'idempotency_key' => $srvKey,
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 480.00, 'price_override_reason' => 'Tier discount approval']],
            'supplemental_payment' => ['amount' => 420.00, 'payment_method' => 'bkash', 'transaction_id' => 'BK-SRV-2'],
        ];

        $first = $srv->commit($order->fresh(), $srvPayload, $this->admin);
        $replay = $srv->commit($order->fresh(), $srvPayload, $this->admin);
        $this->assertFalse($first['idempotent_replay']);
        $this->assertTrue($replay['idempotent_replay']);

        // Changing reason on same service idempotency_key -> ConflictHttpException
        $diffReason = $srvPayload;
        $diffReason['reason'] = 'Different reason tampering';
        try {
            $srv->commit($order->fresh(), $diffReason, $this->admin);
            $this->fail('Expected ConflictHttpException when reason differs on service idempotency_key.');
        } catch (ConflictHttpException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Changing supplemental_payment.amount on same service key -> ConflictHttpException
        $diffSup = $srvPayload;
        $diffSup['supplemental_payment']['amount'] = 200.00;
        try {
            $srv->commit($order->fresh(), $diffSup, $this->admin);
            $this->fail('Expected ConflictHttpException when supplemental_payment differs on service idempotency_key.');
        } catch (ConflictHttpException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Changing price_override_reason on same service key -> ConflictHttpException
        $diffOvr = $srvPayload;
        $diffOvr['items'][0]['price_override_reason'] = 'Different override excuse';
        try {
            $srv->commit($order->fresh(), $diffOvr, $this->admin);
            $this->fail('Expected ConflictHttpException when price_override_reason differs on service idempotency_key.');
        } catch (ConflictHttpException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_promotion_and_shipping_recalculation_synchronizes_promotion_discount_details_before_delivery(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $promo = Promotion::create([
            'name' => 'Free Shipping Over 1000',
            'slug' => 'freeship-1k-' . strtolower(Str::random(6)),
            'promotion_type' => 'discount_code',
            'code' => 'FREESHIP1K-' . strtoupper(Str::random(4)),
            'discount_type' => 'free_shipping',
            'discount_value' => 0.00,
            'min_order_amount' => 1000.00,
            'applies_to' => 'shipping',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addMonth(),
        ]);

        $product = $this->makeProductWithLayers([['qty' => 6, 'cost' => 200.00]], 600.00);
        // Initial subtotal 1200 >= 1000 qualifies for free_shipping (shipping=0, discount_amount in promo details=60)
        $order = $this->createOrder(
            [['product' => $product, 'quantity' => 2, 'unit_price' => 600.00]],
            'confirmed',
            'cash_on_delivery',
            0.00,
            0.00,
            0.00,
            $promo,
            [[
                'promotion_id' => $promo->id,
                'title' => $promo->name,
                'discount_type' => 'free_shipping',
                'discount_amount' => 60.00,
            ]]
        );

        // Amend down to 1 unit (600 < 1000) with recalculate_promotions + recalculate shipping
        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Dropped below free shipping threshold',
            'repricing_mode' => 'recalculate_promotions',
            'shipping_mode' => 'recalculate',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $res->assertJsonPath('order.shipping_amount', 60)
            ->assertJsonPath('order.total_amount', 660)
            ->assertJsonPath('order.promotion_discount_details', [])
            ->assertJsonPath('order.promotion_id', null);

        // Deliver order -> Sale JE MUST NOT post stale 4090 / double 4030 shipping promo!
        $order->refresh();
        $order->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $saleJe->load('lines.account');

        $this->assertNull($saleJe->lines->first(fn ($l) => $l->account->account_code === '4090'));
        $this->assertSame(60.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4030')?->credit);
        $this->assertSame(600.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4010')?->credit);
        $this->assertSame(660.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1120')?->debit);

        // Also test proportional discount scaling updates promotion_discount_details and clear_discount wipes it cleanly
        $pctPromo = Promotion::create([
            'name' => '10% Off Order',
            'slug' => 'pct10-' . strtolower(Str::random(6)),
            'promotion_type' => 'discount_code',
            'code' => 'PCT10-' . strtoupper(Str::random(4)),
            'discount_type' => 'percentage',
            'discount_value' => 10.00,
            'applies_to' => 'entire_order',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addMonth(),
        ]);

        $order2 = $this->createOrder(
            [['product' => $product, 'quantity' => 2, 'unit_price' => 600.00]],
            'confirmed',
            'cash_on_delivery',
            0.00,
            0.00,
            120.00,
            $pctPromo,
            [[
                'promotion_id' => $pctPromo->id,
                'title' => $pctPromo->name,
                'discount_type' => 'percentage',
                'discount_amount' => 120.00,
            ]]
        );

        $propRes = $this->postJson("/api/admin/orders/{$order2->id}/amendments", [
            'reason' => 'Increase qty to 3 with proportional promo scaling',
            'repricing_mode' => 'proportional',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertStatus(201);

        $propRes->assertJsonPath('order.discount_amount', 180)
            ->assertJsonPath('order.promotion_discount_details.0.discount_amount', 180);

        $clrRes = $this->postJson("/api/admin/orders/{$order2->id}/amendments", [
            'reason' => 'Admin cleared promo discount explicitly',
            'repricing_mode' => 'clear_discount',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(201);

        $clrRes->assertJsonPath('order.discount_amount', 0)
            ->assertJsonPath('order.promotion_discount_details', [])
            ->assertJsonPath('order.promotion_id', null);
    }

    public function test_four_sequential_variant_amendments_and_subsequent_cancellation_preserve_fifo_and_lineage(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $product = Product::create([
            'name' => 'Sequential Variant Pro ' . Str::random(4),
            'slug' => 'seq-var-' . strtolower(Str::random(8)),
            'sku' => 'SVP-' . strtoupper(Str::random(5)),
            'category_id' => $this->category->id,
            'price' => 500.00,
            'cost_price' => 100.00,
            'stock_quantity' => 9,
            'is_active' => true,
            'description' => 'Sequential FIFO variant test',
        ]);

        $vA = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Alpha',
            'sku' => $product->sku . '-A',
            'price' => 500.00,
            'cost_price' => 100.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $vB = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Beta',
            'sku' => $product->sku . '-B',
            'price' => 600.00,
            'cost_price' => 200.00,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);

        $lA1 = InventoryCostLayer::create(['product_id' => $product->id, 'variant_id' => $vA->id, 'unit_cost' => 100.00, 'initial_quantity' => 2, 'remaining_quantity' => 2, 'is_depleted' => false]);
        $lA1->created_at = now()->subMinutes(20);
        $lA1->save();

        $lA2 = InventoryCostLayer::create(['product_id' => $product->id, 'variant_id' => $vA->id, 'unit_cost' => 150.00, 'initial_quantity' => 3, 'remaining_quantity' => 3, 'is_depleted' => false]);
        $lA2->created_at = now()->subMinutes(10);
        $lA2->save();

        $lB1 = InventoryCostLayer::create(['product_id' => $product->id, 'variant_id' => $vB->id, 'unit_cost' => 200.00, 'initial_quantity' => 4, 'remaining_quantity' => 4, 'is_depleted' => false]);

        // Initial order: 3 x vA -> consumes lA1(2@100) + lA2(1@150) = 350 COGS; vA=2, vB=4, parent=6
        $order = $this->createOrder([
            ['product' => $product, 'variant' => $vA, 'quantity' => 3, 'unit_price' => 500.00],
        ], 'confirmed');
        $product->syncStockFromVariants();
        $inv1 = $order->salesInvoice;

        // AMD 1 (increase 3 -> 4): consumes 1 more from lA2@150 -> COGS 500; vA=1, lA2=1
        $a1 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Step 1 increase vA 3 to 4',
            'items' => [['product_id' => $product->id, 'variant_id' => $vA->id, 'quantity' => 4]],
        ])->assertStatus(201);
        $inv2Id = $a1->json('current_invoice.id');
        $this->assertSame(1, $vA->fresh()->stock_quantity);
        $this->assertSame(1, (int) $lA2->fresh()->remaining_quantity);

        // AMD 2 (decrease 4 -> 2): releases 2 from lA2@150 in LIFO -> COGS 200; vA=3, lA1=0, lA2=3
        $a2 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Step 2 decrease vA 4 to 2',
            'items' => [['product_id' => $product->id, 'variant_id' => $vA->id, 'quantity' => 2]],
        ])->assertStatus(201);
        $inv3Id = $a2->json('current_invoice.id');
        $this->assertSame(3, $vA->fresh()->stock_quantity);
        $this->assertSame(0, (int) $lA1->fresh()->remaining_quantity);
        $this->assertSame(3, (int) $lA2->fresh()->remaining_quantity);

        // AMD 3 (variant swap: remove vA 2->0, add vB 0->2): vA restores lA1(2@100) -> vA=5, lA1=2, lA2=3; vB consumes 2@200 -> vB=2, lB1=2, COGS=400
        $a3 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Step 3 swap vA to vB',
            'items' => [['product_id' => $product->id, 'variant_id' => $vB->id, 'quantity' => 2]],
        ])->assertStatus(201);
        $inv4Id = $a3->json('current_invoice.id');
        $this->assertSame(5, $vA->fresh()->stock_quantity);
        $this->assertSame(2, $vB->fresh()->stock_quantity);
        $this->assertSame(7, $product->fresh()->stock_quantity);
        $this->assertSame(2, (int) $lA1->fresh()->remaining_quantity);
        $this->assertSame(3, (int) $lA2->fresh()->remaining_quantity);
        $this->assertSame(2, (int) $lB1->fresh()->remaining_quantity);

        // AMD 4 (re-increase / re-add vA 0->3 alongside vB 2): vA MUST consume restored lA1(2@100) FIRST then lA2(1@150) => +350 COGS (total 750)
        $a4 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Step 4 re-add vA x3 alongside vB x2',
            'items' => [
                ['product_id' => $product->id, 'variant_id' => $vB->id, 'quantity' => 2],
                ['product_id' => $product->id, 'variant_id' => $vA->id, 'quantity' => 3],
            ],
        ])->assertStatus(201);
        $inv5Id = $a4->json('current_invoice.id');
        $a4->assertJsonPath('amendment.cogs_delta', 350)
            ->assertJsonPath('current_invoice.revision_number', 5)
            ->assertJsonPath('current_invoice.previous_invoice_id', $inv4Id);

        $this->assertSame(2, $vA->fresh()->stock_quantity);
        $this->assertSame(2, $vB->fresh()->stock_quantity);
        $this->assertSame(4, $product->fresh()->stock_quantity);
        $this->assertSame(0, (int) $lA1->fresh()->remaining_quantity);
        $this->assertSame(2, (int) $lA2->fresh()->remaining_quantity);
        $this->assertSame(750.00, (float) $order->fresh()->cogs_amount);

        // Verify full 5-revision chain
        $revs = SalesInvoice::where('order_id', $order->id)->orderBy('revision_number')->get();
        $this->assertCount(5, $revs);
        $this->assertSame(
            ['void', 'void', 'void', 'void', 'issued'],
            $revs->pluck('status')->all()
        );
        $this->assertSame($inv2Id, $inv1->fresh()->superseded_by_invoice_id);
        $this->assertSame($inv3Id, SalesInvoice::find($inv2Id)->superseded_by_invoice_id);
        $this->assertSame($inv4Id, SalesInvoice::find($inv3Id)->superseded_by_invoice_id);
        $this->assertSame($inv5Id, SalesInvoice::find($inv4Id)->superseded_by_invoice_id);

        // Step 5: Cancel the 4-times-amended order -> stock restores completely, rev5 becomes 'cancelled', activeSalesInvoice becomes null, salesInvoice stays rev5!
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'cancelled'])->assertOk();
        $this->assertSame(5, $vA->fresh()->stock_quantity);
        $this->assertSame(4, $vB->fresh()->stock_quantity);
        $this->assertSame(9, $product->fresh()->stock_quantity);

        $freshOrder = $order->fresh(['activeSalesInvoice', 'salesInvoice', 'latestSalesInvoice']);
        $this->assertNull($freshOrder->activeSalesInvoice);
        $this->assertSame($inv5Id, $freshOrder->salesInvoice?->id);
        $this->assertSame(SalesInvoice::STATUS_CANCELLED, $freshOrder->salesInvoice?->status);

        // Amended + cancelled order must remain undeletable via single & bulk delete
        $this->deleteJson("/api/admin/orders/{$order->id}")->assertStatus(422);
        $this->postJson('/api/admin/orders/bulk-delete', ['ids' => [$order->id]])->assertStatus(422);
    }

    public function test_non_cancellable_shipment_return_adjustment_pos_view_only_and_drifted_parent_safety(): void
    {
        $product = $this->makeProductWithLayers([['qty' => 10, 'cost' => 100.00]], 400.00);

        // 1. View-only user (orders.view without orders.manage) -> GET allowed (no COGS), write endpoints 403
        $viewer = User::create([
            'name' => 'View Only User',
            'email' => 'viewer_p21_' . Str::random(5) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view'],
            'status' => 'active',
        ]);

        Sanctum::actingAs($this->admin, ['admin:access']);
        $baseOrder = $this->createOrder([['product' => $product, 'quantity' => 1, 'unit_price' => 400.00]], 'confirmed');

        Sanctum::actingAs($viewer, ['admin:access']);
        $this->getJson("/api/admin/orders/{$baseOrder->id}/amendments")->assertOk();
        $this->postJson("/api/admin/orders/{$baseOrder->id}/amendments/preview", ['items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertStatus(403);
        $this->postJson("/api/admin/orders/{$baseOrder->id}/amendments", ['reason' => 'No manage', 'items' => [['product_id' => $product->id, 'quantity' => 2]]])->assertStatus(403);
        $this->postJson("/api/admin/orders/{$baseOrder->id}/amendments/collect", ['amount' => 10.00])->assertStatus(403);

        // 2. Non-cancellable in_transit shipment blocks commit cleanly and preview reports cancellable: false
        Sanctum::actingAs($this->admin, ['admin:access']);
        $transitOrder = $this->createOrder([['product' => $product, 'quantity' => 1, 'unit_price' => 400.00]], 'processing');
        Shipment::create([
            'order_id' => $transitOrder->id,
            'provider' => 'steadfast',
            'consignment_id' => 'STF-TRN-' . strtoupper(Str::random(5)),
            'tracking_code' => 'TRK-TRN-' . strtoupper(Str::random(5)),
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01711000222',
            'recipient_address' => 'Gulshan',
            'cod_amount' => 400.00,
            'status' => 'in_transit',
        ]);
        $this->postJson("/api/admin/orders/{$transitOrder->id}/amendments/preview", ['items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertOk()
            ->assertJsonPath('eligible', false)
            ->assertJsonPath('shipment_blocker.cancellable', false);
        $this->postJson("/api/admin/orders/{$transitOrder->id}/amendments", ['reason' => 'Try transit', 'items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertStatus(422)
            ->assertSee('cannot be cancelled');

        // 3. Active Return blocks amendment
        $retOrder = $this->createOrder([['product' => $product, 'quantity' => 1, 'unit_price' => 400.00]], 'confirmed');
        OrderReturn::create([
            'return_number' => 'RET-P21-' . strtoupper(Str::random(6)),
            'order_id' => $retOrder->id,
            'return_type' => 'customer_return',
            'status' => 'requested',
            'reason' => 'Test active return blocker',
        ]);
        $this->postJson("/api/admin/orders/{$retOrder->id}/amendments", ['reason' => 'Try active return', 'items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertStatus(422)
            ->assertSee('active return');

        // 4. Active RefundAdjustment blocks amendment
        $adjOrder = $this->createOrder([['product' => $product, 'quantity' => 1, 'unit_price' => 400.00]], 'confirmed');
        RefundAdjustment::create([
            'adjustment_number' => 'ADJ-2026-' . random_int(900000, 999999),
            'status' => 'draft',
            'category' => 'direct_refund',
            'settlement_channel' => 'receivable_credit',
            'order_id' => $adjOrder->id,
            'order_number_snapshot' => $adjOrder->order_number,
            'adjustment_amount' => 50.00,
            'reason' => 'Draft blocker',
        ]);
        $this->postJson("/api/admin/orders/{$adjOrder->id}/amendments", ['reason' => 'Try active adjustment', 'items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertStatus(422)
            ->assertSee('RefundAdjustment');

        // 5. POS order blocked cleanly
        $posOrder = $this->createOrder([['product' => $product, 'quantity' => 1, 'unit_price' => 400.00]], 'confirmed', 'cash', 0.00, 0.00, 0.00, null, [], 'pos');
        $this->postJson("/api/admin/orders/{$posOrder->id}/amendments", ['reason' => 'Try POS', 'items' => [['product_id' => $product->id, 'quantity' => 2]]])
            ->assertStatus(422)
            ->assertSee('POS Order');

        // 6. Pre-existing drifted parent stock (parent=25 while variant=4) must NEVER allow overselling beyond variant stock 4,
        // and valid increase heals parent stock cleanly to exact variant sum
        $driftedProd = Product::create([
            'name' => 'Drifted Parent ' . Str::random(4),
            'slug' => 'drifted-' . strtolower(Str::random(8)),
            'sku' => 'DRF-' . strtoupper(Str::random(5)),
            'category_id' => $this->category->id,
            'price' => 300.00,
            'cost_price' => 100.00,
            'stock_quantity' => 25, // Intentionally inflated parent drift!
            'is_active' => true,
            'description' => 'Drift test',
        ]);
        $driftedVar = ProductVariant::create([
            'product_id' => $driftedProd->id,
            'name' => 'Only Variant',
            'sku' => $driftedProd->sku . '-V1',
            'price' => 300.00,
            'cost_price' => 100.00,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);
        InventoryCostLayer::create([
            'product_id' => $driftedProd->id,
            'variant_id' => $driftedVar->id,
            'unit_cost' => 100.00,
            'initial_quantity' => 4,
            'remaining_quantity' => 4,
            'is_depleted' => false,
        ]);

        // Manually seed order holding 1 unit (variant stock = 3 remaining, parent left drifted at 24)
        $driftOrder = Order::create([
            'user_id' => $this->customer->id,
            'order_source' => 'online',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['full_name' => $this->customer->name, 'address_line1' => 'Gulshan', 'city' => 'Dhaka', 'postal_code' => '1212', 'country' => 'Bangladesh'],
            'subtotal' => 300.00,
            'total_amount' => 300.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'confirmed',
        ]);
        $driftOrder->items()->create([
            'product_id' => $driftedProd->id,
            'variant_id' => $driftedVar->id,
            'product_name' => $driftedProd->name,
            'product_sku' => $driftedVar->sku,
            'variant_name' => $driftedVar->name,
            'unit_price' => 300.00,
            'quantity' => 1,
            'total_price' => 300.00,
            'net_total' => 300.00,
        ]);
        app(SalesInvoiceService::class)->issueForOrder($driftOrder, $this->admin->id);
        $driftOrder = InventoryCostingService::fulfillOrderAndComputeCogs($driftOrder);
        // Leave parent stock drifted higher than variant (24 vs 3) intentionally
        $this->assertSame(3, $driftedVar->fresh()->stock_quantity);
        $this->assertSame(24, $driftedProd->fresh()->stock_quantity);

        // Requesting +5 (qty 6 total) must be blocked by variant stock = 3 even though parent says 24!
        $this->postJson("/api/admin/orders/{$driftOrder->id}/amendments", [
            'reason' => 'Must reject oversell vs variant stock',
            'items' => [['product_id' => $driftedProd->id, 'variant_id' => $driftedVar->id, 'quantity' => 6]],
        ])->assertStatus(422)->assertSee('Insufficient stock');

        // Requesting valid +2 (qty 3 total, leaving 1) updates variant to 1 and syncs parent cleanly to 1
        $this->postJson("/api/admin/orders/{$driftOrder->id}/amendments", [
            'reason' => 'Valid variant qty increase heals parent drift',
            'items' => [['product_id' => $driftedProd->id, 'variant_id' => $driftedVar->id, 'quantity' => 3]],
        ])->assertStatus(201);

        $this->assertSame(1, $driftedVar->fresh()->stock_quantity);
        $this->assertSame(1, $driftedProd->fresh()->stock_quantity);
    }
}
