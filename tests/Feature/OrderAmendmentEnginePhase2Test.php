<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItemCostLayer;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryCostingService;
use App\Services\OrderAmendmentService;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderAmendmentEnginePhase2Test extends TestCase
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
            ['email' => 'phase2_amend_admin@example.com'],
            [
                'name' => 'Phase2 Amendment Admin',
                'password' => Hash::make('Secret123!'),
                'role' => 'super_admin',
                'status' => 'active',
            ]
        );

        $this->customer = User::firstOrCreate(
            ['email' => 'phase2_amend_customer@example.com'],
            [
                'name' => 'Phase2 Amendment Customer',
                'password' => Hash::make('Secret123!'),
                'role' => 'customer',
                'status' => 'active',
            ]
        );

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase2-amendment-cat'],
            ['name' => 'Phase2 Amendment Cat', 'is_active' => true]
        );

        if ((string) Setting::get('vat_enabled', '0') !== '0') {
            Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '0']);
        }
    }

    private function makeSimpleProductWithLayers(array $layersSpec, float $price = 500.00): Product
    {
        $totalStock = array_sum(array_column($layersSpec, 'qty'));
        $product = Product::create([
            'name' => 'Simple Amend SKU ' . Str::random(5),
            'slug' => 'simple-amend-' . strtolower(Str::random(8)),
            'sku' => 'SA-' . strtoupper(Str::random(6)),
            'category_id' => $this->category->id,
            'price' => $price,
            'cost_price' => $layersSpec[0]['cost'] ?? 100.00,
            'stock_quantity' => $totalStock,
            'is_active' => true,
            'description' => 'Test product',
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
            // Ensure chronological FIFO ordering
            $layer->created_at = now()->subMinutes(10 - $idx);
            $layer->save();
        }

        return $product;
    }

    private function createOnlineOrder(
        array $itemsSpec,
        string $status = 'confirmed',
        string $paymentMethod = 'cash_on_delivery',
        float $prepaidAmount = 0.00,
        float $shipping = 0.00,
        float $discount = 0.00,
        float $storeCreditApplied = 0.00,
        bool $issueInvoice = true
    ): Order {
        $subtotal = 0.00;
        foreach ($itemsSpec as $spec) {
            $subtotal = round($subtotal + ($spec['unit_price'] * $spec['quantity']), 2);
        }

        $gross = max(0.00, round($subtotal - $discount + $shipping, 2));
        $appliedCredit = min($storeCreditApplied, $gross);
        $total = max(0.00, round($gross - $appliedCredit, 2));

        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_source' => 'online',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000123',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'Road 11, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'shipping_amount' => $shipping,
            'tax_amount' => 0.00,
            'store_credit_amount' => 0.00,
            'total_amount' => $gross,
            'payment_status' => 'pending',
            'payment_method' => $paymentMethod,
            'order_status' => $status,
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
                'net_total' => $lineTotal,
            ]);
        }

        if ($appliedCredit > 0) {
            StoreCreditService::applyToOrder($order->fresh(), $appliedCredit, $this->customer);
            $order->refresh();
        }

        if ($issueInvoice) {
            app(SalesInvoiceService::class)->issueForOrder($order, $this->admin->id);
        }

        $order = InventoryCostingService::fulfillOrderAndComputeCogs($order);

        if ($prepaidAmount > 0) {
            $order->recordPayment(
                amount: $prepaidAmount,
                paymentMethod: $paymentMethod === 'cash_on_delivery' ? 'bkash' : $paymentMethod,
                type: $prepaidAmount >= $total ? 'full_payment' : 'partial_payment',
                provider: $paymentMethod === 'cash_on_delivery' ? 'bkash' : $paymentMethod,
                transactionId: 'TXN-' . strtoupper(Str::random(6)),
                notes: 'Initial pre-delivery payment',
                userId: $this->admin->id,
                status: 'completed'
            );
        }

        return $order->fresh(['items.costLayers', 'salesInvoice', 'payments']);
    }

    public function test_preview_is_read_only_and_computes_exact_deltas_without_mutating_db(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([
            ['qty' => 2, 'cost' => 100.00],
            ['qty' => 3, 'cost' => 150.00],
        ], 500.00);
        $p2 = $this->makeSimpleProductWithLayers([
            ['qty' => 4, 'cost' => 200.00],
        ], 400.00);

        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 3, 'unit_price' => 500.00],
        ], 'confirmed', 'cash_on_delivery', 0.00, 60.00);

        $revCountBefore = SalesInvoice::where('order_id', $order->id)->count();
        $movCountBefore = InventoryMovement::where('product_id', $p1->id)->orWhere('product_id', $p2->id)->count();
        $amdCountBefore = OrderAmendment::where('order_id', $order->id)->count();

        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments/preview", [
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 4], // +1 from Layer2 @ 150
                ['product_id' => $p2->id, 'quantity' => 2], // +2 @ 200 = 400
            ],
            'shipping_mode' => 'preserve',
        ])->assertOk();

        $res->assertJsonPath('eligible', true)
            ->assertJsonPath('before.subtotal', 1500)
            ->assertJsonPath('before.total_amount', 1560)
            ->assertJsonPath('after.subtotal', 2800)
            ->assertJsonPath('after.total_amount', 2860)
            ->assertJsonPath('deltas.subtotal_delta', 1300)
            ->assertJsonPath('deltas.total_delta', 1300)
            ->assertJsonPath('deltas.cogs_delta', 550);

        $this->assertSame($revCountBefore, SalesInvoice::where('order_id', $order->id)->count());
        $this->assertSame($movCountBefore, InventoryMovement::where('product_id', $p1->id)->orWhere('product_id', $p2->id)->count());
        $this->assertSame($amdCountBefore, OrderAmendment::where('order_id', $order->id)->count());
        $this->assertSame(2, $p1->fresh()->stock_quantity);
        $this->assertSame(4, $p2->fresh()->stock_quantity);
    }

    public function test_fifo_increase_and_exact_partial_lifo_restoration_with_invoice_revisioning(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([
            ['qty' => 2, 'cost' => 100.00],
            ['qty' => 3, 'cost' => 150.00],
        ], 500.00);
        $p2 = $this->makeSimpleProductWithLayers([
            ['qty' => 4, 'cost' => 200.00],
        ], 400.00);

        $layersP1 = InventoryCostLayer::where('product_id', $p1->id)->orderBy('id')->get();
        $l1 = $layersP1[0]; // 2 @ 100
        $l2 = $layersP1[1]; // 3 @ 150

        // Initial order consumes 3 units of p1 (2 @ 100 + 1 @ 150 = 350 COGS) + 2 units of p2 (400 COGS)
        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 3, 'unit_price' => 500.00],
            ['product' => $p2, 'quantity' => 2, 'unit_price' => 400.00],
        ], 'confirmed', 'cash_on_delivery');

        $inv1 = $order->salesInvoice;
        $this->assertSame(750.00, (float) $order->cogs_amount);
        $this->assertSame(0, (int) $l1->fresh()->remaining_quantity);
        $this->assertSame(2, (int) $l2->fresh()->remaining_quantity);

        // Amendment 1: increase p1 3 -> 4 (+1 @ 150 = +150), remove p2 completely (-2 @ 200 = -400 LIFO)
        $amd1Res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer swapped p2 for extra p1 unit',
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 4],
            ],
        ])->assertStatus(201);

        $amd1Res->assertJsonPath('amendment.total_delta', -300)
            ->assertJsonPath('amendment.cogs_delta', -250)
            ->assertJsonPath('previous_invoice.status', SalesInvoice::STATUS_VOID)
            ->assertJsonPath('current_invoice.status', SalesInvoice::STATUS_ISSUED)
            ->assertJsonPath('current_invoice.revision_number', 2)
            ->assertJsonPath('current_invoice.previous_invoice_id', $inv1->id);

        // Stock & layer verification after AMD-1
        $this->assertSame(1, $p1->fresh()->stock_quantity);
        $this->assertSame(4, $p2->fresh()->stock_quantity);
        $this->assertSame(1, (int) $l2->fresh()->remaining_quantity);
        $lP2 = InventoryCostLayer::where('product_id', $p2->id)->firstOrFail();
        $this->assertSame(4, (int) $lP2->remaining_quantity);
        $this->assertFalse($lP2->is_depleted);

        // Invoice 1 must be void and linked forward
        $inv1Fresh = $inv1->fresh();
        $inv2 = $amd1Res->json('current_invoice');
        $this->assertSame(SalesInvoice::STATUS_VOID, $inv1Fresh->status);
        $this->assertSame($inv2['id'], $inv1Fresh->superseded_by_invoice_id);

        // Amendment 2: reduce p1 from 4 -> 3 (-1 unit). LIFO MUST unwind from L2 (@ 150), NOT L1 (@ 100)!
        $amd2Res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer reduced p1 from 4 to 3',
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 3],
            ],
        ])->assertStatus(201);

        $amd2Res->assertJsonPath('amendment.cogs_delta', -150)
            ->assertJsonPath('current_invoice.revision_number', 3)
            ->assertJsonPath('current_invoice.previous_invoice_id', $inv2['id']);

        $this->assertSame(2, $p1->fresh()->stock_quantity);
        $this->assertSame(0, (int) $l1->fresh()->remaining_quantity); // L1 stays depleted
        $this->assertSame(2, (int) $l2->fresh()->remaining_quantity); // L2 restored back to 2!
        $this->assertSame(350.00, (float) $order->fresh()->cogs_amount);

        $itemP1 = $order->fresh('items')->items->firstWhere('product_id', $p1->id);
        $this->assertSame(2, (int) $itemP1->costLayers()->where('inventory_cost_layer_id', $l1->id)->sum('quantity_consumed'));
        $this->assertSame(1, (int) $itemP1->costLayers()->where('inventory_cost_layer_id', $l2->id)->sum('quantity_consumed'));

        // Verify exact audit movements
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderAmendment')->where('movement_type', 'amendment_consume')->where('product_id', $p1->id)->count());
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderAmendment')->where('movement_type', 'amendment_release')->where('product_id', $p1->id)->count());
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderAmendment')->where('movement_type', 'amendment_release')->where('product_id', $p2->id)->count());
    }

    public function test_variant_stock_sync_prevents_double_adjustment_across_multiple_variants(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $product = Product::create([
            'name' => 'Variant Sync Jacket ' . Str::random(4),
            'slug' => 'var-sync-' . strtolower(Str::random(8)),
            'sku' => 'VSJ-' . strtoupper(Str::random(5)),
            'category_id' => $this->category->id,
            'price' => 1000.00,
            'cost_price' => 450.00,
            'stock_quantity' => 15,
            'is_active' => true,
            'description' => 'Multi variant test',
        ]);

        $vA = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Size M',
            'sku' => $product->sku . '-M',
            'price' => 1000.00,
            'cost_price' => 450.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);
        $vB = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Size L',
            'sku' => $product->sku . '-L',
            'price' => 1100.00,
            'cost_price' => 500.00,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $product->id,
            'variant_id' => $vA->id,
            'unit_cost' => 450.00,
            'initial_quantity' => 10,
            'remaining_quantity' => 10,
            'is_depleted' => false,
        ]);
        InventoryCostLayer::create([
            'product_id' => $product->id,
            'variant_id' => $vB->id,
            'unit_cost' => 500.00,
            'initial_quantity' => 5,
            'remaining_quantity' => 5,
            'is_depleted' => false,
        ]);

        // Initial order: 3 x vA, 1 x vB => vA=7, vB=4, parent=11
        $order = $this->createOnlineOrder([
            ['product' => $product, 'variant' => $vA, 'quantity' => 3, 'unit_price' => 1000.00],
            ['product' => $product, 'variant' => $vB, 'quantity' => 1, 'unit_price' => 1100.00],
        ], 'confirmed');

        // Re-sync parent stock baseline (simulates canonical variant product invariant vA+vB=11)
        $product->syncStockFromVariants();
        $this->assertSame(7, $vA->fresh()->stock_quantity);
        $this->assertSame(4, $vB->fresh()->stock_quantity);
        $this->assertSame(11, $product->fresh()->stock_quantity);

        // Amend: decrease vA (3 -> 1, +2 restored) and increase vB (1 -> 3, -2 consumed)
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Swap 2 units M -> L',
            'items' => [
                ['product_id' => $product->id, 'variant_id' => $vA->id, 'quantity' => 1],
                ['product_id' => $product->id, 'variant_id' => $vB->id, 'quantity' => 3],
            ],
        ])->assertStatus(201);

        $this->assertSame(9, $vA->fresh()->stock_quantity);
        $this->assertSame(2, $vB->fresh()->stock_quantity);
        $this->assertSame(11, $product->fresh()->stock_quantity, 'Parent product stock must equal exact sum of active variants (9 + 2 = 11), with no double adjustments.');
    }

    public function test_overselling_failure_rolls_back_all_releases_and_invoice_changes_atomically(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 5, 'cost' => 100.00]], 300.00);
        $p2 = $this->makeSimpleProductWithLayers([['qty' => 2, 'cost' => 120.00]], 400.00);

        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 3, 'unit_price' => 300.00],
            ['product' => $p2, 'quantity' => 1, 'unit_price' => 400.00],
        ], 'pending');

        $inv1 = $order->salesInvoice;

        // Try to decrease p1 (3 -> 1) AND oversell p2 (only 1 remaining, asking for +5 -> total 6)
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Should fail cleanly with full rollback',
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1],
                ['product_id' => $p2->id, 'quantity' => 6],
            ],
        ])->assertStatus(422)
            ->assertSee('Insufficient stock');

        // Everything must be rolled back to exact original state
        $this->assertSame(2, $p1->fresh()->stock_quantity);
        $this->assertSame(1, $p2->fresh()->stock_quantity);
        $this->assertSame(0, OrderAmendment::where('order_id', $order->id)->count());
        $this->assertSame(SalesInvoice::STATUS_ISSUED, $inv1->fresh()->status);
        $this->assertSame(1, SalesInvoice::where('order_id', $order->id)->count());
    }

    public function test_prepaid_overpayment_cash_refund_and_subsequent_delivery_accounting_with_gl_parity(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 5, 'cost' => 250.00]], 600.00);
        // Paid 1200 via bkash (2 x 600)
        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 2, 'unit_price' => 600.00],
        ], 'confirmed', 'bkash', 1200.00);

        $beforeStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $base2020Gl = (float) $beforeStatus->json('channels.customer_advances.gl_balance');
        $base2020Sub = (float) $beforeStatus->json('channels.customer_advances.subledger_balance');

        $origPay = $order->payments->first();
        $origPayJe = JournalEntry::where('reference_type', 'OrderPayment')->where('reference_id', $origPay->id)->firstOrFail();

        // Amend DOWN: 2 -> 1 (new total 600, overpayment 600 -> settle via cash_refund on bkash)
        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer dropped second item before dispatch',
            'overpayment_handling' => 'cash_refund',
            'refund_channel' => 'bkash',
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1],
            ],
        ])->assertStatus(201);

        $res->assertJsonPath('amendment.total_delta', -600)
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('financial_summary.paid_amount', 1200)
            ->assertJsonPath('financial_summary.refunded_amount', 600)
            ->assertJsonPath('financial_summary.net_collected_amount', 600)
            ->assertJsonPath('financial_summary.outstanding_balance', 0);

        // Historical payment & original JE MUST remain unmutated
        $this->assertSame(1200.00, (float) $origPay->fresh()->amount);
        $this->assertFalse((bool) $origPayJe->fresh()->is_reversed);

        // Amendment overpayment settlement JE must NOT debit 4095/2030 pre-delivery; must Dr 2020 600 / Cr 1030 600
        $amdId = (int) $res->json('amendment.id');
        $ovpJe = JournalEntry::where('reference_type', 'OrderAmendment')->where('reference_id', $amdId)->with('lines.account')->firstOrFail();
        $this->assertSame(600.00, (float) $ovpJe->lines->first(fn ($l) => $l->account->account_code === '2020')?->debit);
        $this->assertSame(600.00, (float) $ovpJe->lines->first(fn ($l) => $l->account->account_code === '1030')?->credit);
        $this->assertNull($ovpJe->lines->first(fn ($l) => $l->account->account_code === '4095'));

        // Reconcile GL 2020 vs Subledger pre-delivery (must have declined cleanly by 600 -> difference unchanged/synced)
        $midStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $this->assertEqualsWithDelta($base2020Gl - 600.00, (float) $midStatus->json('channels.customer_advances.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($base2020Sub - 600.00, (float) $midStatus->json('channels.customer_advances.subledger_balance'), 0.01);

        // Now deliver order and recognize revenue (ORD-SALE-{id})
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'shipped'])->assertOk();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'delivered'])->assertOk();
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');

        // ORD-SALE must Dr 2020 = 600, Cr 4010 = 600, Dr 5010 = 250, Cr 1200 = 250; zero 1120 created
        $this->assertSame(600.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2020')?->debit);
        $this->assertSame(600.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4010')?->credit);
        $this->assertNull($saleJe->lines->first(fn ($l) => $l->account->account_code === '1120'));
        $this->assertSame(250.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '5010')?->debit);
        $this->assertSame(250.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1200')?->credit);

        // After delivery, GL 2020 order advance cleared down to $base2020Gl - 1200 (exact parity with subledger!)
        $afterStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $this->assertEqualsWithDelta($base2020Gl - 1200.00, (float) $afterStatus->json('channels.customer_advances.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($base2020Sub - 1200.00, (float) $afterStatus->json('channels.customer_advances.subledger_balance'), 0.01);
    }

    public function test_prepaid_overpayment_store_credit_settlement_and_subsequent_delivery_parity(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 5, 'cost' => 300.00]], 700.00);
        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 2, 'unit_price' => 700.00],
        ], 'confirmed', 'bkash', 1400.00);

        $beforeWallet = StoreCreditService::getBalance($this->customer);
        $beforeStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $base2020Gl = (float) $beforeStatus->json('channels.customer_advances.gl_balance');
        $base2020Sub = (float) $beforeStatus->json('channels.customer_advances.subledger_balance');

        // Amend down 1400 -> 700 and convert 700 overpayment to Store Credit
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer requested wallet credit for dropped unit',
            'overpayment_handling' => 'store_credit',
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 1],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_status', 'paid');

        $this->assertEqualsWithDelta($beforeWallet + 700.00, StoreCreditService::getBalance($this->customer), 0.01);

        // Pre-delivery: GL 2020 total unchanged (+700 wallet = -700 advance) & subledger parity preserved!
        $midStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $this->assertEqualsWithDelta($base2020Gl, (float) $midStatus->json('channels.customer_advances.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($base2020Sub, (float) $midStatus->json('channels.customer_advances.subledger_balance'), 0.01);

        // Deliver order -> Sale JE closes 700 advance from 2020; 700 wallet remains in 2020
        $order->refresh();
        $order->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $this->assertNotNull($saleJe);
        $this->assertSame(700.00, (float) $saleJe->lines()->with('account')->get()->first(fn ($l) => $l->account->account_code === '2020')?->debit);

        $afterStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $this->assertEqualsWithDelta($base2020Gl - 700.00, (float) $afterStatus->json('channels.customer_advances.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($base2020Sub - 700.00, (float) $afterStatus->json('channels.customer_advances.subledger_balance'), 0.01);
    }

    public function test_upward_amendment_after_overpayment_refund_and_supplemental_collection_plus_cod_split(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 6, 'cost' => 150.00]], 500.00);
        $order = $this->createOnlineOrder([
            ['product' => $p1, 'quantity' => 2, 'unit_price' => 500.00],
        ], 'confirmed', 'cash_on_delivery', 1000.00);

        // Step 1: Downward amendment 1000 -> 500 with 500 cash_refund
        $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Remove 1 unit',
            'overpayment_handling' => 'cash_refund',
            'refund_channel' => 'cash',
            'items' => [['product_id' => $p1->id, 'quantity' => 1]],
        ])->assertStatus(201);

        // Step 2: Re-amend UPWARD 500 -> 1500 (3 units): net held is 500, so shortfall = 1000!
        $upRes = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer added 2 more units after previous refund',
            'items' => [['product_id' => $p1->id, 'quantity' => 3]],
        ])->assertStatus(201);

        $upRes->assertJsonPath('order.payment_status', 'partially_paid')
            ->assertJsonPath('financial_summary.net_collected_amount', 500)
            ->assertJsonPath('financial_summary.outstanding_balance', 1000);

        // Step 3: Collect supplemental 600 via bkash (still leaving 400 COD remainder upon delivery)
        $this->postJson("/api/admin/orders/{$order->id}/amendments/collect", [
            'amount' => 600.00,
            'payment_method' => 'bkash',
            'transaction_id' => 'BK-SUP-01',
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_status', 'partially_paid')
            ->assertJsonPath('financial_summary.outstanding_balance', 400);

        // Step 4: Deliver with 1100 prepaid in 2020 + 400 remaining COD clearing (1120)
        $order->refresh();
        $order->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $saleJe->load('lines.account');

        $this->assertSame(1100.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2020')?->debit);
        $this->assertSame(400.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1120')?->debit);
        $this->assertSame(1500.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4010')?->credit);
    }

    public function test_keep_advance_overpayment_blocks_delivery_until_settled_and_checkout_store_credit_restores(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 5, 'cost' => 100.00]], 300.00);
        // Grant customer 500 store credit, apply 500 at checkout + 400 prepaid cash on 3 units (subtotal 900)
        StoreCreditService::credit($this->customer, 500.00, 'Test seed wallet', 'credit', 'Manual', 'SEED-1', $this->admin);
        $order = $this->createOnlineOrder(
            [['product' => $p1, 'quantity' => 3, 'unit_price' => 300.00]],
            'confirmed',
            'bkash',
            400.00,
            0.00,
            0.00,
            500.00
        );

        // Reduce order to 1 unit (gross 300): checkout store_credit drops 500 -> 300 (+200 wallet restored!)
        // and new total = 0 < net held 400 (overpayment 400). Use keep_advance first.
        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Keep advance temporarily while checking with customer',
            'overpayment_handling' => 'keep_advance',
            'items' => [['product_id' => $p1->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $res->assertJsonPath('amendment.store_credit_delta', -200);
        $this->assertEqualsWithDelta(200.00, StoreCreditService::getBalance($this->customer), 0.01);

        // Transition to shipped, then premature delivery must be blocked while unsettled overpayment exists
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'shipped'])->assertOk();
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['order_status' => 'delivered'])
            ->assertStatus(422)
            ->assertSee('unsettled amendment overpayment');
    }

    public function test_shipment_order_state_permissions_and_price_override_and_closed_period_restrictions(): void
    {
        $p1 = $this->makeSimpleProductWithLayers([['qty' => 6, 'cost' => 100.00]], 500.00);

        // 1. Active booked shipment blocks direct commit cleanly (and exposes cancellable blocker in preview)
        Sanctum::actingAs($this->admin, ['admin:access']);
        $shipOrder = $this->createOnlineOrder([['product' => $p1, 'quantity' => 1, 'unit_price' => 500.00]], 'confirmed');
        $shipment = Shipment::create([
            'order_id' => $shipOrder->id,
            'provider' => 'steadfast',
            'consignment_id' => 'STF-' . strtoupper(Str::random(6)),
            'tracking_code' => 'TRK-' . strtoupper(Str::random(6)),
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000001',
            'recipient_address' => 'Banani',
            'cod_amount' => 500.00,
            'status' => 'booked',
        ]);

        $this->postJson("/api/admin/orders/{$shipOrder->id}/amendments/preview", [
            'items' => [['product_id' => $p1->id, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('eligible', false)
            ->assertJsonPath('shipment_blocker.cancellable', true);

        $this->postJson("/api/admin/orders/{$shipOrder->id}/amendments", [
            'reason' => 'Try while shipment active',
            'items' => [['product_id' => $p1->id, 'quantity' => 2]],
        ])->assertStatus(422)
            ->assertSee('Cancel this shipment first');

        // After shipment is cancelled, amendment succeeds cleanly
        $shipment->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $this->postJson("/api/admin/orders/{$shipOrder->id}/amendments", [
            'reason' => 'Amended cleanly after shipment cancel',
            'items' => [['product_id' => $p1->id, 'quantity' => 2]],
        ])->assertStatus(201);

        // 2. Delivered / cancelled orders cannot be amended
        $delivOrder = $this->createOnlineOrder([['product' => $p1, 'quantity' => 1, 'unit_price' => 500.00]], 'delivered');
        $this->postJson("/api/admin/orders/{$delivOrder->id}/amendments", [
            'reason' => 'Blocked state',
            'items' => [['product_id' => $p1->id, 'quantity' => 2]],
        ])->assertStatus(422);

        // 3. Permissions & Price override checks
        $staff = User::create([
            'name' => 'Staff No Override',
            'email' => 'staff_no_ovr_' . Str::random(5) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.manage'],
            'status' => 'active',
        ]);

        Sanctum::actingAs($staff, ['admin:access']);
        $this->postJson("/api/admin/orders/{$shipOrder->id}/amendments", [
            'reason' => 'Attempt unauthorized price override',
            'items' => [['product_id' => $p1->id, 'quantity' => 2, 'unit_price' => 450.00, 'price_override_reason' => 'Discount attempt']],
        ])->assertStatus(403);

        // Cost diagnostics must be hidden on GET /amendments for staff without finance/accounting permissions
        $hist = $this->getJson("/api/admin/orders/{$shipOrder->id}/amendments")->assertOk();
        $this->assertArrayNotHasKey('cogs_delta', $hist->json('amendments.0'));

        // Zero price override & missing reason rejected for Super Admin
        Sanctum::actingAs($this->admin, ['admin:access']);
        $this->postJson("/api/admin/orders/{$shipOrder->id}/amendments", [
            'reason' => 'Zero price test',
            'items' => [['product_id' => $p1->id, 'quantity' => 2, 'unit_price' => 0.00, 'price_override_reason' => 'Free override']],
        ])->assertStatus(422);

        // 4. Closed accounting period rolls back overpayment settlement atomically
        $prepaidOrder = $this->createOnlineOrder([['product' => $p1, 'quantity' => 2, 'unit_price' => 500.00]], 'confirmed', 'bkash', 1000.00);
        $fy = FiscalYear::create([
            'name' => 'FY Test Lock ' . Str::random(4),
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
            'is_closed' => false,
        ]);
        AccountingPeriod::where('start_date', '<=', now()->toDateString())
            ->where('end_date', '>=', now()->toDateString())
            ->delete();
        AccountingPeriod::create([
            'fiscal_year_id' => $fy->id,
            'period_number' => (int) now()->format('n'),
            'period_name' => 'Closed Test Month',
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'status' => 'closed',
        ]);

        $stockBefore = $p1->fresh()->stock_quantity;
        $this->postJson("/api/admin/orders/{$prepaidOrder->id}/amendments", [
            'reason' => 'Should fail on closed period',
            'overpayment_handling' => 'cash_refund',
            'items' => [['product_id' => $p1->id, 'quantity' => 1]],
        ])->assertStatus(422)
            ->assertSee('closed');

        $this->assertSame($stockBefore, $p1->fresh()->stock_quantity);
        $this->assertSame(0, OrderAmendment::where('order_id', $prepaidOrder->id)->count());
    }

    public function test_idempotency_replay_conflict_and_service_level_deduplication(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 5, 'cost' => 100.00]], 300.00);
        $order = $this->createOnlineOrder([['product' => $p1, 'quantity' => 1, 'unit_price' => 300.00]], 'pending');

        $key = 'idem-phase2-' . Str::random(8);
        $payload = [
            'reason' => 'Add 2 extra units',
            'items' => [['product_id' => $p1->id, 'quantity' => 3]],
        ];

        $r1 = $this->withHeader('X-Idempotency-Key', $key)
            ->postJson("/api/admin/orders/{$order->id}/amendments", $payload)
            ->assertStatus(201);

        $r2 = $this->withHeader('X-Idempotency-Key', $key)
            ->postJson("/api/admin/orders/{$order->id}/amendments", $payload)
            ->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true');

        $this->assertSame($r1->json('amendment.amendment_number'), $r2->json('amendment.amendment_number'));
        $this->assertSame(1, OrderAmendment::where('order_id', $order->id)->count());
        $this->assertSame(2, $p1->fresh()->stock_quantity);

        // Conflicting payload with same key -> 409 Conflict
        $this->withHeader('X-Idempotency-Key', $key)
            ->postJson("/api/admin/orders/{$order->id}/amendments", [
                'reason' => 'Different qty same key',
                'items' => [['product_id' => $p1->id, 'quantity' => 4]],
            ])->assertStatus(409);

        // Direct service-level idempotency (same key without HTTP layer)
        $srvKey = 'srv-idem-' . Str::random(8);
        $srv = app(OrderAmendmentService::class);
        $first = $srv->commit($order->fresh(), [
            'reason' => 'Service idem test',
            'idempotency_key' => $srvKey,
            'items' => [['product_id' => $p1->id, 'quantity' => 4]],
        ], $this->admin);
        $second = $srv->commit($order->fresh(), [
            'reason' => 'Service idem test',
            'idempotency_key' => $srvKey,
            'items' => [['product_id' => $p1->id, 'quantity' => 4]],
        ], $this->admin);

        $this->assertFalse($first['idempotent_replay']);
        $this->assertTrue($second['idempotent_replay']);
        $this->assertSame($first['amendment']->id, $second['amendment']->id);
        $this->assertSame(2, OrderAmendment::where('order_id', $order->id)->count());
        $this->assertSame(1, $p1->fresh()->stock_quantity);
    }

    public function test_concurrent_stock_contention_prevents_overselling_under_pessimistic_locks(): void
    {
        // This test spawns two real PHP child processes competing for the last 1 available unit
        // on committed rows in ecommerce_test, proving MySQL row locking prevents negative stock.
        $sku = 'CONC-' . strtoupper(Str::random(6));
        $orderAId = null;
        $orderBId = null;
        $productId = null;
        $concCatId = null;
        $concAdminId = null;
        $concCustId = null;

        // Commit fixture in a separate PDO connection so child processes see it cleanly without outer test transaction interference
        $host = config('database.connections.mysql.host', '127.0.0.1');
        $port = config('database.connections.mysql.port', '3306');
        $dbName = config('database.connections.mysql.database', 'ecommerce_test');
        $user = config('database.connections.mysql.username', 'root');
        $pass = config('database.connections.mysql.password', '');

        $pdo = new \PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        try {
            $pdo->beginTransaction();

            $pdo->prepare("INSERT INTO categories (name, slug, created_at, updated_at) VALUES (?, ?, NOW(), NOW())")
                ->execute(["Conc Cat {$sku}", 'conc-cat-' . strtolower($sku)]);
            $concCatId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, 'super_admin', 'active', NOW(), NOW())")
                ->execute(["Conc Admin {$sku}", 'conc.admin.' . strtolower($sku) . '@example.com', Hash::make('Secret123!')]);
            $concAdminId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, 'customer', 'active', NOW(), NOW())")
                ->execute(["Conc Cust {$sku}", 'conc.cust.' . strtolower($sku) . '@example.com', Hash::make('Secret123!')]);
            $concCustId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO products (name, slug, sku, category_id, price, cost_price, stock_quantity, is_active, description, created_at, updated_at) VALUES (?, ?, ?, ?, 500.00, 200.00, 3, 1, 'Conc test', NOW(), NOW())")
                ->execute(["Conc SKU {$sku}", strtolower($sku), $sku, $concCatId]);
            $productId = (int) $pdo->lastInsertId();

            $pdo->prepare("INSERT INTO inventory_cost_layers (product_id, unit_cost, initial_quantity, remaining_quantity, is_depleted, created_at, updated_at) VALUES (?, 200.00, 3, 3, 0, NOW(), NOW())")
                ->execute([$productId]);
            $layerId = (int) $pdo->lastInsertId();

            // Create 2 orders each holding 1 unit initially -> remaining free stock = 1!
            foreach (['A', 'B'] as $suffix) {
                $ordNum = "ORD-CONC-{$sku}-{$suffix}";
                $addrJson = json_encode([
                    'full_name' => 'Conc Cust',
                    'address_line1' => 'Banani',
                    'city' => 'Dhaka',
                    'postal_code' => '1213',
                    'country' => 'Bangladesh',
                ]);
                $pdo->prepare("INSERT INTO orders (user_id, order_number, order_source, customer_name, customer_email, shipping_address, subtotal, total_amount, payment_status, payment_method, order_status, cogs_amount, created_at, updated_at) VALUES (?, ?, 'online', 'Conc Cust', 'conc@example.com', ?, 500.00, 500.00, 'pending', 'cash_on_delivery', 'pending', 200.00, NOW(), NOW())")
                    ->execute([$concCustId, $ordNum, $addrJson]);
                $oid = (int) $pdo->lastInsertId();
                if ($suffix === 'A') {
                    $orderAId = $oid;
                } else {
                    $orderBId = $oid;
                }

                $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, product_sku, unit_price, quantity, total_price, net_total, cogs_unit_cost, cogs_total, created_at, updated_at) VALUES (?, ?, ?, ?, 500.00, 1, 500.00, 500.00, 200.00, 200.00, NOW(), NOW())")
                    ->execute([$oid, $productId, "Conc SKU {$sku}", $sku]);
                $itemId = (int) $pdo->lastInsertId();

                $pdo->prepare("INSERT INTO order_item_cost_layers (order_item_id, inventory_cost_layer_id, quantity_consumed, unit_cost, total_cost, created_at) VALUES (?, ?, 1, 200.00, 200.00, NOW())")
                    ->execute([$itemId, $layerId]);

                $invNum = "INV-CONC-{$sku}-{$suffix}";
                $pdo->prepare("INSERT INTO sales_invoices (invoice_number, order_id, status, revision_number, order_number_snapshot, customer_name, subtotal, total_amount, issued_at, created_at, updated_at) VALUES (?, ?, 'issued', 1, ?, 'Conc Cust', 500.00, 500.00, NOW(), NOW(), NOW())")
                    ->execute([$invNum, $oid, $ordNum]);
            }

            // Deduct initial 2 units from layer/product so remaining free stock = 1
            $pdo->prepare("UPDATE products SET stock_quantity = 1 WHERE id = ?")->execute([$productId]);
            $pdo->prepare("UPDATE inventory_cost_layers SET remaining_quantity = 1 WHERE id = ?")->execute([$layerId]);
            $pdo->commit();

            $workerCode = '
                require "' . addslashes(base_path('vendor/autoload.php')) . '";
                $app = require "' . addslashes(base_path('bootstrap/app.php')) . '";
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                if (Illuminate\Support\Facades\DB::selectOne("SELECT DATABASE() AS db")->db !== "ecommerce_test") {
                    throw new \RuntimeException("Refusing to run concurrency test outside ecommerce_test!");
                }
                $orderId = (int) $argv[1];
                $productId = (int) $argv[2];
                $adminId = (int) $argv[3];
                try {
                    $srv = app(App\Services\OrderAmendmentService::class);
                    $order = App\Models\Order::findOrFail($orderId);
                    $actor = App\Models\User::findOrFail($adminId);
                    $res = $srv->commit($order, [
                        "reason" => "Concurrent grab last unit",
                        "items" => [["product_id" => $productId, "quantity" => 2]],
                    ], $actor);
                    echo "OK:" . $res["amendment"]->amendment_number;
                } catch (\Throwable $e) {
                    echo "ERR:" . $e->getMessage();
                }
            ';

            $scriptPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "conc_amend_{$sku}.php";
            file_put_contents($scriptPath, "<?php\n" . $workerCode);

            $cmdA = PHP_BINARY . ' ' . escapeshellarg($scriptPath) . " {$orderAId} {$productId} {$concAdminId}";
            $cmdB = PHP_BINARY . ' ' . escapeshellarg($scriptPath) . " {$orderBId} {$productId} {$concAdminId}";

            $childEnv = array_merge(getenv() ?: [], ['DB_DATABASE' => $dbName]);
            $procA = proc_open($cmdA, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA, base_path(), $childEnv);
            $procB = proc_open($cmdB, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB, base_path(), $childEnv);

            $outA = stream_get_contents($pipesA[1]);
            $outB = stream_get_contents($pipesB[1]);
            fclose($pipesA[1]);
            fclose($pipesA[2]);
            fclose($pipesB[1]);
            fclose($pipesB[2]);
            proc_close($procA);
            proc_close($procB);
            @unlink($scriptPath);

            $outputs = [$outA, $outB];
            $okCount = count(array_filter($outputs, fn ($o) => str_starts_with((string) $o, 'OK:')));
            $errCount = count(array_filter($outputs, fn ($o) => str_starts_with((string) $o, 'ERR:')));

            $this->assertSame(1, $okCount, 'Exactly one concurrent amendment should claim the last unit. Outputs: ' . json_encode($outputs));
            $this->assertSame(1, $errCount, 'Exactly one concurrent amendment must fail cleanly. Outputs: ' . json_encode($outputs));

            $finalStock = (int) $pdo->query("SELECT stock_quantity FROM products WHERE id = {$productId}")->fetchColumn();
            $this->assertSame(0, $finalStock, 'Stock must stop cleanly at 0 and never oversell negative.');
        } finally {
            // Remove committed synthetic concurrency fixture rows cleanly
            if ($productId || $concCatId || $concAdminId || $concCustId) {
                $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
                if ($orderAId || $orderBId) {
                    $ids = implode(',', array_filter([$orderAId, $orderBId]));
                    $pdo->exec("DELETE FROM order_amendments WHERE order_id IN ({$ids})");
                    $pdo->exec("DELETE FROM sales_invoice_items WHERE sales_invoice_id IN (SELECT id FROM sales_invoices WHERE order_id IN ({$ids}))");
                    $pdo->exec("DELETE FROM sales_invoices WHERE order_id IN ({$ids})");
                    $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'Order' AND entity_id IN ({$ids})");
                    $pdo->exec("DELETE FROM order_timeline_events WHERE order_id IN ({$ids})");
                    $pdo->exec("DELETE FROM order_item_cost_layers WHERE order_item_id IN (SELECT id FROM order_items WHERE order_id IN ({$ids}))");
                    $pdo->exec("DELETE FROM order_items WHERE order_id IN ({$ids})");
                    $pdo->exec("DELETE FROM orders WHERE id IN ({$ids})");
                }
                if ($productId) {
                    $pdo->exec("DELETE FROM inventory_movements WHERE product_id = {$productId}");
                    $pdo->exec("DELETE FROM inventory_cost_layers WHERE product_id = {$productId}");
                    $pdo->exec("DELETE FROM products WHERE id = {$productId}");
                }
                if ($concCatId) {
                    $pdo->exec("DELETE FROM categories WHERE id = {$concCatId}");
                }
                if ($concAdminId || $concCustId) {
                    $uIds = implode(',', array_filter([$concAdminId, $concCustId]));
                    $pdo->exec("DELETE FROM users WHERE id IN ({$uIds})");
                }
                $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
            }
        }
    }

    public function test_cod_amendment_recalculates_vat_proportional_discount_authorized_override_and_delivery_cod_clearing(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $beforeStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $base1120Gl = (float) $beforeStatus->json('channels.courier_cod_clearing.gl_balance');
        $base1120Sub = (float) $beforeStatus->json('channels.courier_cod_clearing.subledger_balance');

        // Enable 5% VAT temporarily inside test transaction
        Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'vat_rate'], ['value' => '5']);

        $p1 = $this->makeSimpleProductWithLayers([['qty' => 6, 'cost' => 120.00]], 400.00);
        // Initial COD order: 2 x 400 = 800 subtotal, 80 discount (10%), 60 shipping, 36 VAT (5% on 720) -> 816 total
        $order = $this->createOnlineOrder(
            [['product' => $p1, 'quantity' => 2, 'unit_price' => 400.00]],
            'confirmed',
            'cash_on_delivery',
            0.00,
            60.00,
            80.00
        );
        $order->update(['tax_amount' => 36.00, 'total_amount' => 816.00]);

        // Authorized staff with orders.price_override + orders.manage
        $overrideStaff = User::create([
            'name' => 'Override Manager',
            'email' => 'ovr_mgr_' . Str::random(5) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view', 'orders.manage', 'orders.price_override'],
            'status' => 'active',
        ]);
        Sanctum::actingAs($overrideStaff, ['admin:access']);

        // Amend to 3 units with custom unit_price = 500 (subtotal 1500), proportional discount (150),
        // override shipping to 100 -> taxable 1350, 5% VAT = 67.50, total = 1517.50
        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Upgrade qty with approved corporate unit price',
            'repricing_mode' => 'proportional',
            'shipping_mode' => 'override',
            'shipping_amount' => 100.00,
            'items' => [
                [
                    'product_id' => $p1->id,
                    'quantity' => 3,
                    'unit_price' => 500.00,
                    'price_override_reason' => 'Corporate bulk tier approved',
                ],
            ],
        ])->assertStatus(201);

        $res->assertJsonPath('amendment.after_snapshot.subtotal', 1500)
            ->assertJsonPath('amendment.after_snapshot.discount_amount', 150)
            ->assertJsonPath('amendment.after_snapshot.shipping_amount', 100)
            ->assertJsonPath('amendment.after_snapshot.tax_amount', 67.5)
            ->assertJsonPath('amendment.after_snapshot.total_amount', 1517.5)
            ->assertJsonPath('order.payment_status', 'pending')
            ->assertJsonPath('financial_summary.outstanding_balance', 1517.5);

        // Deliver amended COD order and check balanced GL & 1120 COD clearing parity
        Sanctum::actingAs($this->admin, ['admin:access']);
        $order->refresh();
        $order->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($order->fresh());
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');

        $debits = round((float) $saleJe->lines->sum('debit'), 2);
        $credits = round((float) $saleJe->lines->sum('credit'), 2);
        $this->assertSame($debits, $credits);
        $this->assertSame(1517.50, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1120')?->debit);
        $this->assertSame(67.50, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2030')?->credit);
        $this->assertSame(1500.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4010')?->credit);
        $this->assertSame(100.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4030')?->credit);
        $this->assertSame(150.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '4090')?->debit);
        $this->assertSame(360.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '5010')?->debit);
        $this->assertSame(360.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1200')?->credit);

        $afterStatus = $this->getJson('/api/admin/accounting/reconciliation/status')->assertOk();
        $this->assertEqualsWithDelta($base1120Gl + 1517.50, (float) $afterStatus->json('channels.courier_cod_clearing.gl_balance'), 0.01);
        $this->assertEqualsWithDelta($base1120Sub + 1517.50, (float) $afterStatus->json('channels.courier_cod_clearing.subledger_balance'), 0.01);
    }
}
