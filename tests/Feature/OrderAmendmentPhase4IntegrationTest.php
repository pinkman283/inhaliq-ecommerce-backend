<?php

namespace Tests\Feature;

use App\DTOs\Courier\ShipmentBookingDTO;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\InventoryCostLayer;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationSession;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryCostingService;
use App\Services\OrderReturnService;
use App\Services\RefundAdjustmentService;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderAmendmentPhase4IntegrationTest extends TestCase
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
            ['email' => 'phase4_edit_admin@example.com'],
            [
                'name' => 'Phase4 Admin',
                'password' => Hash::make('Secret123!'),
                'role' => 'super_admin',
                'status' => 'active',
            ]
        );

        $this->customer = User::firstOrCreate(
            ['email' => 'phase4_edit_cust@example.com'],
            [
                'name' => 'Phase4 Customer',
                'password' => Hash::make('Secret123!'),
                'role' => 'customer',
                'status' => 'active',
            ]
        );

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase4-edit-cat'],
            ['name' => 'Phase4 Edit Cat']
        );

        if ((string) Setting::get('vat_enabled', '0') !== '0') {
            Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '0']);
        }
    }

    private function makeProductWithLayers(array $layersSpec, float $price): Product
    {
        $totalQty = array_sum(array_column($layersSpec, 'qty'));
        $product = Product::create([
            'name' => 'P4 SKU ' . Str::random(5),
            'slug' => 'p4-sku-' . strtolower(Str::random(8)),
            'sku' => 'P4-' . strtoupper(Str::random(6)),
            'category_id' => $this->category->id,
            'price' => $price,
            'cost_price' => $layersSpec[0]['cost'] ?? 100.00,
            'stock_quantity' => $totalQty,
            'is_active' => true,
            'description' => 'Phase 4 integration SKU',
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
            $layer->created_at = now()->subMinutes(20 - $idx);
            $layer->save();
        }

        return $product;
    }

    private function createOrder(
        array $itemsSpec,
        string $status = 'confirmed',
        string $paymentMethod = 'cash_on_delivery',
        float $shipping = 60.00,
        float $promoDiscount = 0.00
    ): Order {
        $subtotal = 0.00;
        foreach ($itemsSpec as $spec) {
            $subtotal += round($spec['price'] * $spec['qty'], 2);
        }

        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_number' => 'ORD-P4-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'origin_type' => 'web',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01755123456',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'House 10, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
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
            'order_status' => $status,
        ]);

        foreach ($itemsSpec as $spec) {
            /** @var Product $p */
            $p = $spec['product'];
            $order->items()->create([
                'product_id' => $p->id,
                'product_name' => $p->name,
                'product_sku' => $p->sku,
                'unit_price' => $spec['price'],
                'original_unit_price' => $spec['price'],
                'quantity' => $spec['qty'],
                'discount_amount' => 0.00,
                'total_price' => round($spec['price'] * $spec['qty'], 2),
                'net_total' => round($spec['price'] * $spec['qty'], 2),
            ]);
        }

        app(SalesInvoiceService::class)->issueForOrder($order->fresh('items'), $this->admin->id);
        $order = InventoryCostingService::fulfillOrderAndComputeCogs($order);

        return $order->fresh(['items', 'activeSalesInvoice', 'salesInvoices']);
    }

    public function test_additional_charge_coa_mapping_taxability_delivery_and_cancellation_balance(): void
    {
        Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'vat_rate'], ['value' => '10']);

        Sanctum::actingAs($this->admin, ['*']);

        $prod = $this->makeProductWithLayers([['qty' => 10, 'cost' => 300.00]], 1000.00);
        $order = $this->createOrder([['product' => $prod, 'qty' => 1, 'price' => 1000.00]], 'confirmed', 'cash_on_delivery', 60.00);

        // 3 distinct COA-mapped extra charges:
        // - shipping_surcharge: 80 (non-taxable) -> COA 4030
        // - service_addon: 120 (taxable) -> COA 4010
        // - other_income: 50 (non-taxable) -> COA 4035 (Operating Order Handling & Surcharge Income)
        // Merchandise net = 1000. Taxable base = 1000 + 120 = 1120 -> VAT (10%) = 112.00.
        // Total = 1000 + 250 + 60 + 112 = 1422.00.
        $res = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Add COA-mapped charges across 4010, 4030, and 4035',
            'items' => [['product_id' => $prod->id, 'quantity' => 1]],
            'additional_charges' => [
                [
                    'name' => 'Express Zone Surcharge',
                    'charge_type' => 'shipping_surcharge',
                    'type' => 'fixed',
                    'value' => 80,
                    'is_taxable' => false,
                    'reason' => 'Remote express carrier surcharge',
                ],
                [
                    'name' => 'Calibration Setup',
                    'charge_type' => 'service_addon',
                    'type' => 'fixed',
                    'value' => 120,
                    'is_taxable' => true,
                    'reason' => 'Custom device pressure calibration',
                ],
                [
                    'name' => 'Luxury Gift Box',
                    'charge_type' => 'other_income',
                    'type' => 'fixed',
                    'value' => 50,
                    'is_taxable' => false,
                    'reason' => 'Gift wrap box fee',
                ],
            ],
            'idempotency_key' => 'p4-coa-' . Str::random(6),
        ]);
        $res->assertCreated();
        $this->assertEquals(1422.00, $res->json('order.total_amount'));

        $fresh = $order->fresh(['items', 'payments']);
        $fresh->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($fresh);
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');

        // Verify Credits by COA account:
        // 4010: subtotal 1000 + service_addon 120 = 1120
        // 4030: shipping 60 + shipping_surcharge 80 = 140
        // 4035: other_income 50 = 50 (4040 stays 0)
        // 2030: VAT = 112
        $creditFor = fn (string $code) => round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === $code)->sum('credit'), 2);
        $this->assertEquals(1120.00, $creditFor('4010'));
        $this->assertEquals(140.00, $creditFor('4030'));
        $this->assertEquals(50.00, $creditFor('4035'));
        $this->assertEquals(0.00, $creditFor('4040'));
        $this->assertEquals(112.00, $creditFor('2030'));
        $this->assertEquals(1422.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '1120')->sum('debit'), 2));
        $this->assertEquals(
            round((float) $saleJe->lines->sum('debit'), 2),
            round((float) $saleJe->lines->sum('credit'), 2)
        );

        // Post-delivery cancellation reverses all 3 charge accounts + VAT + 1120 + COGS in balance
        $fresh->update(['order_status' => 'cancelled']);
        $cancelJe = AccountingService::postOrderCancellation($fresh->fresh(), 'Post-delivery multi-COA test cancel', $this->admin);
        $this->assertNotNull($cancelJe);
        $cancelJe->load('lines.account');
        $debitFor = fn (string $code) => round((float) $cancelJe->lines->filter(fn ($l) => $l->account->account_code === $code)->sum('debit'), 2);
        $this->assertEquals(1120.00, $debitFor('4010'));
        $this->assertEquals(140.00, $debitFor('4030'));
        $this->assertEquals(50.00, $debitFor('4035'));
        $this->assertEquals(0.00, $debitFor('4040'));
        $this->assertEquals(112.00, $debitFor('2030'));
        $this->assertEquals(
            round((float) $cancelJe->lines->sum('debit'), 2),
            round((float) $cancelJe->lines->sum('credit'), 2)
        );
    }

    public function test_lifecycle_edit_partial_collect_courier_cod_delivery_adjustment_invoice_search_and_customer_parity(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $prodA = $this->makeProductWithLayers([['qty' => 6, 'cost' => 400.00], ['qty' => 6, 'cost' => 450.00]], 1000.00);
        $prodB = $this->makeProductWithLayers([['qty' => 10, 'cost' => 200.00]], 500.00);

        $order = $this->createOrder([['product' => $prodA, 'qty' => 2, 'price' => 1000.00]], 'confirmed', 'cash_on_delivery', 60.00, 0.00);
        $origInvNum = $order->activeSalesInvoice->invoice_number;
        $origInvId = $order->activeSalesInvoice->id;

        // 1. Edit Order: add prodB (500), item manual discount 10% on prodA (200), charge +50, shipping 60 -> 2000+500-200+50+60 = 2410
        $editRes = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Customer added mask + VIP item discount + gift box',
            'items' => [
                [
                    'product_id' => $prodA->id,
                    'quantity' => 2,
                    'manual_discount_type' => 'percentage',
                    'manual_discount_value' => 10,
                    'manual_discount_reason' => 'VIP 10% off device',
                ],
                [
                    'product_id' => $prodB->id,
                    'quantity' => 1,
                ],
            ],
            'additional_charges' => [
                [
                    'name' => 'Gift Wrap',
                    'charge_type' => 'other_income',
                    'type' => 'fixed',
                    'value' => 50,
                    'is_taxable' => false,
                    'reason' => 'Gift packaging',
                ],
            ],
            'idempotency_key' => 'p4-life-1-' . Str::random(6),
        ])->assertCreated();

        $newInvNum = $editRes->json('current_invoice.invoice_number');
        $newInvId = $editRes->json('current_invoice.id');
        $this->assertEquals(2410.00, $editRes->json('order.total_amount'));
        $this->assertNotSame($origInvNum, $newInvNum);

        // 2. Partial supplemental payment of BDT 410 (leaving 2000 remaining COD)
        $this->postJson("/api/admin/orders/{$order->id}/amendments/collect", [
            'amount' => 410.00,
            'payment_method' => 'bkash',
            'reference' => 'BK-P4-410',
            'idempotency_key' => 'p4-col-' . Str::random(6),
        ])->assertCreated();

        // 3. Courier COD suggestion & DTO must use live outstanding balance (2000), NOT gross total (2410)!
        $courierRes = $this->getJson("/api/admin/orders/{$order->id}/courier-options")->assertOk()->json();
        $this->assertEquals(2000.00, $courierRes['suggested_cod_amount']);
        $dto = ShipmentBookingDTO::fromOrder($order->fresh('items'));
        $this->assertEquals(2000.00, $dto->codAmount);

        // 4. Invoice Search by BOTH superseded (INV-R1) and current (INV-R2) across Orders & Sales + Historical Invoice Endpoint
        $this->getJson("/api/admin/orders?search=" . urlencode($origInvNum))
            ->assertOk()
            ->assertJsonFragment(['order_number' => $order->order_number]);
        $this->getJson("/api/admin/sales?search=" . urlencode($origInvNum))
            ->assertOk()
            ->assertJsonFragment(['order_number' => $order->order_number]);

        $histInvPayload = $this->getJson("/api/admin/sales/invoice/{$order->id}?invoice_id={$origInvId}")->assertOk()->json();
        $this->assertSame('void', $histInvPayload['invoice_status']);
        $this->assertTrue($histInvPayload['is_superseded']);
        $this->assertSame($newInvNum, $histInvPayload['superseded_by_invoice_number']);
        $this->assertEquals(2060.00, $histInvPayload['financials']['total_amount']);

        $currInvPayload = $this->getJson("/api/admin/sales/invoice/{$order->id}?invoice_id={$newInvId}")->assertOk()->json();
        $this->assertSame('issued', $currInvPayload['invoice_status']);
        $this->assertEquals(2410.00, $currInvPayload['financials']['total_amount']);

        // 5. Deliver order -> verify GL settles 2020 (410) + 1120 (2000) cleanly
        $deliveredOrder = $order->fresh(['items', 'payments']);
        $deliveredOrder->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($deliveredOrder);
        $this->assertNotNull($saleJe);
        $saleJe->load('lines.account');
        $this->assertEquals(410.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '2020')?->debit);
        $this->assertEquals(2000.00, (float) $saleJe->lines->first(fn ($l) => $l->account->account_code === '1120')?->debit);

        // 6. Post-delivery Issue Adjustment (receivable_credit BDT 150 goodwill) does NOT mutate order items, stock, total_amount or active invoice
        $adjService = app(RefundAdjustmentService::class);
        $adjDraft = $adjService->createDraft($deliveredOrder->fresh(), [
            'category' => 'price_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 150.00,
            'reason' => 'Post-delivery packaging scratch allowance',
        ], $this->admin);
        $adjIssued = $adjService->issue($adjDraft, $this->admin, []);
        $this->assertSame('issued', $adjIssued->status);

        $afterAdj = $deliveredOrder->fresh(['items', 'activeSalesInvoice']);
        $this->assertEquals(2410.00, (float) $afterAdj->total_amount); // order agreement unchanged
        $this->assertEquals(2410.00, (float) $afterAdj->activeSalesInvoice->total_amount); // invoice unchanged
        $this->assertEquals(1850.00, (float) $afterAdj->outstanding_balance); // 2000 - 150 waiver
        $this->assertSame(10, (int) $prodA->fresh()->stock_quantity); // 12 - 2 = 10 untouched
        $this->assertSame(9, (int) $prodB->fresh()->stock_quantity); // 10 - 1 = 9 untouched

        // 7. Customer-facing parity check
        Sanctum::actingAs($this->customer, ['*']);
        $custOrder = $this->getJson("/api/orders/{$order->order_number}")->assertOk()->json();
        $this->assertEquals(2410.00, $custOrder['total_amount']);
        $this->assertEquals(200.00, $custOrder['manual_discount_amount']);
        $this->assertEquals(50.00, $custOrder['additional_charges_total']);
        $this->assertEquals(1850.00, $custOrder['outstanding_balance']);

        $custInv = $this->getJson("/api/orders/{$order->order_number}/invoice")->assertOk()->json();
        $this->assertSame($newInvNum, $custInv['invoice_number']);
        $this->assertEquals(2410.00, $custInv['financials']['total_amount']);

        // 8. Collect remaining COD balance (1850), then process post-delivery partial customer return on edited order with stock restock + balanced GL
        Sanctum::actingAs($this->admin, ['*']);
        $afterAdj->recordPayment(1850.00, 'cash_on_delivery', 'full_payment', 'manual', 'COD-P4-1850', 'COD collected', $this->admin->id, 'completed');

        $retService = app(OrderReturnService::class);
        $prodBItem = $afterAdj->items->firstWhere('product_id', $prodB->id);
        $ret = $retService->createReturn($afterAdj->fresh('items'), [
            'return_type' => 'customer_return',
            'return_reason' => 'Mask kit size mismatch',
            'refund_method' => 'store_credit',
            'items' => [[
                'order_item_id' => $prodBItem->id,
                'quantity_returned' => 1,
                'condition' => 'unopened',
            ]],
        ], $this->admin);
        $retService->receiveReturn($ret, [], $this->admin);
        $retService->inspectAndDispose($ret, [[
            'id' => $ret->items()->first()->id,
            'disposition' => 'restock_sellable',
            'qc_status' => 'passed',
        ]], $this->admin);
        $retService->processRefund($ret->fresh('items'), ['refund_method' => 'store_credit'], $this->admin);
        $this->assertSame(10, (int) $prodB->fresh()->stock_quantity);

        // Verify ALL posted JournalEntries across the entire lifecycle are balanced (Debits === Credits)
        $unbalanced = DB::select("
            SELECT je.id
            FROM journal_entries je
            JOIN journal_entry_lines jel ON jel.journal_entry_id = je.id
            WHERE je.status = 'posted'
            GROUP BY je.id
            HAVING ABS(SUM(jel.debit) - SUM(jel.credit)) > 0.01
        ");
        $this->assertCount(0, $unbalanced);
    }

    public function test_order_state_restrictions_across_all_lifecycle_statuses_and_permissions(): void
    {
        $prod = $this->makeProductWithLayers([['qty' => 20, 'cost' => 100.00]], 500.00);
        $blockedStatuses = ['shipped', 'delivered', 'cancelled', 'returned', 'refunded'];

        // View-only staff rejected with 403
        $viewer = User::create([
            'name' => 'Orders Viewer',
            'email' => 'p4_view_' . Str::random(5) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['orders.view'],
            'status' => 'active',
        ]);
        Sanctum::actingAs($viewer, ['*']);
        $pendingOrder = $this->createOrder([['product' => $prod, 'qty' => 1, 'price' => 500.00]], 'pending');
        $this->postJson("/api/admin/orders/{$pendingOrder->id}/amendments/preview", [
            'items' => [['product_id' => $prod->id, 'quantity' => 2]],
        ])->assertStatus(403);
        $this->postJson("/api/admin/orders/{$pendingOrder->id}/amendments", [
            'reason' => 'Unauthorized edit attempt',
            'items' => [['product_id' => $prod->id, 'quantity' => 2]],
            'idempotency_key' => 'v-' . Str::random(6),
        ])->assertStatus(403);

        // Privileged user can edit pending/confirmed/processing, blocked (422) on shipped/delivered/cancelled/returned/refunded
        Sanctum::actingAs($this->admin, ['*']);
        foreach (['pending', 'confirmed', 'processing'] as $okStatus) {
            $okOrder = $this->createOrder([['product' => $prod, 'qty' => 1, 'price' => 500.00]], $okStatus);
            $this->postJson("/api/admin/orders/{$okOrder->id}/amendments/preview", [
                'items' => [['product_id' => $prod->id, 'quantity' => 2]],
            ])->assertOk()->assertJsonPath('eligible', true);
        }

        foreach ($blockedStatuses as $badStatus) {
            $badOrder = $this->createOrder([['product' => $prod, 'qty' => 1, 'price' => 500.00]], $badStatus);
            $this->postJson("/api/admin/orders/{$badOrder->id}/amendments", [
                'reason' => "Attempt edit in {$badStatus}",
                'items' => [['product_id' => $prod->id, 'quantity' => 2]],
                'idempotency_key' => "bad-{$badStatus}-" . Str::random(6),
            ])->assertStatus(422);
        }
    }

    public function test_partial_refund_on_taxable_products_with_discounts_and_shipping_exclusion(): void
    {
        Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'vat_rate'], ['value' => '15']);
        Sanctum::actingAs($this->admin, ['*']);

        $prod = $this->makeProductWithLayers([['qty' => 10, 'cost' => 300.00]], 1000.00);
        $order = $this->createOrder([['product' => $prod, 'qty' => 1, 'price' => 1000.00]], 'confirmed', 'bkash', 60.00);

        // Apply 100 item manual discount + 100 order manual discount -> pre-tax net = 800, 15% VAT = 120, shipping = 60 -> total = 980
        $editRes = $this->postJson("/api/admin/orders/{$order->id}/amendments", [
            'reason' => 'Apply mixed item & order manual discounts under 15% VAT',
            'items' => [[
                'product_id' => $prod->id,
                'quantity' => 1,
                'manual_discount_type' => 'fixed',
                'manual_discount_value' => 100.00,
                'manual_discount_reason' => 'Item discount',
            ]],
            'order_manual_discount' => [
                'type' => 'fixed',
                'value' => 100.00,
                'reason' => 'Order discount',
            ],
            'idempotency_key' => 'vat-disc-' . Str::random(6),
        ])->assertCreated();

        $this->assertEquals(980.00, $editRes->json('order.total_amount'));
        $fresh = $order->fresh(['items']);
        $fresh->recordPayment(980.00, 'bkash', 'full_payment', 'manual');
        $fresh->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        AccountingService::postOrderSale($fresh->fresh(['items', 'payments']));

        $adjSvc = app(RefundAdjustmentService::class);
        $vatCoaId = ChartOfAccount::where('account_code', '2030')->value('id');
        $contraCoaId = ChartOfAccount::where('account_code', '4095')->value('id');

        // 1. Shipping adjustment of 60 -> 0% VAT! (Dr 4030 = 60, Dr 2030 = 0)
        $shipDraft = $adjSvc->createDraft($fresh->fresh(), [
            'category' => 'shipping_adjustment',
            'adjustment_amount' => 60.00,
            'settlement_channel' => 'cash',
            'reason' => 'Waive non-taxable shipping',
        ], $this->admin);
        $shipAdj = $adjSvc->issue($shipDraft, $this->admin);
        $shipJe = $shipAdj->journalEntry->load('lines');
        $this->assertEquals(0.00, round((float) $shipJe->lines->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));

        // 2. 50% partial refund of merchandise (460 of 920 taxable gross) -> reverses exact 60.00 VAT + 400.00 contra (NOT 120 * 460 / 980 = 56.33!)
        $part1Draft = $adjSvc->createDraft($fresh->fresh(), [
            'category' => 'price_adjustment',
            'adjustment_amount' => 460.00,
            'settlement_channel' => 'cash',
            'reason' => '50% merchandise refund',
        ], $this->admin);
        $part1 = $adjSvc->issue($part1Draft, $this->admin);
        $part1Je = $part1->journalEntry->load('lines');
        $this->assertEquals(60.00, round((float) $part1Je->lines->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));
        $this->assertEquals(400.00, round((float) $part1Je->lines->where('chart_of_account_id', $contraCoaId)->sum('debit'), 2));

        // 3. Second sequential 50% refund (460) -> reverses remaining 60.00 VAT; total 2030 debits = 120.00 == original posted VAT
        $part2Draft = $adjSvc->createDraft($fresh->fresh(), [
            'category' => 'price_adjustment',
            'adjustment_amount' => 460.00,
            'settlement_channel' => 'cash',
            'reason' => 'Remaining 50% merchandise refund',
        ], $this->admin);
        $part2 = $adjSvc->issue($part2Draft, $this->admin);
        $part2Je = $part2->journalEntry->load('lines');
        $this->assertEquals(60.00, round((float) $part2Je->lines->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));
        $this->assertEquals(0.00, AccountingService::resolveReversibleVatAmount($fresh->fresh(), 100.00));
    }

    public function test_mixed_taxable_and_nontaxable_item_returns_multiple_refunds_and_full_cancellation(): void
    {
        Setting::updateOrCreate(['key' => 'vat_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'vat_rate'], ['value' => '15']);
        Sanctum::actingAs($this->admin, ['*']);

        $taxProd = $this->makeProductWithLayers([['qty' => 10, 'cost' => 250.00]], 500.00);
        $exemptProd = $this->makeProductWithLayers([['qty' => 10, 'cost' => 200.00]], 500.00);

        // Create mixed order: 2 units taxable (1000 + 150 VAT = 1150) + 1 unit non-taxable (500 + 0 VAT = 500) + charges (4035: 100 non-tax, 4030: 40 non-tax, 4010: 200 + 30 VAT = 230) + 60 shipping = 2080
        $order = Order::create([
            'user_id' => $this->customer->id,
            'order_number' => 'ORD-MXVAT-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'origin_type' => 'web',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01755123456',
            'shipping_address' => ['full_name' => $this->customer->name, 'address_line1' => 'House 1', 'city' => 'Dhaka', 'postal_code' => '1212', 'country' => 'Bangladesh'],
            'subtotal' => 1500.00,
            'discount_amount' => 0.00,
            'additional_charges' => [
                ['key' => 'c1', 'name' => 'Gift Wrap', 'charge_type' => 'other_income', 'account_code' => '4035', 'type' => 'fixed', 'value' => 100.00, 'amount' => 100.00, 'is_taxable' => false, 'reason' => 'Wrap'],
                ['key' => 'c2', 'name' => 'Express Rush', 'charge_type' => 'shipping_surcharge', 'account_code' => '4030', 'type' => 'fixed', 'value' => 40.00, 'amount' => 40.00, 'is_taxable' => false, 'reason' => 'Rush'],
                ['key' => 'c3', 'name' => 'Setup Service', 'charge_type' => 'service_addon', 'account_code' => '4010', 'type' => 'fixed', 'value' => 200.00, 'amount' => 200.00, 'is_taxable' => true, 'reason' => 'Setup'],
            ],
            'additional_charges_total' => 340.00,
            'shipping_amount' => 60.00,
            'tax_amount' => 180.00, // 150 on taxProd + 30 on service_addon
            'total_amount' => 2080.00,
            'paid_amount' => 2080.00,
            'outstanding_balance' => 0.00,
            'payment_method' => 'bkash',
            'payment_status' => 'paid',
            'order_status' => 'confirmed',
        ]);
        $taxItem = $order->items()->create([
            'product_id' => $taxProd->id,
            'product_name' => $taxProd->name,
            'product_sku' => $taxProd->sku,
            'unit_price' => 500.00,
            'original_unit_price' => 500.00,
            'quantity' => 2,
            'discount_amount' => 0.00,
            'tax_amount' => 150.00,
            'total_price' => 1000.00,
            'net_total' => 1150.00,
        ]);
        $exemptItem = $order->items()->create([
            'product_id' => $exemptProd->id,
            'product_name' => $exemptProd->name,
            'product_sku' => $exemptProd->sku,
            'unit_price' => 500.00,
            'original_unit_price' => 500.00,
            'quantity' => 1,
            'discount_amount' => 0.00,
            'tax_amount' => 0.00,
            'total_price' => 500.00,
            'net_total' => 500.00,
        ]);
        $order->recordPayment(2080.00, 'bkash', 'full_payment', 'manual');
        $order = InventoryCostingService::fulfillOrderAndComputeCogs($order->fresh('items'));
        app(SalesInvoiceService::class)->issueForOrder($order, $this->admin->id);
        $order->update(['order_status' => 'delivered', 'delivered_at' => now()]);
        $saleJe = AccountingService::postOrderSale($order->fresh(['items', 'payments']));
        $saleJe->load('lines.account');
        $this->assertEquals(100.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '4035')->sum('credit'), 2));
        $this->assertEquals(100.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '4030')->sum('credit'), 2));
        $this->assertEquals(1700.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '4010')->sum('credit'), 2));
        $this->assertEquals(0.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '4040')->sum('credit'), 2));
        $this->assertEquals(180.00, round((float) $saleJe->lines->filter(fn ($l) => $l->account->account_code === '2030')->sum('credit'), 2));

        $retSvc = app(OrderReturnService::class);
        $adjSvc = app(RefundAdjustmentService::class);
        $vatCoaId = ChartOfAccount::where('account_code', '2030')->value('id');
        $contraCoaId = ChartOfAccount::where('account_code', '4095')->value('id');

        // Step 1: Return ONLY the non-taxable item (500, store_credit) -> 0.00 VAT reversed, 500.00 on 4095, 500.00 store credit!
        $ret1 = $retSvc->createReturn($order->fresh(), [
            'return_type' => 'customer_return',
            'return_reason' => 'Exempt product unwanted',
            'items' => [['order_item_id' => $exemptItem->id, 'quantity_returned' => 1]],
        ], $this->admin);
        $ret1 = $retSvc->receiveReturn($ret1, [], $this->admin);
        $ret1 = $retSvc->inspectAndDispose($ret1, [['id' => $ret1->items->first()->id, 'disposition' => 'restock_sellable']], $this->admin);
        $ret1 = $retSvc->processRefund($ret1, ['refund_amount' => 500.00, 'refund_method' => 'store_credit'], $this->admin);

        $ret1Je = JournalEntry::where('reference_type', 'OrderReturn')->where('reference_id', $ret1->id)->firstOrFail();
        $this->assertEquals(0.00, round((float) $ret1Je->lines()->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));
        $this->assertEquals(500.00, round((float) $ret1Je->lines()->where('chart_of_account_id', $contraCoaId)->sum('debit'), 2));
        $this->assertEquals(500.00, StoreCreditService::getBalance($this->customer->fresh()));

        // Step 2: Return 1 of 2 units of taxable item (575, cash) -> exact 75.00 VAT reversed, 500.00 on 4095!
        $ret2 = $retSvc->createReturn($order->fresh(), [
            'return_type' => 'customer_return',
            'return_reason' => '1 taxable unit damaged',
            'items' => [['order_item_id' => $taxItem->id, 'quantity_returned' => 1]],
        ], $this->admin);
        $ret2 = $retSvc->receiveReturn($ret2, [], $this->admin);
        $ret2 = $retSvc->inspectAndDispose($ret2, [['id' => $ret2->items->first()->id, 'disposition' => 'restock_sellable']], $this->admin);
        $ret2 = $retSvc->processRefund($ret2, ['refund_amount' => 575.00, 'refund_method' => 'cash'], $this->admin);

        $ret2Je = JournalEntry::where('reference_type', 'OrderReturn')->where('reference_id', $ret2->id)->firstOrFail();
        $this->assertEquals(75.00, round((float) $ret2Je->lines()->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));
        $this->assertEquals(500.00, round((float) $ret2Je->lines()->where('chart_of_account_id', $contraCoaId)->sum('debit'), 2));

        // Step 3: Itemized partial adjustment on remaining taxable item (575, cash) -> exact 75.00 VAT reversed!
        $adj3Draft = $adjSvc->createDraft($order->fresh(), [
            'category' => 'price_adjustment',
            'adjustment_amount' => 575.00,
            'settlement_channel' => 'cash',
            'reason' => 'Refund 2nd taxable unit',
            'items' => [['order_item_id' => $taxItem->id, 'quantity' => 1, 'amount' => 575.00]],
        ], $this->admin);
        $adj3 = $adjSvc->issue($adj3Draft, $this->admin);
        $adj3Je = $adj3->journalEntry->load('lines');
        $this->assertEquals(75.00, round((float) $adj3Je->lines->where('chart_of_account_id', $vatCoaId)->sum('debit'), 2));

        // Step 4: Full cancellation after prior sequential returns & adjustments -> reverses ONLY remaining 30.00 VAT (service_addon VAT), 4035=100, 4030=100, 4040=0!
        $order->fresh()->update(['order_status' => 'cancelled']);
        $cancelJe = AccountingService::postOrderCancellation($order->fresh(), 'Final cancel remainder', $this->admin);
        $this->assertNotNull($cancelJe);
        $cancelJe->load('lines.account');
        $debitFor = fn (string $code) => round((float) $cancelJe->lines->filter(fn ($l) => $l->account->account_code === $code)->sum('debit'), 2);
        $this->assertEquals(30.00, $debitFor('2030'));
        $this->assertEquals(100.00, $debitFor('4035'));
        $this->assertEquals(100.00, $debitFor('4030'));
        $this->assertEquals(0.00, $debitFor('4040'));
        $this->assertEquals(
            round((float) $cancelJe->lines->sum('debit'), 2),
            round((float) $cancelJe->lines->sum('credit'), 2)
        );
    }

    public function test_pos_additional_charge_revenue_classification_historical_4040_and_bank_reconciliation(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        // 1. POS order with service_addon (150 -> 4020) and other_income (50 -> 4035), zero 4010/4040
        $posOrder = Order::create([
            'order_number' => 'ORD-POS4035-' . strtoupper(Str::random(5)),
            'order_source' => 'pos',
            'origin_type' => 'pos',
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000.00,
            'discount_amount' => 0.00,
            'additional_charges' => [
                ['key' => 'p1', 'name' => 'POS Setup', 'charge_type' => 'service_addon', 'account_code' => '4010', 'type' => 'fixed', 'value' => 150.00, 'amount' => 150.00, 'is_taxable' => false, 'reason' => 'POS addon'],
                ['key' => 'p2', 'name' => 'POS Bag Fee', 'charge_type' => 'other_income', 'account_code' => '4035', 'type' => 'fixed', 'value' => 50.00, 'amount' => 50.00, 'is_taxable' => false, 'reason' => 'Bag'],
            ],
            'additional_charges_total' => 200.00,
            'shipping_amount' => 0.00,
            'tax_amount' => 0.00,
            'total_amount' => 1200.00,
            'paid_amount' => 1200.00,
            'outstanding_balance' => 0.00,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'order_status' => 'delivered',
            'delivered_at' => now(),
        ]);

        $posJe = AccountingService::postOrderSale($posOrder, [['method' => 'cash', 'amount' => 1200.00]]);
        $posJe->load('lines.account');
        $creditFor = fn (string $code) => round((float) $posJe->lines->filter(fn ($l) => $l->account->account_code === $code)->sum('credit'), 2);
        $this->assertEquals(1150.00, $creditFor('4020')); // 1000 product + 150 service_addon
        $this->assertEquals(50.00, $creditFor('4035'));
        $this->assertEquals(0.00, $creditFor('4010'));
        $this->assertEquals(0.00, $creditFor('4040'));

        // 2. Historical pre-4035 Sale JE posted to 4040 still reverses cleanly without modifying history
        $legacyOrder = $this->createOrder([['product' => $this->makeProductWithLayers([['qty' => 5, 'cost' => 100]], 500.00), 'qty' => 1, 'price' => 500.00]], 'delivered');
        $coa4040 = AccountingService::resolveChartOfAccount('4040');
        $coa4010 = AccountingService::resolveChartOfAccount('4010');
        $coa1120 = AccountingService::resolveChartOfAccount('1120');
        $legacySale = AccountingService::postJournalEntry([
            'entry_date' => now()->toDateString(),
            'reference_type' => 'Order',
            'reference_id' => $legacyOrder->id,
            'reference_number' => $legacyOrder->order_number,
            'narration' => 'Legacy pre-4035 sale',
            'idempotency_key' => 'leg-4040-' . $legacyOrder->id,
            'source_module' => 'ORDER_SALE',
            'status' => 'posted',
        ], [
            ['chart_of_account_id' => $coa1120->id, 'debit' => 550.00, 'credit' => 0.00, 'memo' => 'AR'],
            ['chart_of_account_id' => $coa4010->id, 'debit' => 0.00, 'credit' => 500.00, 'memo' => 'Rev'],
            ['chart_of_account_id' => $coa4040->id, 'debit' => 0.00, 'credit' => 50.00, 'memo' => 'Legacy extra'],
        ]);
        $this->assertNotNull($legacySale);
        $legacyOrder->update(['order_status' => 'cancelled']);
        $legacyCancel = AccountingService::postOrderCancellation($legacyOrder->fresh(), 'Cancel legacy 4040', $this->admin);
        $legacyCancel->load('lines.account');
        $this->assertEquals(50.00, round((float) $legacyCancel->lines->filter(fn ($l) => $l->account->account_code === '4040')->sum('debit'), 2));

        // 3. Bank reconciliation interest_income still routes to 4040 (Other Income & Bank Interest) unchanged
        $bankCoa = AccountingService::resolveChartOfAccount('1020');
        $bankAccount = BankAccount::create([
            'name' => 'QA Bank ' . Str::random(4),
            'account_name' => 'QA Bank',
            'account_number' => 'ACCT-' . rand(10000, 99999),
            'bank_name' => 'City Bank',
            'chart_of_account_id' => $bankCoa->id,
            'opening_balance' => 1000.00,
            'current_balance' => 1000.00,
            'is_active' => true,
        ]);
        $reconSession = ReconciliationSession::create([
            'session_number' => 'RECON-' . strtoupper(Str::random(8)),
            'type' => 'bank',
            'bank_account_id' => $bankAccount->id,
            'chart_of_account_id' => $bankCoa->id,
            'statement_start_date' => now()->toDateString(),
            'statement_end_date' => now()->toDateString(),
            'opening_balance' => 1000.00,
            'closing_balance' => 1250.00,
            'status' => 'in_progress',
        ]);
        $reconItem = ReconciliationItem::create([
            'reconciliation_session_id' => $reconSession->id,
            'transaction_date' => now()->toDateString(),
            'description' => 'Monthly Bank Interest',
            'amount' => 250.00,
            'direction' => 'debit',
            'match_status' => 'unmatched',
        ]);
        $bankJe = AccountingService::postBankReconciliationAdjustment(
            $bankAccount,
            $reconItem,
            'interest_income',
            250.00,
            now()->toDateString(),
            null,
            'Bank interest income',
            $this->admin->id
        );
        $bankJe->load('lines.account');
        $this->assertEquals(250.00, round((float) $bankJe->lines->filter(fn ($l) => $l->account->account_code === '4040')->sum('credit'), 2));
        $this->assertEquals(250.00, round((float) $bankJe->lines->filter(fn ($l) => $l->account->account_code === '1020')->sum('debit'), 2));
    }
}
