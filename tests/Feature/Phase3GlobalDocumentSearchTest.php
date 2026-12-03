<?php

namespace Tests\Feature;

use App\Models\CourierSettlement;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\Shipment;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase3GlobalDocumentSearchTest extends TestCase
{
    use DatabaseTransactions;

    protected User $superAdmin;
    protected User $warehouseStaff;
    protected User $accountingStaff;
    protected User $inactiveStaff;
    protected User $customer;
    protected string $marker;
    protected array $seeded = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'P3T' . strtoupper(Str::random(6));

        $this->superAdmin = User::create([
            'name' => 'Phase3 Super Admin',
            'email' => 'phase3.super.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->warehouseStaff = User::create([
            'name' => 'Phase3 Warehouse Staff',
            'email' => 'phase3.wh.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['orders.view', 'returns.view', 'purchase_orders.view', 'goods_receipts.view'],
        ]);

        $this->accountingStaff = User::create([
            'name' => 'Phase3 Accounting Staff',
            'email' => 'phase3.acct.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.view', 'accounting.manage'],
        ]);

        $this->inactiveStaff = User::create([
            'name' => 'Phase3 Suspended Staff',
            'email' => 'phase3.inactive.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'suspended',
            'permissions' => ['orders.view', 'accounting.view'],
        ]);

        $this->customer = User::create([
            'name' => 'Phase3 Customer',
            'email' => 'phase3.cust.' . Str::random(8) . '@example.com',
            'phone' => '017' . random_int(10000000, 99999999),
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $this->seedDocumentEcosystem();
    }

    protected function seedDocumentEcosystem(): void
    {
        $m = $this->marker;

        $order1 = Order::withoutEvents(fn () => Order::create([
            'order_number' => "ORD-{$m}-101",
            'order_source' => 'online',
            'user_id' => $this->customer->id,
            'customer_name' => "Rahim {$m}",
            'customer_email' => "rahim.{$m}@example.com",
            'customer_phone' => '01799001122',
            'shipping_address' => 'House 10, Banani, Dhaka',
            'subtotal' => 2500.00,
            'shipping_cost' => 100.00,
            'total_amount' => 2600.00,
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'order_status' => 'delivered',
            'tracking_code' => "LEGACYTRK-{$m}",
        ]));

        // Legacy tracking order with NO shipment record
        $order2 = Order::withoutEvents(fn () => Order::create([
            'order_number' => "ORD-{$m}-202",
            'order_source' => 'pos',
            'customer_name' => "Karim {$m}",
            'customer_email' => "karim.{$m}@example.com",
            'customer_phone' => '01888001122',
            'shipping_address' => 'POS Counter Dhaka',
            'subtotal' => 1200.00,
            'total_amount' => 1200.00,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'order_status' => 'completed',
            'tracking_code' => "ORDTRKONLY-{$m}",
        ]));

        $invoice1 = SalesInvoice::create([
            'invoice_number' => "INV-{$m}-101",
            'order_id' => $order1->id,
            'order_number_snapshot' => $order1->order_number,
            'order_source' => 'online',
            'customer_name' => $order1->customer_name,
            'customer_email' => $order1->customer_email,
            'customer_phone' => $order1->customer_phone,
            'total_amount' => 2600.00,
            'currency' => 'BDT',
            'status' => 'issued',
            'payment_status_snapshot' => 'paid',
            'issued_at' => now(),
        ]);

        $collectionPayment = OrderPayment::withoutEvents(fn () => OrderPayment::create([
            'order_id' => $order1->id,
            'payment_number' => "PAY-{$m}-101",
            'amount' => 2600.00,
            'payment_method' => 'bkash',
            'provider' => 'bkash',
            'type' => 'collection',
            'status' => 'completed',
            'transaction_id' => "BKX-{$m}-99",
        ]));

        $refundPayment = OrderPayment::withoutEvents(fn () => OrderPayment::create([
            'order_id' => $order1->id,
            'payment_number' => "PAY-{$m}-REF1",
            'amount' => 500.00,
            'payment_method' => 'bkash',
            'provider' => 'manual',
            'type' => 'refund',
            'status' => 'completed',
            'transaction_id' => "REF-{$m}-88",
        ]));

        $customerPayment = CustomerPayment::create([
            'payment_number' => "CPAY-{$m}-101",
            'order_id' => $order1->id,
            'user_id' => $this->customer->id,
            'amount' => 1000.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'reference_number' => "BNK-{$m}-01",
            'notes' => "AR receipt {$m}",
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        $shipment = Shipment::create([
            'order_id' => $order1->id,
            'provider' => 'steadfast',
            'consignment_id' => "CNS-{$m}-101",
            'tracking_code' => "ST-{$m}-101",
            'status' => 'delivered',
            'recipient_name' => $order1->customer_name,
            'recipient_phone' => '01799001122',
            'recipient_address' => 'Banani Dhaka',
            'cod_amount' => 0.00,
        ]);

        $orderReturn = OrderReturn::create([
            'return_number' => "RET-{$m}-101",
            'order_id' => $order1->id,
            'shipment_id' => $shipment->id,
            'customer_id' => $this->customer->id,
            'return_type' => 'partial_return',
            'status' => 'refunded',
            'refund_amount' => 500.00,
            'refund_status' => 'refunded',
            'courier_tracking_code' => "RTOTRK-{$m}",
        ]);

        $orderJe = JournalEntry::create([
            'entry_number' => "JE-{$m}-101",
            'entry_date' => now()->toDateString(),
            'reference_type' => 'Order',
            'reference_id' => $order1->id,
            'reference_number' => $order1->order_number,
            'narration' => "Order Revenue Recognition {$m}",
            'status' => 'posted',
            'source_module' => 'orders',
        ]);

        $refundJe = JournalEntry::create([
            'entry_number' => "JE-{$m}-REF1",
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderRefund',
            'reference_id' => $order1->id,
            'reference_number' => "REF-{$m}",
            'narration' => "Order Refund Reversal {$m}",
            'status' => 'posted',
            'source_module' => 'orders',
        ]);

        $settlement = CourierSettlement::create([
            'settlement_number' => "SET-{$m}-101",
            'provider' => 'steadfast',
            'settlement_date' => now()->toDateString(),
            'expected_payout' => 2500.00,
            'actual_payout' => 2500.00,
            'status' => 'reconciled',
        ]);

        $vendor = Vendor::create([
            'vendor_code' => "VND-{$m}",
            'name' => "Tech Vendor {$m}",
            'company_name' => "Tech Supplies {$m} Ltd",
            'phone' => '01911223344',
            'status' => 'active',
        ]);

        $po = PurchaseOrder::create([
            'po_number' => "PO-{$m}-101",
            'vendor_id' => $vendor->id,
            'order_date' => now()->toDateString(),
            'total_amount' => 15000.00,
            'status' => 'approved',
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        $grn = GoodsReceipt::create([
            'receipt_number' => "GRN-{$m}-101",
            'purchase_order_id' => $po->id,
            'vendor_id' => $vendor->id,
            'received_by_user_id' => $this->superAdmin->id,
            'received_date' => now()->toDateString(),
            'notes' => "GRN batch {$m}",
        ]);

        $sp = SupplierPayment::create([
            'payment_number' => "SPAY-{$m}-101",
            'purchase_order_id' => $po->id,
            'vendor_id' => $vendor->id,
            'amount' => 5000.00,
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
            'reference_number' => "VREF-{$m}",
        ]);

        $cat = ExpenseCategory::firstOrCreate(
            ['code' => 'P3-OPS'],
            ['name' => 'Phase3 Operations', 'is_active' => true]
        );

        $expense = Expense::create([
            'expense_number' => "EXP-{$m}-101",
            'expense_category_id' => $cat->id,
            'title' => "Courier Packing {$m}",
            'amount' => 350.00,
            'expense_date' => now()->toDateString(),
            'payee_name' => "PackPro {$m}",
            'payment_method' => 'cash',
            'status' => 'recorded',
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        $lead = Lead::create([
            'name' => "Lead Buyer {$m}",
            'phone' => '01644556677',
            'email' => "lead.{$m}@example.com",
            'city' => 'Dhaka',
            'total_amount' => 1800.00,
            'status' => 'new',
        ]);

        $this->seeded = compact(
            'order1',
            'order2',
            'invoice1',
            'collectionPayment',
            'refundPayment',
            'customerPayment',
            'shipment',
            'orderReturn',
            'orderJe',
            'refundJe',
            'settlement',
            'vendor',
            'po',
            'grn',
            'sp',
            'expense',
            'lead'
        );
    }

    public function test_grouped_search_covers_all_document_types_without_duplicating_refunds_or_leaking_pii(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        $res = $this->getJson("/api/admin/search/documents?q={$this->marker}&per_page=10");
        $res->assertStatus(200);

        $payload = $res->json();
        $this->assertSame('grouped', $payload['mode']);
        $this->assertSame('all', $payload['type']);

        $returnedTypes = collect($payload['results'])->pluck('doc_type')->unique()->values()->all();
        foreach ([
            'order',
            'sales_invoice',
            'order_payment',
            'customer_payment',
            'order_return',
            'shipment',
            'journal_entry',
            'courier_settlement',
            'purchase_order',
            'goods_receipt',
            'supplier_payment',
            'expense',
            'lead',
        ] as $expectedType) {
            $this->assertContains($expectedType, $returnedTypes, "Missing doc_type {$expectedType} in grouped results");
        }

        // Composite 'refund' must NOT appear in grouped results as duplicate rows
        $this->assertNotContains('refund', $returnedTypes);

        // No duplicate (doc_type, record_id) pairs
        $keys = collect($payload['results'])->map(fn ($r) => $r['doc_type'] . ':' . $r['record_id'])->all();
        $this->assertCount(count($keys), array_unique($keys));

        // Ensure PII (email, phone, shipping_address) is never exposed in DTOs
        foreach ($payload['results'] as $row) {
            $this->assertArrayNotHasKey('customer_email', $row);
            $this->assertArrayNotHasKey('customer_phone', $row);
            $this->assertArrayNotHasKey('shipping_address', $row);
            $this->assertArrayHasKey('destination_url', $row);
        }
    }

    public function test_cross_document_relationship_search_links_order_invoice_payments_return_shipment_and_je(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        // Search strictly by unique Order Number
        $ordRes = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['order1']->order_number));
        $ordRes->assertStatus(200);

        $byType = collect($ordRes->json('results'))->groupBy('doc_type');
        $this->assertTrue($byType->has('order'));
        $this->assertTrue($byType->has('sales_invoice'));
        $this->assertTrue($byType->has('order_payment'));
        $this->assertTrue($byType->has('customer_payment'));
        $this->assertTrue($byType->has('order_return'));
        $this->assertTrue($byType->has('shipment'));
        $this->assertTrue($byType->has('journal_entry'));

        // Legacy order tracking_code fallback without shipment record
        $legacyRes = $this->getJson('/api/admin/search/documents?q=' . urlencode("ORDTRKONLY-{$this->marker}"));
        $legacyRes->assertStatus(200);
        $this->assertSame(
            $this->seeded['order2']->order_number,
            $legacyRes->json('results.0.document_number')
        );
    }

    public function test_paginated_single_type_and_composite_refund_mode_and_date_filter(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        // Paginated orders (2 seeded orders match marker)
        $p1 = $this->getJson("/api/admin/search/documents?q={$this->marker}&type=order&per_page=1&page=1");
        $p1->assertStatus(200)
           ->assertJsonPath('mode', 'paginated')
           ->assertJsonPath('pagination.total', 2)
           ->assertJsonPath('pagination.last_page', 2)
           ->assertJsonCount(1, 'results');

        $p2 = $this->getJson("/api/admin/search/documents?q={$this->marker}&type=order&per_page=1&page=2");
        $p2->assertStatus(200)->assertJsonCount(1, 'results');
        $this->assertNotSame(
            $p1->json('results.0.document_number'),
            $p2->json('results.0.document_number')
        );

        // Composite refund mode
        $refRes = $this->getJson("/api/admin/search/documents?q={$this->marker}&type=refund&per_page=20");
        $refRes->assertStatus(200)->assertJsonPath('mode', 'paginated')->assertJsonPath('type', 'refund');
        $refDocs = collect($refRes->json('results'))->pluck('document_number')->all();
        $this->assertContains($this->seeded['refundPayment']->payment_number, $refDocs);
        $this->assertContains($this->seeded['orderReturn']->return_number, $refDocs);
        $this->assertContains($this->seeded['refundJe']->entry_number, $refDocs);
        $this->assertNotContains($this->seeded['collectionPayment']->payment_number, $refDocs);

        // Date filter in far past excludes today's seeded records
        $emptyDate = $this->getJson("/api/admin/search/documents?q={$this->marker}&type=order&date_from=2020-01-01&date_to=2020-01-02");
        $emptyDate->assertStatus(200)->assertJsonPath('pagination.total', 0)->assertJsonCount(0, 'results');
    }

    public function test_sql_wildcards_are_escaped_and_invalid_queries_return_422(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        // Wildcard characters must not behave as match-all
        $wild = $this->getJson('/api/admin/search/documents?q=' . urlencode('%%%'));
        $wild->assertStatus(200);
        $this->assertEmpty($wild->json('results'));

        // < 2 chars validation error
        $this->getJson('/api/admin/search/documents?q=a')->assertStatus(422);
        // Missing q
        $this->getJson('/api/admin/search/documents')->assertStatus(422);
        // Invalid type
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=invalid_type")->assertStatus(422);
        // Exceeding per_page max:50
        $this->getJson("/api/admin/search/documents?q={$this->marker}&per_page=100")->assertStatus(422);
    }

    public function test_rbac_enforcement_pii_redaction_and_courier_settlement_protection(): void
    {
        // Unauthenticated
        $this->getJson("/api/admin/search/documents?q={$this->marker}")->assertStatus(401);

        // Customer cannot search
        Sanctum::actingAs($this->customer);
        $this->getJson("/api/admin/search/documents?q={$this->marker}")->assertStatus(403);

        // Inactive staff cannot search
        Sanctum::actingAs($this->inactiveStaff, ['admin:access']);
        $this->getJson("/api/admin/search/documents?q={$this->marker}")->assertStatus(403);

        // Warehouse staff: allowed orders/returns/PO/GRN, FORBIDDEN accounting & settlements
        Sanctum::actingAs($this->warehouseStaff, ['admin:access']);
        $this->getJson('/api/admin/accounting/settlements')->assertStatus(403);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=journal_entry")->assertStatus(403);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=courier_settlement")->assertStatus(403);

        $whSearch = $this->getJson("/api/admin/search/documents?q={$this->marker}");
        $whSearch->assertStatus(200);
        $whAllowed = $whSearch->json('allowed_types');
        $this->assertContains('order', $whAllowed);
        $this->assertNotContains('journal_entry', $whAllowed);
        $this->assertNotContains('courier_settlement', $whAllowed);
        $this->assertNotContains('lead', $whAllowed);

        // Accounting-only staff: allowed settlements/JE/order_payment, NO customer PII (orders.view absent)
        Sanctum::actingAs($this->accountingStaff, ['admin:access']);
        $this->getJson('/api/admin/accounting/settlements')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=order")->assertStatus(403);

        $acctSearch = $this->getJson("/api/admin/search/documents?q={$this->marker}");
        $acctSearch->assertStatus(200);
        $acctAllowed = $acctSearch->json('allowed_types');
        $this->assertContains('journal_entry', $acctAllowed);
        $this->assertContains('courier_settlement', $acctAllowed);
        $this->assertNotContains('order', $acctAllowed);

        $paymentHits = collect($acctSearch->json('results'))
            ->whereIn('doc_type', ['order_payment', 'customer_payment']);
        $this->assertNotEmpty($paymentHits);
        foreach ($paymentHits as $hit) {
            $this->assertNull($hit['entity_name'], 'Customer PII should be redacted when staff lacks orders.view');
        }
    }

    public function test_search_is_read_only_and_executes_bounded_queries(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);

        $beforeCounts = [
            'orders' => DB::table('orders')->count(),
            'sales_invoices' => DB::table('sales_invoices')->count(),
            'order_payments' => DB::table('order_payments')->count(),
            'customer_payments' => DB::table('customer_payments')->count(),
            'journal_entries' => DB::table('journal_entries')->count(),
            'order_access_tokens' => DB::table('order_access_tokens')->count(),
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $started = microtime(true);

        $res = $this->getJson("/api/admin/search/documents?q={$this->marker}&per_page=5");

        $elapsedMs = round((microtime(true) - $started) * 1000, 2);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(200);

        $afterCounts = [
            'orders' => DB::table('orders')->count(),
            'sales_invoices' => DB::table('sales_invoices')->count(),
            'order_payments' => DB::table('order_payments')->count(),
            'customer_payments' => DB::table('customer_payments')->count(),
            'journal_entries' => DB::table('journal_entries')->count(),
            'order_access_tokens' => DB::table('order_access_tokens')->count(),
        ];

        $this->assertSame($beforeCounts, $afterCounts, 'Search must not create any records');
        $this->assertLessThanOrEqual(35, count($queries), 'Grouped search query count must remain tightly bounded');
        $this->assertLessThan(2000, $elapsedMs);
    }

    public function test_isolated_test_database_guard_is_active(): void
    {
        $dbName = DB::connection()->getDatabaseName();
        $liveSchema = (string) (DB::selectOne('SELECT DATABASE() AS db')->db ?? '');

        $this->assertSame('ecommerce_test', $dbName);
        $this->assertSame('ecommerce_test', $liveSchema);
    }

    public function test_rbac_parity_across_grn_supplier_payments_expenses_and_cross_doc_links(): void
    {
        // 1. Goods Receipt: non-canonical permissions (goods_receipts.read, procurement.receive) denied in BOTH search & destination
        $nonCanonicalGrnStaff = User::create([
            'name' => 'NonCanonical GRN Staff',
            'email' => 'phase3.ncgrn.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['goods_receipts.read', 'procurement.receive', 'purchase_orders.view'],
        ]);
        Sanctum::actingAs($nonCanonicalGrnStaff, ['admin:access']);
        $this->getJson('/api/admin/goods-receipts')->assertStatus(403);
        $this->getJson('/api/admin/accounting/payables')->assertStatus(403);
        $this->getJson('/api/admin/purchase-orders')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=goods_receipt")->assertStatus(403);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=supplier_payment")->assertStatus(403);
        $poOnlySearch = $this->getJson("/api/admin/search/documents?q={$this->marker}")->assertStatus(200);
        $this->assertContains('purchase_order', $poOnlySearch->json('allowed_types'));
        $this->assertNotContains('goods_receipt', $poOnlySearch->json('allowed_types'));
        $this->assertNotContains('supplier_payment', $poOnlySearch->json('allowed_types'));

        // Canonical read-only goods_receipts.view allowed in search & GET destination (write remains 403)
        $grnViewer = User::create([
            'name' => 'GRN Viewer Staff',
            'email' => 'phase3.grnview.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['goods_receipts.view'],
        ]);
        Sanctum::actingAs($grnViewer, ['admin:access']);
        $this->getJson('/api/admin/goods-receipts')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=goods_receipt")->assertStatus(200);

        // Canonical goods_receipts.manage allowed in both search and destination
        $canonicalGrnStaff = User::create([
            'name' => 'Canonical GRN Staff',
            'email' => 'phase3.grn.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['goods_receipts.manage'],
        ]);
        Sanctum::actingAs($canonicalGrnStaff, ['admin:access']);
        $this->getJson('/api/admin/goods-receipts')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=goods_receipt")->assertStatus(200);

        // 2. expenses.manage allowed in both search and destination
        $expenseMgr = User::create([
            'name' => 'Expense Manager Staff',
            'email' => 'phase3.expmgr.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['expenses.manage'],
        ]);
        Sanctum::actingAs($expenseMgr, ['admin:access']);
        $this->getJson('/api/admin/expenses')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=expense")->assertStatus(200);

        // 3. accounting.manage allowed across accounting destinations + supplier_payment search
        $acctMgr = User::create([
            'name' => 'Accounting Manager Staff',
            'email' => 'phase3.acctmgr.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'status' => 'active',
            'permissions' => ['accounting.manage'],
        ]);
        Sanctum::actingAs($acctMgr, ['admin:access']);
        $this->getJson('/api/admin/accounting/ledger')->assertStatus(200);
        $this->getJson('/api/admin/accounting/receivables')->assertStatus(200);
        $this->getJson('/api/admin/accounting/payables')->assertStatus(200);
        $this->getJson("/api/admin/search/documents?q={$this->marker}&type=supplier_payment")->assertStatus(200);

        // 4. Cross-document RBAC leak prevention & voucher destination URLs for accounting-only staff
        Sanctum::actingAs($this->accountingStaff, ['admin:access']);
        // Accounting staff lacking returns.view & orders.view must NOT indirectly resolve orders by RET- or ST- prefix
        $retProbe = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['orderReturn']->return_number))->assertStatus(200);
        $this->assertEmpty($retProbe->json('results'));
        $trkProbe = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['shipment']->tracking_code))->assertStatus(200);
        $this->assertEmpty($trkProbe->json('results'));

        // Searching by ORD- still returns authorized accounting records, but redacts related_order_id and avoids /admin/orders links
        $acctByOrd = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['order1']->order_number))->assertStatus(200);
        $opayHit = collect($acctByOrd->json('results'))->firstWhere('doc_type', 'order_payment');
        $cpayHit = collect($acctByOrd->json('results'))->firstWhere('doc_type', 'customer_payment');
        $this->assertNotNull($opayHit);
        $this->assertNull($opayHit['related_order_id']);
        $this->assertStringStartsWith('/admin/accounting/ledger?search=', $opayHit['destination_url']);
        $this->assertNotNull($cpayHit);
        $this->assertNull($cpayHit['related_order_id']);
        $this->assertStringContainsString('/admin/accounting/receivables?tab=receipts&search=', $cpayHit['destination_url']);

        $spayProbe = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['sp']->payment_number))->assertStatus(200);
        $spayHit = collect($spayProbe->json('results'))->firstWhere('doc_type', 'supplier_payment');
        $this->assertNotNull($spayHit);
        $this->assertStringContainsString('/admin/accounting/payables?tab=vouchers&search=', $spayHit['destination_url']);
    }

    public function test_polymorphic_order_payment_and_order_return_je_resolution(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $m = $this->marker;

        // Create OrderPayment JE and OrderReturn JE whose narrations do NOT mention the order number
        $opayJe = JournalEntry::create([
            'entry_number' => "JE-{$m}-OPAY1",
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderPayment',
            'reference_id' => $this->seeded['collectionPayment']->id,
            'reference_number' => $this->seeded['collectionPayment']->payment_number,
            'narration' => "Polymorphic Payment Entry {$m}",
            'status' => 'posted',
            'source_module' => 'orders',
        ]);

        $retJe = JournalEntry::create([
            'entry_number' => "JE-{$m}-RET1",
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderReturn',
            'reference_id' => $this->seeded['orderReturn']->id,
            'reference_number' => $this->seeded['orderReturn']->return_number,
            'narration' => "Polymorphic Return Settlement {$m}",
            'status' => 'posted',
            'source_module' => 'orders',
        ]);

        // Search by ORD- must discover both OrderPayment JE and OrderReturn JE and map exact Order ID/Number
        $res = $this->getJson('/api/admin/search/documents?q=' . urlencode($this->seeded['order1']->order_number) . '&type=journal_entry&per_page=20');
        $res->assertStatus(200);

        $hitsByNum = collect($res->json('results'))->keyBy('document_number');
        $this->assertTrue($hitsByNum->has($opayJe->entry_number));
        $this->assertTrue($hitsByNum->has($retJe->entry_number));
        $this->assertSame($this->seeded['order1']->id, $hitsByNum[$opayJe->entry_number]['related_order_id']);
        $this->assertSame($this->seeded['order1']->order_number, $hitsByNum[$opayJe->entry_number]['related_order_number']);
        $this->assertSame($this->seeded['order1']->id, $hitsByNum[$retJe->entry_number]['related_order_id']);
        $this->assertSame($this->seeded['order1']->order_number, $hitsByNum[$retJe->entry_number]['related_order_number']);

        // Searching directly by JE-OPAY bridges back to parent Order
        $jeLookup = $this->getJson('/api/admin/search/documents?q=' . urlencode($opayJe->entry_number));
        $jeLookup->assertStatus(200);
        $ordHit = collect($jeLookup->json('results'))->firstWhere('doc_type', 'order');
        $this->assertNotNull($ordHit);
        $this->assertSame($this->seeded['order1']->order_number, $ordHit['document_number']);
    }

    public function test_date_filtering_uses_business_dates_for_je_expense_and_po(): void
    {
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $m = $this->marker;

        // Backdated business dates with created_at = today
        $histJe = JournalEntry::create([
            'entry_number' => "JE-{$m}-HIST1",
            'entry_date' => '2024-03-15',
            'narration' => "Historical Backdated JE {$m}",
            'status' => 'posted',
        ]);
        $histPo = PurchaseOrder::create([
            'po_number' => "PO-{$m}-HIST1",
            'vendor_id' => $this->seeded['vendor']->id,
            'order_date' => '2024-03-15',
            'total_amount' => 1000.00,
            'status' => 'approved',
            'created_by_user_id' => $this->superAdmin->id,
        ]);
        $cat = ExpenseCategory::first();
        $histExp = Expense::create([
            'expense_number' => "EXP-{$m}-HIST1",
            'expense_category_id' => $cat->id,
            'title' => "Historical Backdated Expense {$m}",
            'amount' => 200.00,
            'expense_date' => '2024-03-15',
            'payment_method' => 'cash',
            'status' => 'recorded',
            'created_by_user_id' => $this->superAdmin->id,
        ]);

        // Filter 2024-03-01..2024-03-31 must return the backdated records
        $matchRes = $this->getJson("/api/admin/search/documents?q={$m}&date_from=2024-03-01&date_to=2024-03-31&per_page=10")->assertStatus(200);
        $matchNums = collect($matchRes->json('results'))->pluck('document_number')->all();
        $this->assertContains($histJe->entry_number, $matchNums);
        $this->assertContains($histPo->po_number, $matchNums);
        $this->assertContains($histExp->expense_number, $matchNums);

        // Filter 2026-01-01..2026-12-31 must NOT return the 2024 business-date records even though created_at is in 2026
        $excludeRes = $this->getJson("/api/admin/search/documents?q={$m}&date_from=2026-01-01&date_to=2026-12-31&per_page=10")->assertStatus(200);
        $excludeNums = collect($excludeRes->json('results'))->pluck('document_number')->all();
        $this->assertNotContains($histJe->entry_number, $excludeNums);
        $this->assertNotContains($histPo->po_number, $excludeNums);
        $this->assertNotContains($histExp->expense_number, $excludeNums);
    }

    public function test_admin_search_rate_limiter_enforces_429_after_60_requests(): void
    {
        $rateLimitedStaff = User::create([
            'name' => 'Phase3 RateLimit Staff',
            'email' => 'phase3.rl.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'admin',
            'status' => 'active',
        ]);

        // Clear key cleanly
        Cache::forget("throttle:admin_search:{$rateLimitedStaff->id}|127.0.0.1");

        Sanctum::actingAs($rateLimitedStaff, ['admin:access']);

        for ($i = 0; $i < 60; $i++) {
            $resp = $this->getJson('/api/admin/search/documents?q=ZZNONEEXISTENT99&type=order');
            $resp->assertStatus(200);
        }

        $blocked = $this->getJson('/api/admin/search/documents?q=ZZNONEEXISTENT99&type=order');
        $blocked->assertStatus(429);
    }
}
