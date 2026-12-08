<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\DocumentSequenceService;
use App\Services\GlobalDocumentSearchService;
use App\Services\SalesInvoiceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class OrderAmendmentPhase1FoundationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('ecommerce_test', DB::connection()->getDatabaseName());

        $this->admin = User::create([
            'name' => 'Phase1 Amendment Admin',
            'email' => 'ph1.amend.admin.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->customer = User::create([
            'name' => 'Phase1 Amendment Customer',
            'email' => 'ph1.amend.cust.' . Str::random(8) . '@example.com',
            'password' => Hash::make('Secret123!'),
            'role' => 'customer',
            'status' => 'active',
        ]);

        $cat = Category::firstOrCreate(
            ['slug' => 'ph1-amend-cat'],
            ['name' => 'Phase1 Amend Cat', 'is_active' => true]
        );

        $this->product = Product::create([
            'category_id' => $cat->id,
            'name' => 'Phase1 Amend Product',
            'slug' => 'ph1-amend-prod-' . Str::random(8),
            'sku' => 'AMDP-' . strtoupper(Str::random(6)),
            'price' => 450.00,
            'cost_price' => 200.00,
            'stock_quantity' => 25,
            'is_active' => true,
        ]);
    }

    private function createOrderWithItem(float $total = 450.00): Order
    {
        $order = Order::create([
            'user_id' => $this->customer->id,
            'customer_name' => $this->customer->name,
            'customer_email' => $this->customer->email,
            'customer_phone' => '01700000001',
            'shipping_address' => [
                'full_name' => $this->customer->name,
                'address_line1' => 'House 12, Banani',
                'city' => 'Dhaka',
                'postal_code' => '1213',
                'country' => 'Bangladesh',
            ],
            'subtotal' => $total,
            'tax_amount' => 0.00,
            'shipping_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => $total,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'order_status' => 'pending',
        ]);

        $order->items()->create([
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'unit_price' => $total,
            'quantity' => 1,
            'total_price' => $total,
            'net_total' => $total,
        ]);

        return $order;
    }

    public function test_amendment_sequence_generates_independent_sequential_numbers(): void
    {
        $year = (int) now()->year;
        $a1 = DocumentSequenceService::nextAmendmentNumber($year);
        $a2 = DocumentSequenceService::nextAmendmentNumber($year);

        $this->assertMatchesRegularExpression('/^AMD-' . $year . '-\d{6}$/', $a1);
        $this->assertMatchesRegularExpression('/^AMD-' . $year . '-\d{6}$/', $a2);
        $this->assertSame((int) substr($a1, -6) + 1, (int) substr($a2, -6));
    }

    public function test_invoice_revision_transaction_ordering_uniqueness_and_active_vs_historical_resolution(): void
    {
        $order = $this->createOrderWithItem(450.00);
        $invoiceService = app(SalesInvoiceService::class);

        $inv1 = $invoiceService->issueForOrder($order, $this->admin->id);
        $this->assertSame(1, (int) $inv1->revision_number);
        $this->assertSame(SalesInvoice::STATUS_ISSUED, $inv1->status);

        // Engine-level MySQL generated unique index still blocks duplicate active issued or draft rows
        try {
            DB::table('sales_invoices')->insert([
                'invoice_number' => 'INV-DUP-TEST-001',
                'order_id' => $order->id,
                'status' => 'issued',
                'revision_number' => 99,
                'customer_name' => 'Dup',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException for duplicate active issued invoice on same order_id.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Update order amount as pre-step inside amendment and issue linked revision 2
        $order->update(['subtotal' => 900.00, 'total_amount' => 900.00]);
        $amdNumber = DocumentSequenceService::nextAmendmentNumber();

        $revResult = $invoiceService->supersedeAndReissueForAmendment(
            $order->fresh('items'),
            $this->admin->id,
            'Customer added second unit',
            $amdNumber
        );

        $oldInv = $revResult['previous'];
        $newInv = $revResult['current'];

        $this->assertNotNull($oldInv);
        $this->assertSame($inv1->id, $oldInv->id);
        $this->assertSame(SalesInvoice::STATUS_VOID, $oldInv->status);
        $this->assertSame($newInv->id, $oldInv->superseded_by_invoice_id);
        $this->assertTrue($oldInv->isSuperseded());
        $this->assertSame(450.00, (float) $oldInv->total_amount);

        $this->assertSame(SalesInvoice::STATUS_ISSUED, $newInv->status);
        $this->assertSame(2, (int) $newInv->revision_number);
        $this->assertSame($oldInv->id, $newInv->previous_invoice_id);
        $this->assertSame(900.00, (float) $newInv->total_amount);
        $this->assertNotSame($oldInv->invoice_number, $newInv->invoice_number);

        // Old voided invoice cannot be mutated or re-linked
        try {
            $oldInv->fresh()->update(['superseded_by_invoice_id' => null]);
            $this->fail('Expected LogicException mutating superseded_by_invoice_id after void.');
        } catch (LogicException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // New issued invoice protects revision_number and previous_invoice_id
        try {
            $newInv->fresh()->update(['revision_number' => 5]);
            $this->fail('Expected LogicException mutating revision_number after issue.');
        } catch (LogicException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Active vs historical relationship resolution on Order
        $freshOrder = $order->fresh(['activeSalesInvoice', 'salesInvoice', 'latestSalesInvoice', 'salesInvoices']);
        $this->assertSame($newInv->id, $freshOrder->activeSalesInvoice?->id);
        $this->assertSame($newInv->id, $freshOrder->salesInvoice?->id);
        $this->assertSame($newInv->id, $freshOrder->latestSalesInvoice?->id);
        $this->assertSame([$newInv->id, $oldInv->id], $freshOrder->salesInvoices->pluck('id')->all());
        $this->assertSame($newInv->invoice_number, $freshOrder->invoice_number);

        // Search by either old voided INV-* or new active INV-* locates the order
        $search = app(GlobalDocumentSearchService::class);
        $resOld = $search->search($this->admin, ['q' => $oldInv->invoice_number, 'type' => 'order']);
        $this->assertNotEmpty($resOld['results'] ?? []);
        $this->assertSame($order->id, $resOld['results'][0]['record_id']);
        $this->assertSame($newInv->invoice_number, $resOld['results'][0]['secondary_reference']);

        $resNew = $search->search($this->admin, ['q' => $newInv->invoice_number, 'type' => 'order']);
        $this->assertNotEmpty($resNew['results'] ?? []);
        $this->assertSame($order->id, $resNew['results'][0]['record_id']);

        // Customer invoice endpoint serves active revision 2 and hides voided rev 1
        Sanctum::actingAs($this->customer, ['customer:access']);
        $this->getJson("/api/orders/{$order->order_number}/invoice")
            ->assertOk()
            ->assertJsonPath('invoice_number', $newInv->invoice_number)
            ->assertJsonPath('revision_number', 2)
            ->assertJsonPath('previous_invoice_number', $oldInv->invoice_number);

        // If an order only has a voided invoice (e.g., manual void without replacement), active invoice and customer endpoint refuse it
        $voidOrder = $this->createOrderWithItem(200.00);
        $voidOnlyInv = $invoiceService->issueForOrder($voidOrder, $this->admin->id);
        $voidOnlyInv->update(['status' => SalesInvoice::STATUS_VOID, 'cancelled_at' => now(), 'void_reason' => 'Test void']);
        $voidOrderFresh = $voidOrder->fresh(['activeSalesInvoice', 'salesInvoice', 'latestSalesInvoice']);
        $this->assertNull($voidOrderFresh->activeSalesInvoice);
        $this->assertNull($voidOrderFresh->salesInvoice);
        $this->assertSame($voidOnlyInv->id, $voidOrderFresh->latestSalesInvoice?->id);
        $this->assertNull($voidOrderFresh->invoice_number);
        $this->getJson("/api/orders/{$voidOrder->order_number}/invoice")->assertStatus(404);
    }

    public function test_order_amendment_is_immutable_and_prevents_order_deletion_even_at_db_fk_level(): void
    {
        $order = $this->createOrderWithItem(450.00);
        $invoiceService = app(SalesInvoiceService::class);
        $inv1 = $invoiceService->issueForOrder($order, $this->admin->id);

        $amendmentNumber = DocumentSequenceService::nextAmendmentNumber();
        $rev = $invoiceService->supersedeAndReissueForAmendment(
            $order->fresh('items'),
            $this->admin->id,
            'Quantity adjustment test',
            $amdNumber = $amendmentNumber
        );

        $amendment = OrderAmendment::create([
            'order_id' => $order->id,
            'amendment_number' => $amdNumber,
            'actor_user_id' => $this->admin->id,
            'order_number_snapshot' => $order->order_number,
            'reason' => 'Quantity adjustment test',
            'repricing_mode' => 'preserve_discount',
            'shipping_mode' => 'preserve',
            'subtotal_delta' => 450.00,
            'total_delta' => 450.00,
            'before_snapshot' => ['subtotal' => 450.00, 'total_amount' => 450.00],
            'after_snapshot' => ['subtotal' => 900.00, 'total_amount' => 900.00],
            'item_diffs' => [['action' => 'qty_increased', 'product_id' => $this->product->id, 'delta' => 1]],
            'previous_invoice_id' => $inv1->id,
            'new_invoice_id' => $rev['current']->id,
        ]);

        // Model immutability blocks update and delete
        try {
            $amendment->update(['reason' => 'Tampered reason']);
            $this->fail('Expected LogicException updating OrderAmendment.');
        } catch (LogicException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        try {
            $amendment->delete();
            $this->fail('Expected LogicException deleting OrderAmendment.');
        } catch (LogicException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Archival/delete API blocks deletion of amended order (422)
        Sanctum::actingAs($this->admin, ['admin:access']);
        $this->deleteJson("/api/admin/orders/{$order->id}")
            ->assertStatus(422)
            ->assertSee('amendment history');

        // Database FK RESTRICT prevents forceDelete() removal of orders with amendments
        $fkWasEnabled = (int) (DB::selectOne('SELECT @@FOREIGN_KEY_CHECKS AS fk')->fk ?? 1) === 1;
        Schema::enableForeignKeyConstraints();
        try {
            DB::table('orders')->where('id', $order->id)->delete();
            $this->fail('Expected QueryException from RESTRICT FK on order_amendments.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        } finally {
            if (!$fkWasEnabled) {
                Schema::disableForeignKeyConstraints();
            }
        }

        // Extended inventory_movements enum accepts amendment movement types cleanly
        $m = InventoryMovement::create([
            'product_id' => $this->product->id,
            'movement_type' => 'amendment_consume',
            'quantity' => -1,
            'unit_cost' => 200.00,
            'total_cost' => 200.00,
            'balance_after' => 24,
            'reference_type' => 'OrderAmendment',
            'reference_id' => $amdNumber,
            'user_id' => $this->admin->id,
            'notes' => 'Phase 1 enum schema test',
        ]);
        $this->assertSame('amendment_consume', $m->movement_type);
    }
}
