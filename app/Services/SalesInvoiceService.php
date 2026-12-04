<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SalesInvoice;
use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Authoritative service governing the Order -> SalesInvoice lifecycle:
 * idempotent issuance, draft creation, immutable snapshotting, and cancellation preservation.
 */
class SalesInvoiceService
{
    public function issueForOrder(Order $order, ?int $issuedByUserId = null): SalesInvoice
    {
        $order->loadMissing(['items.product', 'items.variant']);

        try {
            return DB::transaction(function () use ($order, $issuedByUserId) {
                $existing = SalesInvoice::where('order_id', $order->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if ($existing->status === SalesInvoice::STATUS_DRAFT) {
                        return $this->issueDraftInternal($existing, $order, $issuedByUserId);
                    }

                    return $existing->loadMissing('items');
                }

                $isCancelledOrder = $order->order_status === 'cancelled';
                $invoiceNumber = DocumentSequenceService::nextInvoiceNumber();

                $invoice = SalesInvoice::create([
                    'invoice_number' => $invoiceNumber,
                    'order_id' => $order->id,
                    'status' => $isCancelledOrder ? SalesInvoice::STATUS_CANCELLED : SalesInvoice::STATUS_ISSUED,
                    'order_number_snapshot' => $order->order_number,
                    'order_source' => $order->order_source ?? 'online',
                    'customer_name' => $order->customer_name,
                    'customer_email' => $order->customer_email,
                    'customer_phone' => $order->customer_phone,
                    'shipping_address' => $order->shipping_address,
                    'billing_address' => $order->billing_address ?? $order->shipping_address,
                    'subtotal' => (float) $order->subtotal,
                    'discount_amount' => (float) $order->discount_amount,
                    'tax_amount' => (float) $order->tax_amount,
                    'shipping_amount' => (float) $order->shipping_amount,
                    'total_amount' => (float) $order->total_amount,
                    'currency' => 'BDT',
                    'payment_status_snapshot' => $order->payment_status ?? 'pending',
                    'payment_method' => $order->payment_method,
                    'issued_at' => now(),
                    'issued_by_user_id' => $issuedByUserId ?? $order->cashier_user_id ?? $order->user_id,
                    'cancelled_at' => $isCancelledOrder ? now() : null,
                    'void_reason' => $isCancelledOrder ? 'Order cancelled before/at issuance' : null,
                    'notes' => $order->notes,
                ]);

                $this->snapshotItems($invoice, $order);

                return $invoice->load('items');
            });
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $winner = SalesInvoice::with('items')->where('order_id', $order->id)->first();
                if ($winner) {
                    return $winner;
                }
            }
            throw $e;
        }
    }

    public function getOrIssueForOrder(Order $order, ?int $actorUserId = null): SalesInvoice
    {
        $existing = SalesInvoice::with('items')->where('order_id', $order->id)->first();
        if ($existing) {
            return $existing;
        }

        return $this->issueForOrder($order, $actorUserId);
    }

    /**
     * Idempotently backfill persisted SalesInvoices for legacy un-invoiced orders
     * (including cancelled and soft-deleted historical orders) without creating duplicates.
     *
     * @param array<int>|null $orderIds Optional scoped order IDs to target
     * @return array{created: int, skipped: int}
     */
    public function backfillMissingInvoices(?array $orderIds = null): array
    {
        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($orderIds, &$created, &$skipped) {
            $query = Order::withTrashed()->with('items')->orderBy('id');
            if ($orderIds !== null) {
                $query->whereIn('id', $orderIds);
            }

            foreach ($query->lockForUpdate()->get() as $order) {
                if (SalesInvoice::where('order_id', $order->id)->lockForUpdate()->exists()) {
                    $skipped++;
                    continue;
                }

                $isCancelled = ($order->order_status === 'cancelled') || ($order->deleted_at !== null);
                $candidateNumber = 'INV-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
                $invoiceNumber = SalesInvoice::where('invoice_number', $candidateNumber)->exists()
                    ? DocumentSequenceService::nextInvoiceNumber()
                    : $candidateNumber;

                $invoice = SalesInvoice::create([
                    'invoice_number' => $invoiceNumber,
                    'order_id' => $order->id,
                    'status' => $isCancelled ? SalesInvoice::STATUS_CANCELLED : SalesInvoice::STATUS_ISSUED,
                    'order_number_snapshot' => $order->order_number,
                    'order_source' => $order->order_source ?? 'online',
                    'customer_name' => $order->customer_name ?? 'Customer',
                    'customer_email' => $order->customer_email,
                    'customer_phone' => $order->customer_phone,
                    'shipping_address' => $order->shipping_address,
                    'billing_address' => $order->billing_address ?? $order->shipping_address,
                    'subtotal' => (float) ($order->subtotal ?? 0),
                    'discount_amount' => (float) ($order->discount_amount ?? 0),
                    'tax_amount' => (float) ($order->tax_amount ?? 0),
                    'shipping_amount' => (float) ($order->shipping_amount ?? 0),
                    'total_amount' => (float) ($order->total_amount ?? 0),
                    'currency' => 'BDT',
                    'payment_status_snapshot' => $order->payment_status ?? 'pending',
                    'payment_method' => $order->payment_method,
                    'issued_at' => $order->created_at ?? now(),
                    'issued_by_user_id' => $order->cashier_user_id ?? $order->user_id,
                    'cancelled_at' => $isCancelled ? ($order->deleted_at ?? $order->updated_at ?? now()) : null,
                    'void_reason' => $isCancelled ? 'Preserved historical cancelled/archived order state' : null,
                    'notes' => $order->notes,
                    'metadata' => ['backfilled' => true],
                ]);

                $this->snapshotItems($invoice, $order);
                $created++;
            }
        });

        return ['created' => $created, 'skipped' => $skipped];
    }

    public function createDraftForOrder(Order $order, ?int $createdByUserId = null): SalesInvoice
    {
        $order->loadMissing(['items.product', 'items.variant']);

        return DB::transaction(function () use ($order, $createdByUserId) {
            $existing = SalesInvoice::with('items')
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            $invoice = SalesInvoice::create([
                'invoice_number' => null,
                'order_id' => $order->id,
                'status' => SalesInvoice::STATUS_DRAFT,
                'order_number_snapshot' => $order->order_number,
                'order_source' => $order->order_source ?? 'online',
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'customer_phone' => $order->customer_phone,
                'shipping_address' => $order->shipping_address,
                'billing_address' => $order->billing_address ?? $order->shipping_address,
                'subtotal' => (float) $order->subtotal,
                'discount_amount' => (float) $order->discount_amount,
                'tax_amount' => (float) $order->tax_amount,
                'shipping_amount' => (float) $order->shipping_amount,
                'total_amount' => (float) $order->total_amount,
                'currency' => 'BDT',
                'payment_status_snapshot' => $order->payment_status ?? 'pending',
                'payment_method' => $order->payment_method,
                'issued_at' => null,
                'issued_by_user_id' => $createdByUserId ?? $order->cashier_user_id ?? $order->user_id,
                'notes' => $order->notes,
            ]);

            $this->snapshotItems($invoice, $order);

            return $invoice->load('items');
        });
    }

    public function issueDraft(SalesInvoice $invoice, ?int $issuedByUserId = null): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $issuedByUserId) {
            $locked = SalesInvoice::where('id', $invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SalesInvoice::STATUS_ISSUED) {
                return $locked->loadMissing('items');
            }

            if ($locked->status !== SalesInvoice::STATUS_DRAFT) {
                throw new LogicException("Only draft invoices can be issued (current status: '{$locked->status}').");
            }

            $order = $locked->order()->with(['items.product', 'items.variant'])->first();

            return $this->issueDraftInternal($locked, $order, $issuedByUserId);
        });
    }

    public function cancelForOrder(Order $order, ?string $reason = null): ?SalesInvoice
    {
        return DB::transaction(function () use ($order, $reason) {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->first();
            $invoice = SalesInvoice::where('order_id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                return null;
            }

            if (in_array($invoice->status, [SalesInvoice::STATUS_CANCELLED, SalesInvoice::STATUS_VOID], true)) {
                return $invoice;
            }

            if ($lockedOrder && in_array($lockedOrder->order_status, ['delivered', 'returned', 'refunded'], true)) {
                throw new LogicException(
                    "Issued invoice #{$invoice->invoice_number} cannot be cancelled because Order #{$lockedOrder->order_number} is '{$lockedOrder->order_status}'."
                );
            }

            $invoice->status = SalesInvoice::STATUS_CANCELLED;
            $invoice->cancelled_at = now();
            $invoice->void_reason = $reason ?: 'Originating order cancelled';
            $invoice->save();

            return $invoice;
        });
    }

    public function syncPaymentStatusSnapshot(Order $order): void
    {
        SalesInvoice::where('order_id', $order->id)
            ->update(['payment_status_snapshot' => $order->payment_status]);
    }

    /**
     * Format a persisted SalesInvoice (plus immutable order snapshot items/metadata) into API response JSON.
     */
    public function buildInvoicePayload(Order $order, SalesInvoice $invoice): array
    {
        $order->loadMissing([
            'items.product',
            'items.variant',
            'user',
            'cashierUser',
            'posRegisterSession.posRegister',
            'latestShipment',
        ]);
        $invoice->loadMissing('items');

        $brandName = Setting::get('store_brand_name', Setting::get('store_name', 'Store'));
        $brandLogo = Setting::get('store_brand_logo', '');
        $brandTagline = Setting::get('store_brand_tagline', '');
        $contactRaw = Setting::get('business_contact', []);
        $contact = is_array($contactRaw) ? $contactRaw : (json_decode((string) $contactRaw, true) ?: []);

        $companyAddress = $contact['warehouse_address'] ?? Setting::get('store_address', '');
        $companyPhone = $contact['hotline'] ?? Setting::get('store_phone', '');
        $companyEmail = $contact['support_email'] ?? Setting::get('store_email', '');
        $companyWebsite = Setting::get('store_website', config('app.url', ''));
        $companyTax = Setting::get('store_tax_number', Setting::get('tax_number', ''));

        $trackingCode = $order->tracking_code
            ?: ($order->latestShipment?->tracking_code
                ?: ($order->latestShipment?->consignment_id ?: ($invoice->order_number_snapshot ?: $order->order_number)));
        $carrier = $order->carrier ?: ($order->latestShipment?->provider ?? null);

        $issueDate = $invoice->issued_at ?? $order->created_at ?? now();
        $snapshotItems = $invoice->items->count() > 0
            ? $invoice->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'sku' => $item->sku ?? 'N/A',
                    'name' => $item->product_name ?? 'Hardware Item',
                    'variant' => $item->variant_name ?? null,
                    'variant_attributes' => $item->variant_attributes ?? null,
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'discount_amount' => (float) $item->discount_amount,
                    'total_price' => (float) $item->total_price,
                ];
            })
            : $order->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'sku' => $item->product_sku ?? $item->product?->sku ?? 'N/A',
                    'name' => $item->product_name ?? $item->product?->name ?? 'Hardware Item',
                    'variant' => $item->variant_name ?? $item->variant?->name ?? null,
                    'variant_attributes' => $item->variant_attributes ?? $item->variant?->variant_attributes ?? null,
                    'quantity' => $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'discount_amount' => (float) $item->discount_amount,
                    'total_price' => (float) $item->total_price,
                ];
            });

        $summary = app(RefundAdjustmentService::class)->buildOrderFinancialSummary($order);
        $invoiceTotal = round((float) $invoice->total_amount, 2);

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_status' => $invoice->status,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'order_id' => $order->id,
            'order_number' => $invoice->order_number_snapshot ?: $order->order_number,
            'order_source' => $invoice->order_source ?? $order->order_source ?? 'online',
            'issue_date' => $issueDate->toFormattedDateString(),
            'issue_timestamp' => $issueDate->format('Y-m-d H:i:s'),
            'payment_status' => $invoice->payment_status_snapshot ?: $order->payment_status,
            'payment_method' => $invoice->payment_method ?: $order->payment_method,
            'order_status' => $order->order_status,
            'carrier' => $carrier,
            'tracking_code' => $trackingCode,
            'tracking_id' => $trackingCode,
            'shipping_method' => $order->shipping_method,
            'company' => [
                'name' => $brandName ?: ($contact['legal_name'] ?? 'Store'),
                'logo' => $brandLogo ?: null,
                'tagline' => $brandTagline,
                'address' => $companyAddress,
                'tax_number' => $companyTax,
                'phone' => $companyPhone,
                'email' => $companyEmail,
                'website' => $companyWebsite,
            ],
            'customer' => [
                'name' => $invoice->customer_name ?: $order->customer_name,
                'email' => $invoice->customer_email ?: $order->customer_email,
                'phone' => $invoice->customer_phone ?: $order->customer_phone,
                'shipping_address' => $invoice->shipping_address ?: $order->shipping_address,
                'billing_address' => $invoice->billing_address ?: $order->billing_address,
            ],
            'terminal' => [
                'register_name' => $order->posRegisterSession?->posRegister?->name ?? 'Online Checkout Gateway',
                'cashier_name' => $order->cashierUser?->name ?? 'Automated Web Store',
                'session_id' => $order->pos_register_session_id,
            ],
            'items' => $snapshotItems,
            'financials' => [
                'subtotal' => (float) $invoice->subtotal,
                'discount_amount' => (float) $invoice->discount_amount,
                'shipping_discount_amount' => $summary['shipping_discount_amount'],
                'tax_amount' => (float) $invoice->tax_amount,
                'shipping_amount' => (float) $invoice->shipping_amount,
                'store_credit_amount' => $summary['store_credit_amount'],
                'gross_total' => round($invoiceTotal + $summary['store_credit_amount'], 2),
                'total_amount' => $invoiceTotal,
                'non_cash_credited_amount' => $summary['non_cash_credited_amount'],
                'effective_collectible_total' => max(0.00, round($invoiceTotal - $summary['non_cash_credited_amount'], 2)),
                'paid_amount' => $summary['paid_amount'],
                'refunded_amount' => $summary['refunded_amount'],
                'outstanding_balance' => $summary['outstanding_balance'],
                'cash_received' => (float) $order->cash_received,
                'change_returned' => (float) $order->change_returned,
                'payment_transaction_id' => $order->payment_transaction_id,
            ],
            'notes' => $invoice->notes ?? $order->notes,
        ];
    }

    private function issueDraftInternal(SalesInvoice $draft, ?Order $order, ?int $issuedByUserId): SalesInvoice
    {
        $invoiceNumber = $draft->invoice_number ?: DocumentSequenceService::nextInvoiceNumber();

        if ($order) {
            $draft->order_number_snapshot = $order->order_number;
            $draft->customer_name = $order->customer_name;
            $draft->customer_email = $order->customer_email;
            $draft->customer_phone = $order->customer_phone;
            $draft->shipping_address = $order->shipping_address;
            $draft->billing_address = $order->billing_address ?? $order->shipping_address;
            $draft->subtotal = (float) $order->subtotal;
            $draft->discount_amount = (float) $order->discount_amount;
            $draft->tax_amount = (float) $order->tax_amount;
            $draft->shipping_amount = (float) $order->shipping_amount;
            $draft->total_amount = (float) $order->total_amount;
            $draft->payment_status_snapshot = $order->payment_status ?? 'pending';
            $draft->payment_method = $order->payment_method;
        }

        $draft->invoice_number = $invoiceNumber;
        $draft->status = SalesInvoice::STATUS_ISSUED;
        $draft->issued_at = now();
        if ($issuedByUserId) {
            $draft->issued_by_user_id = $issuedByUserId;
        }
        $draft->save();

        if ($order) {
            $draft->items()->delete();
            $this->snapshotItems($draft, $order);
        }

        return $draft->load('items');
    }

    private function snapshotItems(SalesInvoice $invoice, Order $order): void
    {
        foreach ($order->items as $item) {
            $invoice->items()->create([
                'order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $item->variant_id,
                'sku' => $item->product_sku ?? $item->product?->sku ?? 'N/A',
                'product_name' => $item->product_name ?? $item->product?->name ?? 'Hardware Item',
                'variant_name' => $item->variant_name ?? $item->variant?->name,
                'variant_attributes' => $item->variant_attributes ?? $item->variant?->variant_attributes,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount_amount' => (float) ($item->discount_amount ?? 0),
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'total_price' => (float) $item->total_price,
            ]);
        }
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? '';
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' || $driverCode === 1062 || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
