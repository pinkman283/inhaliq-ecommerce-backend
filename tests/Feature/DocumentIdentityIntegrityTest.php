<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\JournalEntry;
use App\Models\Lead;
use App\Models\Order;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\DocumentSequenceService;
use App\Services\SalesInvoiceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class DocumentIdentityIntegrityTest extends TestCase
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
            'name' => 'Phase1 Super Admin',
            'email' => 'phase1.admin.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->customer = User::create([
            'name' => 'Phase1 Customer',
            'email' => 'phase1.cust.' . Str::random(8) . '@example.com',
            'phone' => '017' . random_int(10000000, 99999999),
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $this->otherCustomer = User::create([
            'name' => 'Phase1 Other Customer',
            'email' => 'phase1.other.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'phase1-test-cat'],
            ['name' => 'Phase 1 Test Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $category->id,
            'name' => 'Phase1 Test Product ' . Str::random(5),
            'slug' => 'phase1-prod-' . Str::random(8),
            'sku' => 'PH1-' . strtoupper(Str::random(6)),
            'price' => 500.00,
            'cost_price' => 250.00,
            'stock_quantity' => 50,
            'is_active' => true,
        ]);
    }

    public function test_order_and_invoice_sequences_are_independent_sequential_and_rollback_safe(): void
    {
        $year = (int) now()->year;
        $ord1 = DocumentSequenceService::nextOrderNumber($year);
        $ord2 = DocumentSequenceService::nextOrderNumber($year);
        $inv1 = DocumentSequenceService::nextInvoiceNumber($year);
        $inv2 = DocumentSequenceService::nextInvoiceNumber($year);

        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $ord1);
        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $ord2);
        $this->assertMatchesRegularExpression('/^INV-' . $year . '-\d{6}$/', $inv1);
        $this->assertMatchesRegularExpression('/^INV-' . $year . '-\d{6}$/', $inv2);
        $this->assertNotEquals($ord1, $ord2);
        $this->assertNotEquals($inv1, $inv2);

        $ordSeq1 = (int) substr($ord1, -6);
        $ordSeq2 = (int) substr($ord2, -6);
        $invSeq1 = (int) substr($inv1, -6);
        $invSeq2 = (int) substr($inv2, -6);

        $this->assertSame($ordSeq1 + 1, $ordSeq2);
        $this->assertSame($invSeq1 + 1, $invSeq2);

        // Failed sub-transaction rolls back sequence advance atomically via savepoint
        try {
            DB::transaction(function () use ($year) {
                DocumentSequenceService::nextOrderNumber($year);
                throw new \RuntimeException('Simulated failed order transaction');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failed order transaction', $e->getMessage());
        }

        $ordAfterRollback = DocumentSequenceService::nextOrderNumber($year);
        $this->assertSame($ordSeq2 + 1, (int) substr($ordAfterRollback, -6));
    }

    public function test_all_order_creation_paths_produce_consistent_server_numbers_and_persisted_invoices(): void
    {
        $year = (int) now()->year;

        // 1. Storefront checkout (with attempted client spoofing of order_number & invoice_number)
        Sanctum::actingAs($this->customer, ['customer:access']);
        $webRes = $this->postJson('/api/orders', [
            'order_number' => 'SPOOFED-ORD-999',
            'invoice_number' => 'SPOOFED-INV-999',
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => $this->customer->phone,
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'Banani Road 11',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
        ]);
        $webRes->assertStatus(201);
        $webOrderNum = $webRes->json('order.order_number');
        $webInvNum = $webRes->json('order.invoice_number');
        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $webOrderNum);
        $this->assertMatchesRegularExpression('/^INV-' . $year . '-\d{6}$/', $webInvNum);
        $this->assertNotEquals('SPOOFED-ORD-999', $webOrderNum);
        $this->assertNotEquals('SPOOFED-INV-999', $webInvNum);

        // 2. Admin manual order creation
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $adminRes = $this->postJson('/api/admin/orders', [
            'customer_name' => 'Admin Manual Buyer',
            'customer_email' => 'admin.buyer@example.com',
            'customer_phone' => '01711112233',
            'shipping_address' => [
                'full_name' => 'Admin Manual Buyer',
                'address_line1' => 'Gulshan 1',
                'city' => 'Dhaka',
                'postal_code' => '1212',
                'country' => 'Bangladesh',
            ],
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1],
            ],
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);
        $adminRes->assertStatus(201);
        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $adminRes->json('order.order_number'));
        $this->assertMatchesRegularExpression('/^INV-' . $year . '-\d{6}$/', $adminRes->json('order.invoice_number'));

        // 3. POS checkout
        $register = PosRegister::firstOrCreate(
            ['code' => 'REG-PH1'],
            ['name' => 'Phase 1 POS Register', 'status' => 'open']
        );
        $session = PosRegisterSession::create([
            'pos_register_id' => $register->id,
            'user_id' => $this->superAdmin->id,
            'opened_at' => now(),
            'opening_balance' => 100,
            'expected_cash_balance' => 100,
            'status' => 'open',
        ]);
        $posRes = $this->postJson('/api/admin/pos/checkout', [
            'pos_register_session_id' => $session->id,
            'customer_name' => 'Walk-in POS Buyer',
            'payment_method' => 'cash',
            'cash_received' => 500,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 500],
            ],
        ]);
        $posRes->assertStatus(201);
        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $posRes->json('order.order_number'));
        $this->assertMatchesRegularExpression('/^INV-' . $year . '-\d{6}$/', $posRes->json('receipt.invoice_number'));

        // 4. Lead conversion
        $lead = Lead::create([
            'name' => 'Abandoned Lead',
            'phone' => '01812345678',
            'email' => 'lead@example.com',
            'status' => 'new',
            'items_json' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 500],
            ],
        ]);
        $leadRes = $this->postJson("/api/admin/leads/{$lead->id}/convert-to-order", [
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'processing',
            'notes' => 'Phase 1 lead conversion test',
        ]);
        $leadRes->assertOk();
        $this->assertMatchesRegularExpression('/^ORD-' . $year . '-\d{6}$/', $leadRes->json('order.order_number'));
        $this->assertDatabaseHas('sales_invoices', [
            'order_id' => $leadRes->json('order.id'),
            'status' => SalesInvoice::STATUS_ISSUED,
        ]);
    }

    public function test_order_number_and_issued_invoice_immutability_and_edit_rejection(): void
    {
        $order = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['address_line1' => 'Mirpur', 'city' => 'Dhaka'],
            'subtotal' => 500.00,
            'total_amount' => 500.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'unit_price' => 500.00,
            'quantity' => 1,
            'total_price' => 500.00,
        ]);

        $invoice = app(SalesInvoiceService::class)->issueForOrder($order, $this->superAdmin->id);
        $origOrderNum = $order->order_number;
        $origInvNum = $invoice->invoice_number;

        // API blocks attempts to alter order_number or invoice_number via update endpoints
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_number' => 'ORD-TAMPERED-001',
        ])->assertStatus(422);

        $this->patchJson("/api/admin/orders/{$order->id}/status", [
            'order_status' => 'confirmed',
            'invoice_number' => 'INV-TAMPERED-001',
        ])->assertStatus(422);

        // Legitimate customer edit on order succeeds without altering issued invoice snapshot
        $this->putJson("/api/admin/orders/{$order->id}", [
            'customer_name' => 'Edited Name After Issuance',
        ])->assertOk();

        $order->refresh();
        $invoice->refresh();
        $this->assertSame($origOrderNum, $order->order_number);
        $this->assertSame($origInvNum, $invoice->invoice_number);
        $this->assertSame($this->customer->name, $invoice->customer_name);

        // Model-level immutability guards
        $this->expectException(LogicException::class);
        $order->update(['order_number' => 'ORD-MUTATE-FAIL']);
    }

    public function test_issued_invoice_protects_number_order_link_totals_and_prevents_deletion(): void
    {
        $order = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['address_line1' => 'Dhanmondi', 'city' => 'Dhaka'],
            'subtotal' => 500.00,
            'total_amount' => 500.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);
        $order2 = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['address_line1' => 'Uttara', 'city' => 'Dhaka'],
            'subtotal' => 200.00,
            'total_amount' => 200.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $invoice = app(SalesInvoiceService::class)->issueForOrder($order, $this->superAdmin->id);

        foreach ([
            fn() => $invoice->fresh()->update(['invoice_number' => 'INV-FAKE-999']),
            fn() => $invoice->fresh()->update(['order_id' => $order2->id]),
            fn() => $invoice->fresh()->update(['total_amount' => 9999.00]),
            fn() => $invoice->fresh()->update(['status' => SalesInvoice::STATUS_DRAFT]),
            fn() => $invoice->fresh()->delete(),
        ] as $idx => $mutation) {
            try {
                $mutation();
                $this->fail("Expected LogicException for immutable invoice mutation #{$idx}");
            } catch (LogicException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_draft_invoice_has_no_number_until_issued_and_cancellation_preserves_history(): void
    {
        $order = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['address_line1' => 'Uttara', 'city' => 'Dhaka'],
            'subtotal' => 500.00,
            'total_amount' => 500.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $service = app(SalesInvoiceService::class);
        $draft = $service->createDraftForOrder($order, $this->superAdmin->id);

        $this->assertSame(SalesInvoice::STATUS_DRAFT, $draft->status);
        $this->assertNull($draft->invoice_number);
        $this->assertNull($draft->issued_at);
        $this->assertNull($order->fresh()->invoice_number);

        $issued = $service->issueDraft($draft, $this->superAdmin->id);
        $this->assertSame(SalesInvoice::STATUS_ISSUED, $issued->status);
        $this->assertNotNull($issued->invoice_number);
        $this->assertNotNull($issued->issued_at);
        $this->assertSame($issued->invoice_number, $order->fresh()->invoice_number);

        // Repeated issueForOrder & HTTP calls never create duplicates or change number
        $again = $service->issueForOrder($order, $this->superAdmin->id);
        $this->assertSame($issued->id, $again->id);
        $this->assertSame($issued->invoice_number, $again->invoice_number);

        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $res1 = $this->getJson("/api/admin/sales/invoice/{$order->id}")->assertOk();
        $res2 = $this->getJson("/api/admin/sales/invoice/{$order->id}")->assertOk();
        $this->assertSame($issued->invoice_number, $res1->json('invoice_number'));
        $this->assertSame($issued->invoice_number, $res2->json('invoice_number'));

        // Cancelling the order preserves order_number and invoice_number, marking invoice cancelled
        $journalCountBefore = JournalEntry::where('reference_id', $order->id)->count();
        $this->patchJson("/api/admin/orders/{$order->id}/status", [
            'order_status' => 'cancelled',
        ])->assertOk();

        $cancelledInvoice = $issued->fresh();
        $this->assertSame(SalesInvoice::STATUS_CANCELLED, $cancelledInvoice->status);
        $this->assertSame($issued->invoice_number, $cancelledInvoice->invoice_number);
        $this->assertNotNull($cancelledInvoice->cancelled_at);
        $this->assertSame($journalCountBefore, JournalEntry::where('reference_id', $order->id)->where('reference_type', 'Order')->count());
    }

    public function test_database_constraints_enforce_unique_order_and_invoice_relationships(): void
    {
        $order = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'shipping_address' => ['address_line1' => 'Mohammadpur', 'city' => 'Dhaka'],
            'subtotal' => 500.00,
            'total_amount' => 500.00,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $invoice = app(SalesInvoiceService::class)->issueForOrder($order, $this->superAdmin->id);

        // 1. Duplicate invoice for the same order_id rejected by DB unique constraint
        try {
            DB::table('sales_invoices')->insert([
                'invoice_number' => 'INV-DUP-999999',
                'order_id' => $order->id,
                'status' => 'issued',
                'customer_name' => 'Dup',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException for duplicate order_id in sales_invoices.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // 2. Invalid order_id rejected by FK constraint (explicitly enable FK checks in console mode)
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        try {
            DB::table('sales_invoices')->insert([
                'invoice_number' => 'INV-ORPHAN-999999',
                'order_id' => 999999999,
                'status' => 'issued',
                'customer_name' => 'Orphan',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException for nonexistent order_id FK.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        } finally {
            \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        }

        // 3. Duplicate order_number rejected by DB unique constraint
        try {
            DB::table('orders')->insert([
                'order_number' => $order->order_number,
                'customer_name' => 'Dup Order',
                'customer_email' => 'dup@example.com',
                'shipping_address' => json_encode(['city' => 'Dhaka']),
                'subtotal' => 100,
                'total_amount' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException for duplicate order_number.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertSame(1, SalesInvoice::where('order_id', $order->id)->count());
        $this->assertSame($invoice->id, $order->salesInvoice->id);
    }

    public function test_authorization_idor_boundaries_and_historical_backfill_integrity(): void
    {
        Sanctum::actingAs($this->customer, ['customer:access']);
        $webRes = $this->postJson('/api/orders', [
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => $this->customer->phone,
            'payment_method' => 'cash_on_delivery',
            'shipping_method' => 'inside_dhaka',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'Road 5',
                'city' => 'Dhaka',
                'postal_code' => '1205',
                'country' => 'Bangladesh',
            ],
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $orderId = $webRes->json('order.id');
        $orderNumber = $webRes->json('order.order_number');
        $invoiceNumber = $webRes->json('order.invoice_number');

        // Unauthenticated / another customer cannot access admin invoice endpoint
        Sanctum::actingAs($this->otherCustomer, ['customer:access']);
        $this->getJson("/api/admin/sales/invoice/{$orderId}")->assertStatus(403);
        $this->getJson("/api/orders/{$orderNumber}")->assertStatus(403);

        // Public track endpoint never exposes invoice_number
        $trackRes = $this->getJson("/api/orders/track/{$orderNumber}")->assertOk();
        $this->assertNull($trackRes->json('invoice_number'));

        // Owner CAN read own order with its persisted invoice_number
        Sanctum::actingAs($this->customer, ['customer:access']);
        $ownerShow = $this->getJson("/api/orders/{$orderNumber}")->assertOk();
        $this->assertSame($invoiceNumber, $ownerShow->json('invoice_number'));

        // Staff without orders.view/orders.manage/finance.reports_view is denied invoice endpoint
        $limitedStaff = User::create([
            'name' => 'Limited Staff',
            'email' => 'limited.staff.' . Str::random(6) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'staff',
            'permissions' => ['products.view'],
            'status' => 'active',
        ]);
        Sanctum::actingAs($limitedStaff, ['admin:access']);
        $this->getJson("/api/admin/sales/invoice/{$orderId}")->assertStatus(403);

        // Super admin backups endpoint resolves sales_invoices count without error
        Sanctum::actingAs($this->superAdmin, ['admin:access']);
        $this->getJson('/api/admin/system/backups')
            ->assertOk()
            ->assertJsonStructure(['backups', 'stats' => ['total_orders', 'total_invoices']]);

        // Historical backfill integrity & idempotency:
        // 1. Global DB maintains at most 1 active (draft/issued) invoice per order
        //    and 0 duplicate (order_id, revision_number) entries across superseded revisions
        $duplicateActiveInvoicesPerOrder = DB::table('sales_invoices')
            ->select('order_id')
            ->whereNotNull('order_id')
            ->whereIn('status', [SalesInvoice::STATUS_DRAFT, SalesInvoice::STATUS_ISSUED])
            ->groupBy('order_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        $this->assertSame(0, $duplicateActiveInvoicesPerOrder);

        $duplicateRevisionsPerOrder = DB::table('sales_invoices')
            ->select('order_id', 'revision_number')
            ->whereNotNull('order_id')
            ->groupBy('order_id', 'revision_number')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        $this->assertSame(0, $duplicateRevisionsPerOrder);

        // 2. Deterministic backfill handles active, cancelled, and soft-deleted legacy orders idempotently
        $legacyPending = Order::create([
            'order_number' => 'ORD-BACKFILL-ACT-' . strtoupper(Str::random(6)),
            'user_id' => $this->customer->id,
            'customer_name' => 'Legacy Active Customer',
            'customer_email' => 'legacy.act@example.com',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 250,
            'total_amount' => 250,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'delivered',
        ]);
        $legacyCancelled = Order::create([
            'order_number' => 'ORD-BACKFILL-CNC-' . strtoupper(Str::random(6)),
            'user_id' => $this->customer->id,
            'customer_name' => 'Legacy Cancelled Customer',
            'customer_email' => 'legacy.cnc@example.com',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 150,
            'total_amount' => 150,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'cancelled',
        ]);
        $legacySoftDel = Order::create([
            'order_number' => 'ORD-BACKFILL-DEL-' . strtoupper(Str::random(6)),
            'user_id' => $this->customer->id,
            'customer_name' => 'Legacy SoftDeleted Customer',
            'customer_email' => 'legacy.del@example.com',
            'shipping_address' => ['city' => 'Dhaka'],
            'subtotal' => 100,
            'total_amount' => 100,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);
        $legacySoftDel->delete();

        /** @var SalesInvoiceService $invoiceService */
        $invoiceService = app(SalesInvoiceService::class);
        $firstRun = $invoiceService->backfillMissingInvoices([$legacyPending->id, $legacyCancelled->id, $legacySoftDel->id]);
        $this->assertSame(3, $firstRun['created']);
        $this->assertSame(0, $firstRun['skipped']);

        $this->assertSame(SalesInvoice::STATUS_ISSUED, SalesInvoice::where('order_id', $legacyPending->id)->value('status'));
        $this->assertSame(SalesInvoice::STATUS_CANCELLED, SalesInvoice::where('order_id', $legacyCancelled->id)->value('status'));
        $this->assertSame(SalesInvoice::STATUS_CANCELLED, SalesInvoice::where('order_id', $legacySoftDel->id)->value('status'));

        // Repeat backfill is strictly idempotent (0 new invoices, 3 skipped)
        $repeatRun = $invoiceService->backfillMissingInvoices([$legacyPending->id, $legacyCancelled->id, $legacySoftDel->id]);
        $this->assertSame(0, $repeatRun['created']);
        $this->assertSame(3, $repeatRun['skipped']);
        $this->assertSame(1, SalesInvoice::where('order_id', $legacyPending->id)->count());
    }

    public function test_parallel_workers_generate_unique_sequences_and_prevent_duplicate_invoices(): void
    {
        $this->assertIsolatedTestDatabase();

        $phpBinary = PHP_BINARY;
        $basePath = base_path();
        $raceOrderNumber = 'ORD-RACE-' . strtoupper(Str::random(8));

        // Use an independent PDO connection explicitly verified against the isolated test schema
        // so spawned OS worker processes contend cleanly without touching the live database.
        $cfg = config('database.connections.' . config('database.default'));
        $targetDb = (string) ($cfg['database'] ?? '');
        if ($targetDb === '' || $targetDb === 'ecommerce' || !str_contains(strtolower($targetDb), 'test')) {
            $this->fail("ABORTED: Concurrency test refused non-test DB '{$targetDb}'.");
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $targetDb);
        $rawPdo = new \PDO($dsn, $cfg['username'], $cfg['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $actualSchema = (string) $rawPdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame($targetDb, $actualSchema, 'Raw PDO must connect only to the isolated test schema.');
        $rawPdo->exec('SET SESSION innodb_lock_wait_timeout = 10');

        $stmt = $rawPdo->prepare(
            "INSERT INTO orders (order_number, order_source, origin_type, customer_name, customer_email, shipping_address, subtotal, total_amount, payment_status, payment_method, order_status, created_at, updated_at)
             VALUES (?, 'online', 'web', 'Concurrency Race Test', 'race@example.com', ?, 100.00, 100.00, 'pending', 'cash_on_delivery', 'pending', NOW(), NOW())"
        );
        $stmt->execute([$raceOrderNumber, json_encode(['address_line1' => 'Race St', 'city' => 'Dhaka'])]);
        $raceOrderId = (int) $rawPdo->lastInsertId();

        $procs = [];
        $pipesList = [];

        try {
            $workerScript = sprintf(
                "require %s; \$app = require_once %s; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); \$dbName = (string) \\Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName(); \$liveSchema = (string) (\\Illuminate\\Support\\Facades\\DB::selectOne('SELECT DATABASE() AS db')->db ?? ''); if (\$dbName === 'ecommerce' || \$liveSchema === 'ecommerce' || \$dbName !== %s || \$liveSchema !== %s) { fwrite(STDERR, 'ABORTED non-test DB: ' . \$liveSchema); exit(2); } \\Illuminate\\Support\\Facades\\DB::statement('SET SESSION innodb_lock_wait_timeout = 10'); \$ord = \\App\\Services\\DocumentSequenceService::nextOrderNumber(); \$invSeq = \\App\\Services\\DocumentSequenceService::nextInvoiceNumber(); \$order = \\App\\Models\\Order::findOrFail(%d); \$inv = app(\\App\\Services\\SalesInvoiceService::class)->issueForOrder(\$order); echo json_encode(['db' => \$liveSchema, 'ord' => \$ord, 'inv_seq' => \$invSeq, 'persisted_inv_id' => \$inv->id, 'persisted_inv_num' => \$inv->invoice_number]);",
                var_export($basePath . '/vendor/autoload.php', true),
                var_export($basePath . '/bootstrap/app.php', true),
                var_export($targetDb, true),
                var_export($targetDb, true),
                $raceOrderId
            );
            $encoded = base64_encode($workerScript);
            $cmd = escapeshellarg($phpBinary) . ' -r ' . escapeshellarg("eval(base64_decode('{$encoded}'));");

            $childEnv = array_merge($_ENV, $_SERVER, [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => (string) $cfg['host'],
                'DB_PORT' => (string) $cfg['port'],
                'DB_DATABASE' => $targetDb,
                'DB_USERNAME' => (string) $cfg['username'],
                'DB_PASSWORD' => (string) $cfg['password'],
            ]);
            // Keep only string scalar env entries for proc_open portability
            $childEnv = array_filter($childEnv, fn ($v) => is_scalar($v));

            $workerCount = 4;
            for ($i = 0; $i < $workerCount; $i++) {
                $desc = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];
                $proc = proc_open($cmd, $desc, $pipes, $basePath, $childEnv);
                $this->assertIsResource($proc);
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $procs[$i] = $proc;
                $pipesList[$i] = $pipes;
            }

            // Non-blocking polling watchdog (30s timeout) prevents pipe/lock hangs on Windows
            $deadline = microtime(true) + 30.0;
            $buffers = array_fill(0, $workerCount, ['out' => '', 'err' => '', 'done' => false, 'exit' => null]);

            while (microtime(true) < $deadline) {
                $allDone = true;
                for ($i = 0; $i < $workerCount; $i++) {
                    if ($buffers[$i]['done']) {
                        continue;
                    }
                    $buffers[$i]['out'] .= (string) stream_get_contents($pipesList[$i][1]);
                    $buffers[$i]['err'] .= (string) stream_get_contents($pipesList[$i][2]);
                    $status = proc_get_status($procs[$i]);
                    if (!$status['running']) {
                        $buffers[$i]['out'] .= (string) stream_get_contents($pipesList[$i][1]);
                        $buffers[$i]['err'] .= (string) stream_get_contents($pipesList[$i][2]);
                        $buffers[$i]['done'] = true;
                        $buffers[$i]['exit'] = $status['exitcode'];
                    } else {
                        $allDone = false;
                    }
                }
                if ($allDone) {
                    break;
                }
                usleep(25000);
            }

            $outputs = [];
            for ($i = 0; $i < $workerCount; $i++) {
                $this->assertTrue($buffers[$i]['done'], "Worker {$i} timed out after 30s.");
                fclose($pipesList[$i][1]);
                fclose($pipesList[$i][2]);
                $pipesList[$i] = [];
                proc_close($procs[$i]);
                unset($procs[$i]);

                $this->assertSame(0, $buffers[$i]['exit'], "Worker {$i} failed: {$buffers[$i]['err']}");
                $decoded = json_decode(trim($buffers[$i]['out']), true);
                $this->assertIsArray($decoded, "Invalid JSON from worker {$i}: {$buffers[$i]['out']}");
                $this->assertSame($targetDb, $decoded['db'] ?? null);
                $outputs[] = $decoded;
            }

            $ordNumbers = array_column($outputs, 'ord');
            $invSeqNumbers = array_column($outputs, 'inv_seq');
            $persistedIds = array_unique(array_column($outputs, 'persisted_inv_id'));
            $persistedNums = array_unique(array_column($outputs, 'persisted_inv_num'));

            $this->assertCount($workerCount, array_unique($ordNumbers), 'Concurrent order numbers collided.');
            $this->assertCount($workerCount, array_unique($invSeqNumbers), 'Concurrent invoice numbers collided.');
            $this->assertCount(1, $persistedIds, 'Concurrent issueForOrder created multiple invoice IDs.');
            $this->assertCount(1, $persistedNums, 'Concurrent issueForOrder created multiple invoice numbers.');

            $countStmt = $rawPdo->prepare("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ?");
            $countStmt->execute([$raceOrderId]);
            $this->assertSame(1, (int) $countStmt->fetchColumn());
        } finally {
            foreach ($procs as $i => $proc) {
                if (is_resource($proc)) {
                    @proc_terminate($proc);
                    @proc_close($proc);
                }
                foreach ($pipesList[$i] ?? [] as $pipe) {
                    if (is_resource($pipe)) {
                        @fclose($pipe);
                    }
                }
            }
            $rawPdo->prepare("DELETE FROM sales_invoices WHERE order_id = ?")->execute([$raceOrderId]);
            $rawPdo->prepare("DELETE FROM orders WHERE id = ?")->execute([$raceOrderId]);
            $rawPdo = null;
        }
    }
}
