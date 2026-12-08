<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\Setting;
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
use Tests\TestCase;

class OrderAmendmentManualPricingPhase3Test extends TestCase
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
            ['email' => 'phase3_pricing_admin@example.com'],
            [
                'name' => 'Phase3 Admin',
                'password' => Hash::make('Secret123!'),
                'role' => 'super_admin',
                'status' => 'active',
            ]
        );

        $this->customer = User::firstOrCreate(
            ['email' => 'phase3_pricing_cust@example.com'],
            [
                'name' => 'Phase3 Customer',
                'password' => Hash::make('Secret123!'),
                'role' => 'customer',
                'status' => 'active',
            ]
        );

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase3-pricing-cat'],
            ['name' => 'Phase3 Pricing Cat']
        );
    }

    private function makeProductWithLayer(float $price, int $qty = 20, float $cost = 150.00): Product
    {
        $product = Product::create([
            'name' => 'P3 SKU ' . Str::random(5),
            'slug' => 'p3-sku-' . strtolower(Str::random(8)),
            'sku' => 'P3-' . strtoupper(Str::random(6)),
            'category_id' => $this->category->id,
            'price' => $price,
            'cost_price' => $cost,
            'stock_quantity' => $qty,
            'is_active' => true,
            'description' => 'Phase 3 test product',
        ]);

        InventoryCostLayer::create([
            'product_id' => $product->id,
            'variant_id' => null,
            'unit_cost' => $cost,
            'initial_quantity' => $qty,
            'remaining_quantity' => $qty,
            'is_depleted' => $qty <= 0,
        ]);

        return $product;
    }

    private function createConfirmedOrder(array $lines, float $promoDiscount = 0.00, float $shipping = 60.00, string $paymentMethod = 'cash_on_delivery'): Order
    {
        $subtotal = 0.00;
        foreach ($lines as $line) {
            $subtotal += round($line['price'] * $line['qty'], 2);
        }

        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_number' => 'ORD-P3-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'origin_type' => 'web',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000111',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'House 42, Dhaka',
                'city' => 'Dhaka',
                'postal_code' => '1212',
                'country' => 'Bangladesh',
            ],
            'subtotal' => $subtotal,
            'discount_amount' => $promoDiscount,
            'promo_discount_amount' => $promoDiscount,
            'shipping_amount' => $shipping,
            'tax_amount' => 0.00,
            'total_amount' => max(0.00, round($subtotal - $promoDiscount + $shipping, 2)),
            'payment_status' => 'pending',
            'payment_method' => $paymentMethod,
            'order_status' => 'confirmed',
        ]);

        foreach ($lines as $line) {
            /** @var Product $product */
            $product = $line['product'];
            $qty = $line['qty'];
            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_sku' => $product->sku,
                'unit_price' => $line['price'],
                'original_unit_price' => $line['price'],
                'quantity' => $qty,
                'discount_amount' => 0.00,
                'total_price' => round($line['price'] * $qty, 2),
                'net_total' => round($line['price'] * $qty, 2),
            ]);
        }

        app(SalesInvoiceService::class)->issueForOrder($order->fresh('items'), $this->admin->id);
        $order = InventoryCostingService::fulfillOrderAndComputeCogs($order);

        return $order->fresh(['items', 'activeSalesInvoice', 'salesInvoices']);
    }

    public function test_item_order_manual_discounts_taxable_and_nontaxable_charges_with_gl_and_cancellation(): void
    {
        Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'vat_rate'], ['value' => '10']);

        Sanctum::actingAs($this->admin, ['*']);

        $prodA = $this->makeProductWithLayer(1000.00, 10, 400.00);
        $prodB = $this->makeProductWithLayer(500.00, 10, 200.00);

        $order = $this->createConfirmedOrder([
            ['product' => $prodA, 'qty' => 2, 'price' => 1000.00], // 2000
            ['product' => $prodB, 'qty' => 2, 'price' => 500.00],  // 1000
        ], promoDiscount: 300.00, shipping: 100.00, paymentMethod: 'cash_on_delivery');

        // Total gross = 3000. Promo = 300 -> 200 on A, 100 on B.
        // Item A manual discount: 10% (200). Remaining A = 2000 - 200 - 200 = 1600.
        // Item B manual discount: fixed 100. Remaining B = 1000 - 100 - 100 = 800.
        // Combined remaining eligible base = 2400.
        // Order manual discount: 5% -> 120 -> 80 allocated to A, 40 allocated to B.
        // Merchandise net after discounts = 2400 - 120 = 2280.
        // Additional Charge 1: Gift Wrap fixed 50 (non-taxable).
        // Additional Charge 2: Cold Chain Fee 10% of after_discounts (228, taxable).
        // Charges total = 278. Taxable base = 2280 + 228 = 2508. VAT (10%) = 250.80.
        // Grand Total = 2280 + 278 + 100 (shipping) + 250.80 = 2908.80.

        $payload = [
            'reason' => 'VIP custom bundle pricing + cold chain fee',
            'items' => [
                [
                    'product_id' => $prodA->id,
                    'quantity' => 2,
                    'manual_discount_type' => 'percentage',
                    'manual_discount_value' => 10,
                    'manual_discount_reason' => 'VIP 10% line discount',
                ],
                [
                    'product_id' => $prodB->id,
                    'quantity' => 2,
                    'manual_discount_type' => 'fixed',
                    'manual_discount_value' => 100,
                    'manual_discount_reason' => 'Bundle BDT 100 off',
                ],
            ],
            'order_manual_discount' => [
                'type' => 'percentage',
                'value' => 5,
                'reason' => 'Extra 5% order loyalty reduction',
            ],
            'additional_charges' => [
                [
                    'name' => 'Gift Wrapping',
                    'type' => 'fixed',
                    'value' => 50,
                    'calculation_basis' => 'fixed_order',
                    'is_taxable' => false,
                    'reason' => 'Deluxe gift wrap box',
                ],
                [
                    'name' => 'Cold Chain Handling',
                    'type' => 'percentage',
                    'value' => 10,
                    'calculation_basis' => 'after_discounts',
                    'is_taxable' => true,
                    'reason' => 'Insulated thermal ice pack',
                ],
            ],
            'repricing_mode' => 'preserve_discount',
            'shipping_mode' => 'preserve',
            'idempotency_key' => 'p3-full-' . Str::random(8),
        ];

        $previewRes = $this->postJson("/api/admin/orders/{$order->id}/amendments/preview", $payload);
        $previewRes->assertOk();
        $previewData = $previewRes->json();
        $this->assertTrue($previewData['eligible']);
        $this->assertEquals(3000.00, $previewData['after']['subtotal']);
        $this->assertEquals(300.00, $previewData['after']['promo_discount_amount']);
        $this->assertEquals(420.00, $previewData['after']['manual_discount_amount']);
        $this->assertEquals(720.00, $previewData['after']['discount_amount']);
        $this->assertEquals(278.00, $previewData['after']['additional_charges_total']);
        $this->assertEquals(228.00, $previewData['after']['taxable_additional_charges_total']);
        $this->assertEquals(250.80, $previewData['after']['tax_amount']);
        $this->assertEquals(2908.80, $previewData['after']['total_amount']);

        $commitRes = $this->postJson("/api/admin/orders/{$order->id}/amendments", $payload);
        $commitRes->assertCreated();

        $fresh = $order->fresh(['items', 'activeSalesInvoice.items', 'salesInvoices']);
        $this->assertEquals(300.00, $fresh->promo_discount_amount);
        $this->assertEquals(420.00, $fresh->manual_discount_amount);
        $this->assertEquals(720.00, $fresh->discount_amount);
        $this->assertEquals(278.00, $fresh->additional_charges_total);
        $this->assertEquals(250.80, $fresh->tax_amount);
        $this->assertEquals(2908.80, $fresh->total_amount);

        // Verify order_manual_discount allocation sums cleanly across items
        $itemA = $fresh->items->firstWhere('product_id', $prodA->id);
        $itemB = $fresh->items->firstWhere('product_id', $prodB->id);
        $this->assertEquals(80.00, $itemA->order_manual_discount_amount);
        $this->assertEquals(40.00, $itemB->order_manual_discount_amount);
        $this->assertEquals(200.00, $itemA->manual_discount_amount);
        $this->assertEquals(100.00, $itemB->manual_discount_amount);

        // Verify invoice revision snapshots manual pricing fields immutably
        $activeInv = $fresh->activeSalesInvoice;
        $this->assertSame(2, $activeInv->revision_number);
        $this->assertEquals(300.00, $activeInv->promo_discount_amount);
        $this->assertEquals(420.00, $activeInv->manual_discount_amount);
        $this->assertEquals(278.00, $activeInv->additional_charges_total);
        $this->assertCount(2, $activeInv->pricing_breakdown['additional_charges']);

        // Deliver order and check balanced GL posting (including 4010, 4035, 4030, 2030, 4090 promo & manual, 1120)
        $fresh->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($fresh->fresh(['items', 'payments']));
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');
        $totalDr = round((float) $saleJe->lines->sum('debit'), 2);
        $totalCr = round((float) $saleJe->lines->sum('credit'), 2);
        $this->assertEquals($totalDr, $totalCr);
        $this->assertEquals(2908.80, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1120')?->debit);
        $this->assertEquals(278.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4035')?->credit);
        $this->assertNull($saleJe->lines->first(fn ($l) => $l->account->account_code === '4040'));
        $this->assertEquals(250.80, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2030')?->credit);
        $sum4090 = round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '4090')->sum('debit'), 2);
        $this->assertEquals(720.00, $sum4090);

        // Cancel delivered order -> 4035 reverses identically and cancellation JE is balanced
        $fresh->update(['order_status' => 'cancelled']);
        $cancelJe = AccountingService::postOrderCancellation($fresh->fresh(), 'Post-delivery test cancel', $this->admin);
        $this->assertNotNull($cancelJe);
        $cancelJe->load('lines.account');
        $this->assertEquals(
            round((float) $cancelJe->lines->sum('debit'), 2),
            round((float) $cancelJe->lines->sum('credit'), 2)
        );
        $this->assertEquals(278.00, (float) $cancelJe->lines->first(fn ($l) => $l->account->account_code === '4035')?->debit);
    }

    public function test_sequential_edit_and_removal_of_manual_adjustments_preserves_history(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $prod = $this->makeProductWithLayer(1000.00, 10);
        $order = $this->createConfirmedOrder([
            ['product' => $prod, 'qty' => 2, 'price' => 1000.00], // 2000
        ], promoDiscount: 0.00, shipping: 60.00);

        // Amendment 1: add item manual discount + order manual discount + charge
        $r1 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'First manual adjustment',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'manual_discount_type' => 'fixed',
                'manual_discount_value' => 200,
                'manual_discount_reason' => 'Initial line allowance',
            ]],
            'order_manual_discount' => [
                'type' => 'fixed',
                'value' => 100,
                'reason' => 'Initial order discount',
            ],
            'additional_charges' => [[
                'name' => 'Priority Fee',
                'type' => 'fixed',
                'value' => 75,
                'calculation_basis' => 'fixed_order',
                'is_taxable' => false,
                'reason' => 'Priority desk handling',
            ]],
            'idempotency_key' => 'seq-1-' . Str::random(6),
        ])->assertCreated();

        $amd1Id = $r1->json('amendment.id');
        $inv2Id = $r1->json('current_invoice.id');
        $this->assertEquals(1835.00, $r1->json('order.total_amount')); // 2000 - 300 + 75 + 60

        // Amendment 2: Omit manual fields except qty -> must PRESERVE existing manual adjustments
        $r2 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Increase qty while preserving manual pricing',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 3, // subtotal 3000 - 200 item - 100 order + 75 charge + 60 shipping = 2835
            ]],
            'idempotency_key' => 'seq-2-' . Str::random(6),
        ])->assertCreated();
        $this->assertEquals(2835.00, $r2->json('order.total_amount'));

        // Amendment 3: Explicitly remove item manual discount, order manual discount, and charges
        $r3 = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Remove manual discounts and charges per customer change',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 3,
                'manual_discount_type' => 'none',
            ]],
            'order_manual_discount' => null,
            'additional_charges' => [],
            'idempotency_key' => 'seq-3-' . Str::random(6),
        ])->assertCreated();

        $this->assertEquals(3060.00, $r3->json('order.total_amount'));
        $this->assertEquals(0.00, $r3->json('order.manual_discount_amount'));
        $this->assertEquals(0.00, $r3->json('order.additional_charges_total'));

        // Historical Amendment 1 and Invoice Revision 2 remain completely intact and untouched
        $amd1Fresh = OrderAmendment::findOrFail($amd1Id);
        $this->assertEquals(1835.00, $amd1Fresh->after_snapshot['total_amount']);
        $inv2Fresh = SalesInvoice::findOrFail($inv2Id);
        $this->assertSame(SalesInvoice::STATUS_VOID, $inv2Fresh->status);
        $this->assertEquals(1835.00, $inv2Fresh->total_amount);
        $this->assertSame(4, $order->salesInvoices()->count());
        $this->assertSame(4, $r3->json('current_invoice.revision_number'));

        // Verify index endpoint returns complete pricing_policy and financial_summary breakdown
        $indexRes = $this->getJson("/api/admin/orders/{$order->id}/amendments")->assertOk()->json();
        $this->assertArrayHasKey('pricing_policy', $indexRes);
        $this->assertTrue($indexRes['pricing_policy']['can_override_price']);
        $this->assertTrue($indexRes['pricing_policy']['can_approve_discounts']);
        $this->assertCount(3, $indexRes['amendments']);
    }

    public function test_prevents_duplicates_negative_totals_and_enforces_staff_limits_and_permissions(): void
    {
        $prod = $this->makeProductWithLayer(1000.00, 10);
        $order = $this->createConfirmedOrder([
            ['product' => $prod, 'qty' => 2, 'price' => 1000.00], // 2000
        ], promoDiscount: 200.00, shipping: 60.00);

        // Staff WITHOUT orders.price_override or orders.approve_discounts
        $staff = User::create([
            'name' => 'Limited Staff',
            'email' => 'p3_staff_' . Str::random(5) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.manage'],
            'status' => 'active',
        ]);

        Sanctum::actingAs($staff, ['*']);

        // 1. Within 15% and <= BDT 2000 succeeds cleanly
        $this->postJson("/api/admin/orders/{$order->id}/amendments/preview", [
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'manual_discount_type' => 'percentage',
                'manual_discount_value' => 10,
                'manual_discount_reason' => 'Standard 10% loyalty',
            ]],
        ])->assertOk();

        // 2. Exceeds 15% staff cap -> 403 requiring orders.approve_discounts
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'High discount attempt',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'manual_discount_type' => 'percentage',
                'manual_discount_value' => 25,
                'manual_discount_reason' => 'Excessive manual discount',
            ]],
            'idempotency_key' => 'perm-1-' . Str::random(6),
        ])->assertStatus(403);

        // 3. Unit price override without orders.price_override -> 403
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Unauthorized price drop',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'unit_price' => 950,
                'price_override_reason' => 'Unauthorized price override',
            ]],
            'idempotency_key' => 'perm-2-' . Str::random(6),
        ])->assertStatus(403);

        // Elevate to approver + price override
        $staff->update(['permissions' => ['orders.view', 'orders.manage', 'orders.price_override', 'orders.approve_discounts']]);
        Sanctum::actingAs($staff->fresh(), ['*']);

        // 4. Duplicate additional charge names blocked (422)
        $this->postJson("/api/admin/orders/{$order->id}/amendments/preview", [
            'items' => [['product_id' => $prod->id, 'quantity' => 2]],
            'additional_charges' => [
                ['name' => 'Gift Wrap', 'type' => 'fixed', 'value' => 50, 'reason' => 'Gift box'],
                ['name' => '  gift   wrap ', 'type' => 'fixed', 'value' => 25, 'reason' => 'Dup charge'],
            ],
        ])->assertStatus(422);

        // 5. Excessive discount exceeding remaining net after promo -> blocked (422, no negative total)
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Excessive discount guard',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'manual_discount_type' => 'fixed',
                'manual_discount_value' => 1900, // 2000 - 200 promo = 1800 remaining max!
                'manual_discount_reason' => 'Over cap fixed discount',
            ]],
            'idempotency_key' => 'cap-1-' . Str::random(6),
        ])->assertStatus(422);

        // 6. Approver committing 25% discount succeeds & idempotency conflict rejects altered payload (409)
        $idemKey = 'appr-ok-' . Str::random(6);
        $validPayload = [
            'reason' => 'Manager approved 25% discount',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 2,
                'manual_discount_type' => 'percentage',
                'manual_discount_value' => 25,
                'manual_discount_reason' => 'Authorized VIP exception',
            ]],
            'idempotency_key' => $idemKey,
        ];
        $this->postJson("/api/admin/orders/{$order->id}/amendments", $validPayload)->assertCreated();
        // Same key, changed manual discount -> 409 conflict
        $validPayload['items'][0]['manual_discount_value'] = 30;
        $this->postJson("/api/admin/orders/{$order->id}/amendments", $validPayload)->assertStatus(409);
    }
}
