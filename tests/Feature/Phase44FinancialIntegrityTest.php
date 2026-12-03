<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\CourierSettlement;
use App\Models\CourierSettlementItem;
use App\Models\FiscalYear;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RefundAdjustment;
use App\Models\SalesInvoice;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\Courier\CourierManager;
use App\Services\CourierSettlementService;
use App\Services\InventoryCostingService;
use App\Services\PeriodLockGuard;
use App\Services\RefundAdjustmentService;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase44FinancialIntegrityTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $customer;
    private Category $category;
    private Product $costedProduct;
    private BankAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->customer = User::factory()->create([
            'role' => 'customer',
            'status' => 'active',
        ]);

        $this->category = Category::firstOrCreate(
            ['slug' => 'phase44-test-cat'],
            ['name' => 'Phase 4.4 Test Cat', 'is_active' => true]
        );

        $this->costedProduct = Product::create([
            'category_id' => $this->category->id,
            'name' => 'P44 Costed Hardware ' . uniqid(),
            'slug' => 'p44-costed-' . uniqid(),
            'sku' => 'P44-' . strtoupper(Str::random(6)),
            'price' => 1000.00,
            'cost_price' => 400.00,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);

        InventoryCostLayer::create([
            'product_id' => $this->costedProduct->id,
            'unit_cost' => 400.00,
            'initial_quantity' => 50,
            'remaining_quantity' => 50,
            'is_depleted' => false,
        ]);

        foreach ([
            ['1010', 'Cash on Hand', 'asset'],
            ['1020', 'Main Business Bank Account', 'asset'],
            ['1030', 'Digital Wallets & MFS', 'asset'],
            ['1100', 'Accounts Receivable (A/R)', 'asset'],
            ['1120', 'Courier COD Clearing / In-Transit Cash', 'asset'],
            ['1200', 'Merchandise Inventory', 'asset'],
            ['2020', 'Customer Advances & Store Credit', 'liability'],
            ['2030', 'Sales Tax / VAT Payable', 'liability'],
            ['4010', 'Online Sales Revenue', 'revenue'],
            ['4020', 'POS & In-Store Sales Revenue', 'revenue'],
            ['4030', 'Shipping & Delivery Income', 'revenue'],
            ['4090', 'Sales Discounts & Promotions', 'revenue'],
            ['4095', 'Sales Returns & Refunds', 'revenue'],
            ['5010', 'Cost of Goods Sold - Online', 'cogs'],
            ['5020', 'Cost of Goods Sold - POS', 'cogs'],
            ['6040', 'Courier & Logistics Expense', 'expense'],
        ] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                ['account_name' => $name, 'account_type' => $type, 'is_system' => true, 'is_active' => true]
            );
        }

        $bankCoa = ChartOfAccount::where('account_code', '1020')->firstOrFail();
        $this->bankAccount = BankAccount::firstOrCreate(
            ['account_number' => 'P44-BANK-1020'],
            [
                'bank_name' => 'Phase 4.4 Bank',
                'account_name' => 'Main Operating Account',
                'chart_of_account_id' => $bankCoa->id,
                'opening_balance' => 0,
                'current_balance' => 0,
                'is_active' => true,
            ]
        );
    }

    public function test_cf01_costing_halts_uncosted_sales_across_channels_and_allows_documented_zero_cost(): void
    {
        $uncosted = Product::create([
            'category_id' => $this->category->id,
            'name' => 'CF01 Uncosted SKU ' . uniqid(),
            'slug' => 'cf01-uncosted-' . uniqid(),
            'sku' => 'CF01U-' . strtoupper(Str::random(6)),
            'price' => 500.00,
            'cost_price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        // 1. Storefront checkout halts on uncosted product and rolls back order/stock/invoice completely
        Sanctum::actingAs($this->customer, ['customer:access']);
        $ordersBefore = Order::count();
        $invoicesBefore = SalesInvoice::count();

        $storeRes = $this->postJson('/api/orders', [
            'customer_name' => 'CF01 Storefront Buyer',
            'customer_email' => $this->customer->email,
            'customer_phone' => '01712345678',
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'address_line1' => 'House 10',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [['product_id' => $uncosted->id, 'quantity' => 2]],
        ]);
        $storeRes->assertStatus(422);
        $this->assertStringContainsString('with no valid FIFO cost layer or documented cost price', (string) $storeRes->json('message'));
        $this->assertSame($ordersBefore, Order::count());
        $this->assertSame($invoicesBefore, SalesInvoice::count());
        $this->assertSame(10, (int) $uncosted->fresh()->stock_quantity);

        // 2. Admin order creation halts on uncosted product (500/422 transaction rollback)
        Sanctum::actingAs($this->admin, ['admin:access']);
        try {
            $adminRes = $this->postJson('/api/admin/orders', [
                'customer_name' => 'CF01 Admin Buyer',
                'customer_email' => 'cf01.admin@example.com',
                'customer_phone' => '01712345679',
                'order_status' => 'delivered',
                'payment_method' => 'cash',
                'payment_status' => 'paid',
                'shipping_address' => [
                    'address_line1' => 'House 11',
                    'city' => 'Dhaka',
                    'country' => 'Bangladesh',
                ],
                'items' => [['product_id' => $uncosted->id, 'quantity' => 1]],
            ]);
            $this->assertGreaterThanOrEqual(400, $adminRes->getStatusCode());
        } catch (\Throwable $e) {
            $this->assertStringContainsString('with no valid FIFO cost layer', $e->getMessage());
        }
        $this->assertSame($ordersBefore, Order::count());
        $this->assertSame(10, (int) $uncosted->fresh()->stock_quantity);

        // 3. POS checkout halts on uncosted product and rolls back
        $register = PosRegister::create([
            'name' => 'P44 Register',
            'code' => 'REG-P44-' . strtoupper(Str::random(5)),
            'status' => 'open',
        ]);
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->admin->id,
            'opening_balance' => 100.00,
            'expected_cash_balance' => 100.00,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'payment_method' => 'cash',
            'cash_received' => 500.00,
            'items' => [['product_id' => $uncosted->id, 'quantity' => 1]],
        ]);
        $posRes->assertStatus(422);
        $this->assertSame($ordersBefore, Order::count());
        $this->assertSame(10, (int) $uncosted->fresh()->stock_quantity);

        // 4. Insufficient FIFO layer + null cost_price rolls back partial layer depletion
        InventoryCostLayer::create([
            'product_id' => $uncosted->id,
            'unit_cost' => 100.00,
            'initial_quantity' => 1,
            'remaining_quantity' => 1,
            'is_depleted' => false,
        ]);
        Sanctum::actingAs($this->customer, ['customer:access']);
        $partialFailRes = $this->postJson('/api/orders', [
            'customer_name' => 'CF01 Partial Buyer',
            'customer_email' => $this->customer->email,
            'customer_phone' => '01712345680',
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'address_line1' => 'House 12',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [['product_id' => $uncosted->id, 'quantity' => 2]],
        ]);
        $partialFailRes->assertStatus(422);
        $this->assertSame(1, (int) InventoryCostLayer::where('product_id', $uncosted->id)->value('remaining_quantity'));
        $this->assertSame(10, (int) $uncosted->fresh()->stock_quantity);

        // 5. Explicit delivery status transition on uncosted order halts & rolls back order_status cleanly
        $pendingUncosted = Order::create([
            'order_number' => 'ORD-CF01-DEL-' . strtoupper(Str::random(6)),
            'user_id' => $this->customer->id,
            'customer_name' => 'CF01 Delivery Check',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 500,
            'total_amount' => 500,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'shipped',
        ]);
        OrderItem::create([
            'order_id' => $pendingUncosted->id,
            'product_id' => $uncosted->id,
            'product_name' => $uncosted->name,
            'quantity' => 2,
            'unit_price' => 250,
            'total_price' => 500,
        ]);

        Sanctum::actingAs($this->admin, ['admin:access']);
        $delRes = $this->patchJson("/api/admin/orders/{$pendingUncosted->id}/status", [
            'order_status' => 'delivered',
        ]);
        $delRes->assertStatus(422);
        $this->assertSame('shipped', $pendingUncosted->fresh()->order_status);
        $this->assertSame(10, (int) $uncosted->fresh()->stock_quantity);

        // 6. Documented zero-cost promo item (cost_price = 0.00) succeeds across storefront + POS
        $promoFree = Product::create([
            'category_id' => $this->category->id,
            'name' => 'CF01 Documented Zero Cost Promo ' . uniqid(),
            'slug' => 'cf01-promo-' . uniqid(),
            'sku' => 'CF01Z-' . strtoupper(Str::random(6)),
            'price' => 100.00,
            'cost_price' => 0.00,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        Sanctum::actingAs($this->customer, ['customer:access']);
        $promoRes = $this->postJson('/api/orders', [
            'customer_name' => 'CF01 Zero Cost Buyer',
            'customer_email' => $this->customer->email,
            'customer_phone' => '01712345681',
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'address_line1' => 'House 13',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [['product_id' => $promoFree->id, 'quantity' => 1]],
        ]);
        $promoRes->assertStatus(201);
        $this->assertSame(9, (int) $promoFree->fresh()->stock_quantity);
    }

    public function test_cf03_admin_report_controller_endpoints_use_authoritative_schema(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);

        $delivered = Order::create([
            'order_number' => 'ORD-RPT-DEL-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'Report Delivered',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1000,
            'payment_status' => 'paid',
            'order_status' => 'delivered',
            'carrier' => 'Steadfast Courier',
        ]);
        OrderItem::create([
            'order_id' => $delivered->id,
            'product_id' => $this->costedProduct->id,
            'product_name' => $this->costedProduct->name,
            'quantity' => 1,
            'unit_price' => 1000,
            'total_price' => 1000,
            'net_total' => 1000,
            'cogs_total' => 400,
        ]);

        $posOrder = Order::create([
            'order_number' => 'ORD-RPT-POS-' . strtoupper(Str::random(6)),
            'order_source' => 'pos',
            'customer_name' => 'Report POS',
            'customer_email' => 'pos.rpt@example.com',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 500,
            'total_amount' => 500,
            'payment_status' => 'paid',
            'order_status' => 'delivered',
        ]);
        OrderItem::create([
            'order_id' => $posOrder->id,
            'product_id' => $this->costedProduct->id,
            'product_name' => $this->costedProduct->name,
            'quantity' => 1,
            'unit_price' => 500,
            'total_price' => 500,
            'net_total' => 500,
            'cogs_total' => 400,
        ]);

        $cancelled = Order::create([
            'order_number' => 'ORD-RPT-CNC-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'customer_name' => 'Report Cancelled',
            'customer_email' => 'cnc.rpt@example.com',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 9999,
            'total_amount' => 9999,
            'payment_status' => 'pending',
            'order_status' => 'cancelled',
        ]);
        OrderItem::create([
            'order_id' => $cancelled->id,
            'product_id' => $this->costedProduct->id,
            'product_name' => $this->costedProduct->name,
            'quantity' => 5,
            'unit_price' => 1999.80,
            'total_price' => 9999,
            'net_total' => 9999,
        ]);

        $today = now()->toDateString();
        foreach (['orders', 'acquisition', 'products', 'categories', 'geography', 'couriers', 'returns', 'inventory', 'delivery', 'profit'] as $type) {
            $res = $this->getJson("/api/admin/reports/{$type}?start_date={$today}&end_date={$today}");
            $res->assertStatus(200);
        }

        $acq = $this->getJson("/api/admin/reports/acquisition?start_date={$today}&end_date={$today}")->assertOk();
        $posRow = collect($acq->json('rows'))->firstWhere('channel', 'Point of Sale (POS Terminal)');
        $this->assertGreaterThanOrEqual(1, (int) ($posRow['orders_count'] ?? 0));
        $this->assertGreaterThanOrEqual(500.00, (float) ($posRow['revenue'] ?? 0));

        $inv = $this->getJson('/api/admin/reports/inventory')->assertOk();
        $invSummary = collect($inv->json('summary'))->pluck('value', 'label');
        $totalUnitsReported = (int) str_replace(',', '', (string) ($invSummary['Total Units on Hand'] ?? '0'));
        $this->assertGreaterThanOrEqual(50, $totalUnitsReported);

        $detailed = $this->getJson("/api/admin/reports/acquisition/detailed?start_date={$today}&end_date={$today}&order_status=delivered");
        $detailed->assertStatus(200);
        $this->assertGreaterThanOrEqual(1500.00, (float) $detailed->json('summary_kpis.total_revenue'));

        $prodRpt = $this->getJson("/api/admin/reports/products?start_date={$today}&end_date={$today}")->assertOk();
        $skuRow = collect($prodRpt->json('rows'))->firstWhere('sku', $this->costedProduct->sku);
        $this->assertNotNull($skuRow);
        $this->assertLessThan(9999.00, (float) $skuRow['gross_revenue'], 'Cancelled order must be excluded from product revenue.');
    }

    public function test_cf04_courier_settlement_reconcile_syncs_payments_and_prevents_duplicates(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $invoiceService = app(SalesInvoiceService::class);

        // 1. Direct reconcile WITHOUT prior webhook: full payment sync
        $codOrder = Order::create([
            'order_number' => 'ORD-CSET-FULL-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'COD Full Reconcile',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1000,
            'cogs_amount' => 400,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        $invoiceService->issueForOrder($codOrder, $this->admin->id);
        AccountingService::postOrderSale($codOrder);

        $shipment = Shipment::create([
            'order_id' => $codOrder->id,
            'provider' => 'steadfast',
            'consignment_id' => 'STF-' . strtoupper(Str::random(8)),
            'tracking_code' => 'TRK-' . strtoupper(Str::random(8)),
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000001',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 1000,
            'status' => 'delivered',
            'settlement_status' => 'unsettled',
        ]);

        $settlement = CourierSettlement::create([
            'settlement_number' => 'SET-STF-2026-' . random_int(100000, 999999),
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'total_cod_collected' => 1000.00,
            'delivery_fees' => 60.00,
            'expected_payout' => 940.00,
            'actual_payout' => 940.00,
            'variance' => 0.00,
            'status' => 'pending',
        ]);
        CourierSettlementItem::create([
            'courier_settlement_id' => $settlement->id,
            'shipment_id' => $shipment->id,
            'order_id' => $codOrder->id,
            'consignment_id' => $shipment->consignment_id,
            'cod_collected' => 1000.00,
            'delivery_fee' => 60.00,
            'net_payout' => 940.00,
            'status' => 'matched',
        ]);

        $recRes = $this->postJson("/api/admin/accounting/settlements/{$settlement->id}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 940.00,
        ]);
        $recRes->assertStatus(200);

        $codOrder->refresh();
        $this->assertSame('paid', $codOrder->payment_status);
        $this->assertSame(0.00, (float) $codOrder->outstanding_balance);
        $this->assertSame(1000.00, (float) $codOrder->amount_collected_courier);
        $this->assertSame(940.00, (float) $codOrder->amount_remitted_merchant);
        $this->assertSame('paid', SalesInvoice::where('order_id', $codOrder->id)->value('payment_status_snapshot'));
        $this->assertSame(1, OrderPayment::where('order_id', $codOrder->id)->where('status', 'completed')->count());

        // Duplicate reconcile is blocked
        $this->postJson("/api/admin/accounting/settlements/{$settlement->id}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 940.00,
        ])->assertStatus(422);

        // 2. Partial COD collection reconciliation marks partially_paid and keeps remaining balance open
        $partialOrder = Order::create([
            'order_number' => 'ORD-CSET-PART-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'COD Partial Reconcile',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1000,
            'cogs_amount' => 400,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        $invoiceService->issueForOrder($partialOrder, $this->admin->id);
        AccountingService::postOrderSale($partialOrder);

        $partShipment = Shipment::create([
            'order_id' => $partialOrder->id,
            'provider' => 'pathao',
            'consignment_id' => 'PTH-' . strtoupper(Str::random(8)),
            'tracking_code' => 'TRKP-' . strtoupper(Str::random(8)),
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000002',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 1000,
            'status' => 'delivered',
            'settlement_status' => 'unsettled',
        ]);

        app(CourierSettlementService::class)->processSettlement([
            'courier' => 'pathao',
            'settlement_date' => now()->toDateString(),
            'reference_number' => 'SET-PTH-P44-' . strtoupper(Str::random(6)),
            'items' => [[
                'consignment_id' => $partShipment->consignment_id,
                'cod_amount' => 400.00,
                'courier_charge' => 50.00,
                'net_remitted' => 350.00,
            ]],
        ], $this->admin);

        $partialOrder->refresh();
        $this->assertSame('partially_paid', $partialOrder->payment_status);
        $this->assertSame(600.00, (float) $partialOrder->outstanding_balance);
        $this->assertSame('partially_paid', SalesInvoice::where('order_id', $partialOrder->id)->value('payment_status_snapshot'));

        // 3. Delivered webhook first, settlement reconcile second: NO duplicate OrderPayment created
        $webhookOrder = Order::create([
            'order_number' => 'ORD-CSET-WH-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'COD Webhook First',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 800,
            'total_amount' => 800,
            'cogs_amount' => 300,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'shipped',
        ]);
        $invoiceService->issueForOrder($webhookOrder, $this->admin->id);
        $whShipment = Shipment::create([
            'order_id' => $webhookOrder->id,
            'provider' => 'steadfast',
            'consignment_id' => 'STFWH-' . strtoupper(Str::random(8)),
            'tracking_code' => 'TRKWH-' . strtoupper(Str::random(8)),
            'recipient_name' => $this->customer->name,
            'recipient_phone' => '01700000003',
            'recipient_address' => 'Dhaka',
            'cod_amount' => 800,
            'status' => 'in_transit',
            'settlement_status' => 'unsettled',
        ]);
        app(CourierManager::class)->applyDeliveredCodCollection($webhookOrder, $whShipment, 800.00);
        AccountingService::postOrderSale($webhookOrder->fresh());

        $whSet = CourierSettlement::create([
            'settlement_number' => 'SET-WH-2026-' . random_int(100000, 999999),
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'total_cod_collected' => 800.00,
            'delivery_fees' => 60.00,
            'expected_payout' => 740.00,
            'actual_payout' => 740.00,
            'variance' => 0.00,
            'status' => 'pending',
        ]);
        CourierSettlementItem::create([
            'courier_settlement_id' => $whSet->id,
            'shipment_id' => $whShipment->id,
            'order_id' => $webhookOrder->id,
            'consignment_id' => $whShipment->consignment_id,
            'cod_collected' => 800.00,
            'delivery_fee' => 60.00,
            'net_payout' => 740.00,
            'status' => 'matched',
        ]);

        $this->postJson("/api/admin/accounting/settlements/{$whSet->id}/reconcile", [
            'bank_account_id' => $this->bankAccount->id,
            'actual_payout' => 740.00,
        ])->assertStatus(200);

        $this->assertSame(1, OrderPayment::where('order_id', $webhookOrder->id)->where('status', 'completed')->count());
        $this->assertSame('paid', $webhookOrder->fresh()->payment_status);
    }

    public function test_cf05_cross_screen_financial_kpis_are_consistent(): void
    {
        Sanctum::actingAs($this->admin, ['admin:access']);
        $invoiceService = app(SalesInvoiceService::class);
        $adjService = app(RefundAdjustmentService::class);

        // Delivered COD order -> 1120 debit of 1000.00
        $codDelivered = Order::create([
            'order_number' => 'ORD-KPI-COD-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'KPI COD',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1000,
            'cogs_amount' => 400,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        $invoiceService->issueForOrder($codDelivered, $this->admin->id);
        AccountingService::postOrderSale($codDelivered);

        // Partial refund / receivable waiver on delivered order (stays delivered, not 'refunded')
        $waiver = $adjService->createDraft($codDelivered, [
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 150.00,
            'reason' => 'KPI test partial waiver',
        ], $this->admin);
        $adjService->issue($waiver, $this->admin);

        // Cancelled order must be excluded from Sales Ledger KPI summary & Finance Summary
        $cancelled = Order::create([
            'order_number' => 'ORD-KPI-CNC-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'KPI Cancelled',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 7777,
            'total_amount' => 7777,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'order_status' => 'cancelled',
        ]);

        // 1. Accounting Overview includes 1100 + 1120 in accounts_receivable
        $codCoaId = ChartOfAccount::where('account_code', '1120')->value('id');
        $raw1120 = (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.status', 'posted')
            ->where('l.chart_of_account_id', $codCoaId)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as bal')
            ->value('bal');

        $today = now()->toDateString();
        $ov = $this->getJson("/api/admin/accounting/overview?period=custom&date_from={$today}&date_to={$today}")->assertOk();
        $kpis = $ov->json('kpis');
        $this->assertEquals(
            round((float) $kpis['accounts_receivable_direct'] + (float) $kpis['courier_cod_clearing'], 2),
            round((float) $kpis['accounts_receivable'], 2)
        );
        $this->assertEquals(round(max(0.0, $raw1120), 2), round((float) $kpis['courier_cod_clearing'], 2));

        // 2. Finance summary includes partial non_cash waiver (150) without cancelled 7777
        $fin = $this->getJson("/api/admin/finance/summary?period=custom&date_from={$today}&date_to={$today}")->assertOk();
        $this->assertGreaterThanOrEqual(150.00, (float) $fin->json('metrics.refunds'));

        // 3. AdminSales index KPI summary excludes cancelled order 7777
        $sales = $this->getJson("/api/admin/sales?date_from={$today}&date_to={$today}&search={$cancelled->order_number}")->assertOk();
        $this->assertSame(0.0, (float) $sales->json('summary.total_sales'));
    }

    public function test_cf06_and_cf07_customer_cancellation_pos_replenish_and_observer_fail_closed(): void
    {
        // Give customer store credit
        StoreCreditService::credit($this->customer, 200.00, 'P44 credit', 'credit', 'ManualGrant', null, $this->admin);
        $productBefore = (int) $this->costedProduct->fresh()->stock_quantity;

        Sanctum::actingAs($this->customer, ['customer:access']);
        $checkoutRes = $this->postJson('/api/orders', [
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01799887766',
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'use_store_credit' => true,
            'store_credit_amount' => 200.00,
            'shipping_address' => [
                'address_line1' => 'Road 1',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [['product_id' => $this->costedProduct->id, 'quantity' => 2]],
        ])->assertStatus(201);

        $orderNum = $checkoutRes->json('order.order_number');
        $order = Order::where('order_number', $orderNum)->firstOrFail();
        $this->assertSame($productBefore - 2, (int) $this->costedProduct->fresh()->stock_quantity);
        $this->assertSame(0.00, StoreCreditService::getBalance($this->customer));

        // Open draft RefundAdjustment blocks cancellation
        $draftAdj = app(RefundAdjustmentService::class)->createDraft($order, [
            'category' => 'receivable_adjustment',
            'settlement_channel' => 'receivable_credit',
            'adjustment_amount' => 50.00,
            'reason' => 'Open draft',
        ], $this->admin);

        Sanctum::actingAs($this->customer, ['customer:access']);
        $this->postJson("/api/orders/{$orderNum}/cancel")->assertStatus(422);

        app(RefundAdjustmentService::class)->cancelDraft($draftAdj, 'Cancel draft before order cancel', $this->admin);

        // Customer cancellation succeeds with OrderRestock InventoryMovement + StoreCredit + Invoice + AuditLog
        $this->postJson("/api/orders/{$orderNum}/cancel")->assertStatus(200);
        $this->assertSame($productBefore, (int) $this->costedProduct->fresh()->stock_quantity);
        $this->assertSame(200.00, StoreCreditService::getBalance($this->customer));
        $this->assertSame('cancelled', SalesInvoice::where('order_id', $order->id)->value('status'));
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderRestock')->where('reference_id', (string) $order->id)->count());
        $this->assertTrue(AuditLog::where('action', 'order.cancelled_by_customer')->where('entity_id', $order->id)->exists());

        // Repeat customer cancellation is rejected cleanly without double-restocking
        $this->postJson("/api/orders/{$orderNum}/cancel")->assertStatus(422);
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderRestock')->where('reference_id', (string) $order->id)->count());

        // CF-07: POS auto-replenishment records documented PosAutoReplenish InventoryMovement + FIFO layer
        $variantProduct = Product::create([
            'category_id' => $this->category->id,
            'name' => 'CF07 Variant Parent ' . uniqid(),
            'slug' => 'cf07-var-' . uniqid(),
            'sku' => 'CF07P-' . strtoupper(Str::random(6)),
            'price' => 300.00,
            'cost_price' => 120.00,
            'stock_quantity' => 1,
            'is_active' => true,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $variantProduct->id,
            'name' => 'Low Stock Blue',
            'sku' => $variantProduct->sku . '-BLU',
            'price' => 300.00,
            'cost_price' => 120.00,
            'stock_quantity' => 1,
            'is_active' => true,
        ]);

        $register = PosRegister::create([
            'name' => 'CF07 Register',
            'code' => 'REG-CF07-' . strtoupper(Str::random(5)),
            'status' => 'open',
        ]);
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->admin->id,
            'opening_balance' => 0,
            'expected_cash_balance' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        Sanctum::actingAs($this->admin, ['admin:access']);
        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'payment_method' => 'cash',
            'cash_received' => 900.00,
            'items' => [['product_id' => $variantProduct->id, 'variant_id' => $variant->id, 'quantity' => 3]],
        ]);
        $posRes->assertStatus(201);
        $posOrderNum = $posRes->json('order.order_number');
        $posOrder = Order::where('order_number', $posOrderNum)->firstOrFail();

        // Expected math: initial 1, replenished to (3+10)=13 (+12 delta), then 3 sold -> remaining 10
        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(10, (int) $variantProduct->fresh()->stock_quantity);
        $this->assertSame(12, (int) InventoryMovement::where('reference_type', 'PosAutoReplenish')->where('reference_id', $posOrderNum)->value('quantity'));
        $this->assertSame(-3, (int) InventoryMovement::where('reference_type', 'Order')->where('reference_id', $posOrderNum)->where('movement_type', 'pos_sale')->value('quantity'));
        $this->assertEquals(360.00, (float) $posOrder->cogs_amount);

        // Delivered POS order blocks direct cancellation ('F-02' safeguard) and refunds cleanly with restock
        $this->patchJson("/api/admin/orders/{$posOrder->id}/status", ['order_status' => 'cancelled'])->assertStatus(422);
        $this->postJson("/api/admin/orders/{$posOrder->id}/refund", [
            'amount' => 900.00,
            'refund_method' => 'cash',
            'reason' => 'POS customer return restock',
            'restock' => true,
        ])->assertStatus(200);
        $this->assertSame(13, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderRestock')->where('reference_id', (string) $posOrder->id)->count());

        // Pending tele-sales POS order with PosAutoReplenish cancels cleanly & restores stock via OrderRestock
        $pendingPosRes = $this->postJson('/api/admin/pos/checkout', [
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
            'items' => [['product_id' => $variantProduct->id, 'variant_id' => $variant->id, 'quantity' => 15]],
        ]);
        $pendingPosRes->assertStatus(201);
        $pendingPosOrder = Order::where('order_number', $pendingPosRes->json('order.order_number'))->firstOrFail();
        // Replenished from 13 to (15+10)=25 (+12 delta), then 15 sold -> remaining 10
        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
        $this->patchJson("/api/admin/orders/{$pendingPosOrder->id}/status", ['order_status' => 'cancelled'])->assertStatus(200);
        $this->assertSame(25, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::where('reference_type', 'OrderRestock')->where('reference_id', (string) $pendingPosOrder->id)->count());

        // CF-06/CF-07: Closed AccountingPeriod halts Observer delivery/payment accounting & customer cancel cleanly
        $today = now()->toDateString();
        $period = AccountingPeriod::where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->first();
        if (!$period) {
            $fy = FiscalYear::create([
                'name' => 'FY Lock P44 ' . uniqid(),
                'start_date' => now()->startOfYear()->toDateString(),
                'end_date' => now()->endOfYear()->toDateString(),
                'is_closed' => false,
            ]);
            $period = AccountingPeriod::create([
                'fiscal_year_id' => $fy->id,
                'period_number' => 98,
                'period_name' => 'Locked P44 Month',
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->endOfMonth()->toDateString(),
                'status' => 'open',
            ]);
        }
        PeriodLockGuard::closePeriod($period, $this->admin->id);

        $lockedOrder = Order::create([
            'order_number' => 'ORD-LOCK-DEL-' . strtoupper(Str::random(6)),
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => 'Locked Period Customer',
            'customer_email' => $this->customer->email,
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 1000,
            'total_amount' => 1000,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'shipped',
        ]);
        OrderItem::create([
            'order_id' => $lockedOrder->id,
            'product_id' => $this->costedProduct->id,
            'product_name' => $this->costedProduct->name,
            'quantity' => 1,
            'unit_price' => 1000,
            'total_price' => 1000,
        ]);

        $this->patchJson("/api/admin/orders/{$lockedOrder->id}/status", [
            'order_status' => 'delivered',
        ])->assertStatus(422);
        $this->assertSame('shipped', $lockedOrder->fresh()->order_status);
        $this->assertSame(0, JournalEntry::where('reference_type', 'Order')->where('reference_id', $lockedOrder->id)->count());

        // OrderPaymentObserver must propagate GL failure rather than swallowing it
        $threwOnPaymentObserver = false;
        try {
            DB::transaction(fn() => $lockedOrder->recordPayment(200.00, 'cash_on_delivery', 'partial_payment'));
        } catch (\Throwable $e) {
            $threwOnPaymentObserver = true;
        }
        $this->assertTrue($threwOnPaymentObserver, 'OrderPaymentObserver must not swallow GL failures inside transaction.');
        $this->assertSame(0, OrderPayment::where('order_id', $lockedOrder->id)->count());
    }

    public function test_cf04_and_cf06_parallel_workers_preserve_settlement_and_cancellation_atomicity(): void
    {
        $this->assertIsolatedTestDatabase();

        $cfg = config('database.connections.' . config('database.default'));
        $targetDb = (string) ($cfg['database'] ?? '');
        if ($targetDb === '' || $targetDb === 'ecommerce' || !str_contains(strtolower($targetDb), 'test')) {
            $this->fail("ABORTED: Refusing concurrency check on non-test DB '{$targetDb}'.");
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $targetDb);
        $pdo = new \PDO($dsn, $cfg['username'], $cfg['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->assertSame($targetDb, (string) $pdo->query('SELECT DATABASE()')->fetchColumn());

        $basePath = base_path();
        $phpBinary = PHP_BINARY;

        // Seed isolated non-transaction settlement + order + shipment records for multi-process contention
        $tag = strtoupper(Str::random(8));
        $bankCoaId = ChartOfAccount::where('account_code', '1020')->value('id');
        $pdo->prepare("INSERT INTO bank_accounts (bank_name, account_name, account_number, chart_of_account_id, opening_balance, current_balance, is_active, created_at, updated_at) VALUES ('RaceBank', 'RaceAcct', ?, ?, 0, 0, 1, NOW(), NOW())")
            ->execute(["RACE-{$tag}", $bankCoaId]);
        $bankId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO orders (order_number, order_source, origin_type, customer_name, customer_email, shipping_address, subtotal, total_amount, cogs_amount, payment_method, payment_status, order_status, created_at, updated_at) VALUES (?, 'online', 'web', 'Race COD', 'racecod@example.com', ?, 500, 500, 200, 'cash_on_delivery', 'pending', 'delivered', NOW(), NOW())")
            ->execute(["ORD-RCSET-{$tag}", json_encode(['city' => 'Dhaka'])]);
        $orderId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO sales_invoices (invoice_number, order_id, status, order_number_snapshot, order_source, customer_name, subtotal, total_amount, currency, payment_status_snapshot, payment_method, issued_at, created_at, updated_at) VALUES (?, ?, 'issued', ?, 'online', 'Race COD', 500, 500, 'BDT', 'pending', 'cash_on_delivery', NOW(), NOW(), NOW())")
            ->execute(["INV-RCSET-{$tag}", $orderId, "ORD-RCSET-{$tag}"]);

        $pdo->prepare("INSERT INTO shipments (order_id, provider, consignment_id, tracking_code, recipient_name, recipient_phone, recipient_address, cod_amount, status, settlement_status, created_at, updated_at) VALUES (?, 'steadfast', ?, ?, 'Race COD', '01700000009', 'Dhaka', 500, 'delivered', 'unsettled', NOW(), NOW())")
            ->execute([$orderId, "STFRC-{$tag}", "TRKRC-{$tag}"]);
        $shipmentId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO courier_settlements (settlement_number, provider, settlement_date, total_cod_collected, delivery_fees, expected_payout, actual_payout, variance, status, created_at, updated_at) VALUES (?, 'steadfast', CURDATE(), 500, 50, 450, 450, 0, 'pending', NOW(), NOW())")
            ->execute(["SET-RC-{$tag}"]);
        $settlementId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO courier_settlement_items (courier_settlement_id, shipment_id, order_id, consignment_id, cod_collected, delivery_fee, net_payout, status, created_at, updated_at) VALUES (?, ?, ?, ?, 500, 50, 450, 'matched', NOW(), NOW())")
            ->execute([$settlementId, $shipmentId, $orderId, "STFRC-{$tag}"]);

        $userId = (int) $pdo->query("SELECT id FROM users WHERE role = 'super_admin' LIMIT 1")->fetchColumn();
        $jeId = null;

        try {
            $workerScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \\Illuminate\\Support\\Facades\\DB::statement('SET SESSION innodb_lock_wait_timeout = 10'); \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\AdminCourierSettlementController::class); \$req = \\Illuminate\\Http\\Request::create('/api/admin/accounting/settlements/%d/reconcile', 'POST', ['bank_account_id' => %d, 'actual_payout' => 450.00]); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->reconcile(\$req, %d); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $userId,
                $settlementId,
                $bankId,
                $settlementId
            );
            $encoded = base64_encode($workerScript);

            $childEnv = ['DB_DATABASE' => $targetDb, 'APP_ENV' => 'testing'];
            foreach ($_SERVER as $k => $v) {
                if (is_string($k) && is_scalar($v) && !isset($childEnv[$k])) {
                    $childEnv[$k] = (string) $v;
                }
            }

            $procs = [];
            $pipes = [];
            $cmd = [$phpBinary, '-r', "eval(base64_decode('{$encoded}'));"];
            for ($w = 0; $w < 2; $w++) {
                $procs[$w] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$w], $basePath, $childEnv);
            }

            $statuses = [];
            for ($w = 0; $w < 2; $w++) {
                $out = stream_get_contents($pipes[$w][1]);
                fclose($pipes[$w][1]);
                fclose($pipes[$w][2]);
                proc_close($procs[$w]);
                $statuses[] = (int) trim($out);
            }

            sort($statuses);
            $this->assertSame([200, 422], $statuses, 'One concurrent reconcile wins (200) and the second fails closed (422).');

            $paymentCount = (int) $pdo->query("SELECT COUNT(*) FROM order_payments WHERE order_id = {$orderId} AND status = 'completed'")->fetchColumn();
            $this->assertSame(1, $paymentCount, 'Concurrent settle race must create exactly 1 OrderPayment.');

            $payStatus = (string) $pdo->query("SELECT payment_status FROM orders WHERE id = {$orderId}")->fetchColumn();
            $invPayStatus = (string) $pdo->query("SELECT payment_status_snapshot FROM sales_invoices WHERE order_id = {$orderId}")->fetchColumn();
            $this->assertSame('paid', $payStatus);
            $this->assertSame('paid', $invPayStatus);

            $jeId = $pdo->query("SELECT journal_entry_id FROM courier_settlements WHERE id = {$settlementId}")->fetchColumn();
            $this->assertNotEmpty($jeId);

            // Also race two parallel customer cancel calls on the same pending order
            $cancelTag = strtoupper(Str::random(6));
            $custId = (int) $pdo->query("SELECT id FROM users WHERE role = 'customer' LIMIT 1")->fetchColumn();
            $prodRow = $pdo->query("SELECT id, name, sku, stock_quantity FROM products WHERE cost_price IS NOT NULL LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
            $prodId = (int) $prodRow['id'];
            $origStock = (int) $prodRow['stock_quantity'];

            $pdo->prepare("INSERT INTO orders (user_id, order_number, order_source, origin_type, customer_name, customer_email, shipping_address, subtotal, total_amount, payment_method, payment_status, order_status, created_at, updated_at) VALUES (?, ?, 'online', 'web', 'Race Cancel', 'racec@example.com', ?, 100, 100, 'cash_on_delivery', 'pending', 'pending', NOW(), NOW())")
                ->execute([$custId, "ORD-RCCNC-{$cancelTag}", json_encode(['city' => 'Dhaka'])]);
            $cancelOrderId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, product_sku, unit_price, quantity, total_price, created_at, updated_at) VALUES (?, ?, ?, ?, 100, 2, 200, NOW(), NOW())")
                ->execute([$cancelOrderId, $prodId, $prodRow['name'], $prodRow['sku']]);
            $pdo->prepare("INSERT INTO sales_invoices (invoice_number, order_id, status, order_number_snapshot, order_source, customer_name, subtotal, total_amount, currency, payment_status_snapshot, payment_method, issued_at, created_at, updated_at) VALUES (?, ?, 'issued', ?, 'online', 'Race Cancel', 100, 100, 'BDT', 'pending', 'cash_on_delivery', NOW(), NOW(), NOW())")
                ->execute(["INV-RCCNC-{$cancelTag}", $cancelOrderId, "ORD-RCCNC-{$cancelTag}"]);

            $cScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); if (\$dbName === 'ecommerce' || \$dbName !== %s) { exit(2); } \$user = \\App\\Models\\User::findOrFail(%d); app('auth')->guard()->setUser(\$user); \$ctrl = app(\\App\\Http\\Controllers\\Api\\OrderController::class); \$req = \\Illuminate\\Http\\Request::create('/api/orders/ORD-RCCNC-%s/cancel', 'POST'); \$req->setUserResolver(fn() => \$user); \$res = \$ctrl->cancel(\$req, 'ORD-RCCNC-%s'); echo \$res->getStatusCode();",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                $custId,
                $cancelTag,
                $cancelTag
            );
            $cEncoded = base64_encode($cScript);
            $cProcs = [];
            $cPipes = [];
            $cCmd = [$phpBinary, '-r', "eval(base64_decode('{$cEncoded}'));"];
            for ($w = 0; $w < 2; $w++) {
                $cProcs[$w] = proc_open($cCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cPipes[$w], $basePath, $childEnv);
            }
            $cStatuses = [];
            for ($w = 0; $w < 2; $w++) {
                $cOut = stream_get_contents($cPipes[$w][1]);
                fclose($cPipes[$w][1]);
                fclose($cPipes[$w][2]);
                proc_close($cProcs[$w]);
                $cStatuses[] = (int) trim($cOut);
            }
            sort($cStatuses);
            $this->assertSame([200, 422], $cStatuses, 'One concurrent customer cancel wins (200) and the second fails closed (422).');
            $restockMovs = (int) $pdo->query("SELECT COUNT(*) FROM inventory_movements WHERE reference_type = 'OrderRestock' AND reference_id = '{$cancelOrderId}'")->fetchColumn();
            $this->assertSame(1, $restockMovs, 'Concurrent customer cancel must record exactly 1 OrderRestock movement.');
            $this->assertSame($origStock + 2, (int) $pdo->query("SELECT stock_quantity FROM products WHERE id = {$prodId}")->fetchColumn());
        } finally {
            if (isset($cancelOrderId) && $cancelOrderId > 0) {
                $pdo->exec("DELETE FROM inventory_movements WHERE reference_type = 'OrderRestock' AND reference_id = '{$cancelOrderId}'");
                $pdo->exec("DELETE FROM inventory_cost_layers WHERE product_id = {$prodId} ORDER BY id DESC LIMIT 1");
                $pdo->exec("UPDATE products SET stock_quantity = {$origStock} WHERE id = {$prodId}");
                $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'Order' AND entity_id = {$cancelOrderId}");
                $pdo->exec("DELETE FROM order_timeline_events WHERE order_id = {$cancelOrderId}");
                $pdo->exec("DELETE FROM sales_invoices WHERE order_id = {$cancelOrderId}");
                $pdo->exec("DELETE FROM order_items WHERE order_id = {$cancelOrderId}");
                $pdo->exec("DELETE FROM orders WHERE id = {$cancelOrderId}");
            }
            // Clean up isolated concurrency fixtures on ecommerce_test
            if ($jeId) {
                $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id = " . (int) $jeId);
                $pdo->exec("DELETE FROM journal_entries WHERE id = " . (int) $jeId);
            }
            $pdo->exec("DELETE FROM audit_logs WHERE entity_type = 'CourierSettlement' AND entity_id = {$settlementId}");
            $pdo->exec("DELETE FROM courier_settlement_items WHERE courier_settlement_id = {$settlementId}");
            $pdo->exec("DELETE FROM courier_settlements WHERE id = {$settlementId}");
            $pdo->exec("DELETE FROM order_payments WHERE order_id = {$orderId}");
            $pdo->exec("DELETE FROM shipments WHERE id = {$shipmentId}");
            $pdo->exec("DELETE FROM sales_invoices WHERE order_id = {$orderId}");
            $pdo->exec("DELETE FROM orders WHERE id = {$orderId}");
            $pdo->exec("DELETE FROM bank_accounts WHERE id = {$bankId}");
        }
    }
}
