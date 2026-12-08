<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\PosCashMovement;
use App\Models\PosRegisterSession;
use App\Models\RefundAdjustment;
use App\Models\StoreCreditAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RefundAdjustmentService
{
    public const APPROVAL_THRESHOLD_BDT = 5000.00;

    /**
     * Authoritative real-time calculation of monetary refundable vs non-cash AR adjustable limits.
     *
     * @return array{
     *   order_total: float,
     *   effective_collectible_total: float,
     *   effective_paid: float,
     *   already_refunded: float,
     *   non_cash_credited: float,
     *   remaining_monetary_refundable: float,
     *   remaining_receivable_adjustable: float
     * }
     */
    public function calculateEligibility(Order $order): array
    {
        $orderTotal = round((float) $order->total_amount, 2);
        $nonCashCredited = round((float) ($order->non_cash_credited_amount ?? 0.00), 2);
        $effectiveCollectible = max(0.00, round($orderTotal - $nonCashCredited, 2));

        $totalPaid = (float) $order->paid_amount;
        $courierCollected = (float) ($order->amount_collected_courier ?? 0);
        $effectivePaid = max($totalPaid, $courierCollected);

        // Backward compatibility for historical orders marked paid without payment rows
        if (
            $effectivePaid <= 0
            && in_array($order->payment_status, ['paid', 'partially_refunded'], true)
            && !$order->payments()->where('status', 'completed')->exists()
        ) {
            $effectivePaid = $effectiveCollectible;
        }

        $effectivePaid = round($effectivePaid, 2);
        $amendmentSettled = round((float) $order->amendment_overpayment_settled_amount, 2);
        $appliedPaid = round(max(0.00, $effectivePaid - $amendmentSettled), 2);
        $alreadyRefunded = round((float) ($order->amount_refunded ?? 0.00), 2);
        $remainingMonetaryRefundable = round(max(0.00, $effectivePaid - $alreadyRefunded), 2);
        $remainingReceivableAdjustable = round(max(0.00, $effectiveCollectible - $appliedPaid), 2);

        return [
            'order_total' => $orderTotal,
            'effective_collectible_total' => $effectiveCollectible,
            'effective_paid' => $effectivePaid,
            'already_refunded' => $alreadyRefunded,
            'non_cash_credited' => $nonCashCredited,
            'remaining_monetary_refundable' => $remainingMonetaryRefundable,
            'remaining_receivable_adjustable' => $remainingReceivableAdjustable,
        ];
    }

    /**
     * Authoritative order-level financial settlement breakdown for Admin Order Detail & Invoice views.
     * Distinguishes Gross Order Value, Store Credit Applied, Net Collectible, Paid, Refunded, and Balance Due.
     *
     * @return array<string, float>
     */
    public function buildOrderFinancialSummary(Order $order): array
    {
        $order->loadMissing('items');
        $eligibility = $this->calculateEligibility($order);
        $subtotal = round((float) $order->subtotal, 2);
        $discountAmount = round((float) $order->discount_amount, 2);
        $manualDiscountAmount = round((float) ($order->manual_discount_amount ?? 0.00), 2);
        $promoDiscountAmount = round((float) ($order->promo_discount_amount ?? 0.00), 2);
        if ($promoDiscountAmount <= 0 && $manualDiscountAmount <= 0 && $discountAmount > 0) {
            $promoDiscountAmount = $discountAmount;
        }
        $orderManualDiscount = is_array($order->order_manual_discount) ? $order->order_manual_discount : null;
        $orderManualDiscountAmount = round((float) ($orderManualDiscount['amount'] ?? 0.00), 2);
        $itemManualDiscountAmount = round((float) $order->items->sum('manual_discount_amount'), 2);
        if ($itemManualDiscountAmount <= 0 && $manualDiscountAmount > $orderManualDiscountAmount) {
            $itemManualDiscountAmount = round(max(0.00, $manualDiscountAmount - $orderManualDiscountAmount), 2);
        }
        $additionalCharges = is_array($order->additional_charges) ? array_values($order->additional_charges) : [];
        $additionalChargesTotal = round((float) ($order->additional_charges_total ?? collect($additionalCharges)->sum(fn ($c) => (float) ($c['amount'] ?? 0.0))), 2);
        $taxableAdditionalChargesTotal = round((float) collect($additionalCharges)
            ->filter(fn ($c) => !empty($c['is_taxable']))
            ->sum(fn ($c) => (float) ($c['amount'] ?? 0.0)), 2);

        $shippingAmount = round((float) $order->shipping_amount, 2);
        $taxAmount = round((float) $order->tax_amount, 2);
        $storeCreditAmount = round((float) ($order->store_credit_amount ?? 0.00), 2);
        $netTotal = $eligibility['order_total'];
        $grossTotal = round($netTotal + $storeCreditAmount, 2);

        $shippingDiscountAmount = 0.00;
        if (!empty($order->promotion_discount_details) && is_array($order->promotion_discount_details)) {
            foreach ($order->promotion_discount_details as $pdd) {
                if (($pdd['discount_type'] ?? '') === 'free_shipping') {
                    $shippingDiscountAmount += (float) ($pdd['discount_amount'] ?? 0.00);
                }
            }
        }
        $shippingDiscountAmount = round($shippingDiscountAmount, 2);

        $isClosedWithoutCollection = in_array($order->order_status, ['cancelled', 'refunded'], true)
            || $order->payment_status === 'refunded';

        $outstandingBalance = $isClosedWithoutCollection
            ? 0.00
            : $eligibility['remaining_receivable_adjustable'];

        $paidAmount = $eligibility['effective_paid'];
        $refundedAmount = $eligibility['already_refunded'];

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'promo_discount_amount' => $promoDiscountAmount,
            'manual_discount_amount' => $manualDiscountAmount,
            'item_manual_discount_amount' => $itemManualDiscountAmount,
            'order_manual_discount_amount' => $orderManualDiscountAmount,
            'order_manual_discount' => $orderManualDiscount,
            'additional_charges_total' => $additionalChargesTotal,
            'taxable_additional_charges_total' => $taxableAdditionalChargesTotal,
            'additional_charges' => $additionalCharges,
            'shipping_discount_amount' => $shippingDiscountAmount,
            'shipping_amount' => $shippingAmount,
            'tax_amount' => $taxAmount,
            'store_credit_amount' => $storeCreditAmount,
            'gross_total' => $grossTotal,
            'net_total' => $netTotal,
            'total_amount' => $netTotal,
            'non_cash_credited_amount' => $eligibility['non_cash_credited'],
            'effective_collectible_total' => $eligibility['effective_collectible_total'],
            'paid_amount' => $paidAmount,
            'refunded_amount' => $refundedAmount,
            'net_collected_amount' => round($paidAmount - $refundedAmount, 2),
            'outstanding_balance' => $outstandingBalance,
            'remaining_monetary_refundable' => $eligibility['remaining_monetary_refundable'],
            'remaining_receivable_adjustable' => $eligibility['remaining_receivable_adjustable'],
        ];
    }

    /**
     * Create a Draft or Pending-Approval RefundAdjustment document.
     */
    public function createDraft(Order $order, array $data, ?User $actor = null): RefundAdjustment
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->with(['salesInvoice', 'items'])->firstOrFail();

            $category = (string) $data['category'];
            $channel = strtolower((string) $data['settlement_channel']);

            if ($lockedOrder->order_status === 'cancelled' && $channel === 'receivable_credit') {
                throw new InvalidArgumentException("Cannot issue a receivable waiver on cancelled Order #{$lockedOrder->order_number}.");
            }

            $amount = round((float) ($data['adjustment_amount'] ?? 0), 2);
            if ($amount <= 0) {
                throw new InvalidArgumentException('Adjustment amount must be greater than zero.');
            }

            $orderReturn = null;
            if (!empty($data['order_return_id'])) {
                $orderReturn = OrderReturn::where('id', (int) $data['order_return_id'])
                    ->where('order_id', $lockedOrder->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($orderReturn->status === 'cancelled') {
                    throw new InvalidArgumentException("Return #{$orderReturn->return_number} is cancelled and cannot back an adjustment.");
                }
            }

            $eligibility = $this->calculateEligibility($lockedOrder);
            $this->assertChannelAndCap($lockedOrder, $eligibility, $category, $channel, $amount);

            $needsApproval = $this->requiresSeparateApproval($actor, $amount, $channel, !empty($data['submit_for_approval']));
            $status = $needsApproval ? 'pending_approval' : 'draft';

            $adjustmentNumber = DocumentSequenceService::nextAdjustmentNumber();
            $invoice = $lockedOrder->salesInvoice;

            $adjustment = RefundAdjustment::create([
                'adjustment_number' => $adjustmentNumber,
                'status' => $status,
                'category' => $category,
                'settlement_channel' => $channel,
                'order_id' => $lockedOrder->id,
                'sales_invoice_id' => $invoice?->id,
                'order_return_id' => $orderReturn?->id,
                'customer_id' => $orderReturn?->customer_id ?? $lockedOrder->user_id,
                'order_number_snapshot' => $lockedOrder->order_number,
                'invoice_number_snapshot' => $invoice?->invoice_number,
                'order_total_snapshot' => (float) $lockedOrder->total_amount,
                'eligible_balance_snapshot' => $channel === 'receivable_credit'
                    ? $eligibility['remaining_receivable_adjustable']
                    : $eligibility['remaining_monetary_refundable'],
                'adjustment_amount' => $amount,
                'currency' => 'BDT',
                'inventory_restocked' => !empty($data['restock']),
                'reason' => trim((string) $data['reason']),
                'internal_notes' => $data['internal_notes'] ?? null,
                'created_by_user_id' => $actor?->id,
            ]);

            if (!empty($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $row) {
                    $lineAmt = round((float) ($row['amount'] ?? 0), 2);
                    if ($lineAmt <= 0) {
                        continue;
                    }
                    $orderItem = !empty($row['order_item_id'])
                        ? OrderItem::where('id', (int) $row['order_item_id'])->where('order_id', $lockedOrder->id)->first()
                        : null;
                    $returnItem = (!empty($row['order_return_item_id']) && $orderReturn)
                        ? OrderReturnItem::where('id', (int) $row['order_return_item_id'])->where('order_return_id', $orderReturn->id)->first()
                        : null;

                    $adjustment->items()->create([
                        'order_item_id' => $orderItem?->id,
                        'order_return_item_id' => $returnItem?->id,
                        'product_name_snapshot' => $row['product_name_snapshot'] ?? $orderItem?->product_name ?? 'Order Line Adjustment',
                        'quantity' => max(0, (int) ($row['quantity'] ?? 0)),
                        'amount' => $lineAmt,
                        'memo' => $row['memo'] ?? null,
                    ]);
                }
            }

            AuditLog::log(
                $actor,
                'refund_adjustment.created',
                'RefundAdjustment',
                $adjustment->id,
                "Created {$adjustment->adjustment_number} ({$status}) for Order #{$lockedOrder->order_number}: ৳{$amount} via {$channel}."
            );

            return $adjustment->fresh(['items', 'order.salesInvoice', 'orderReturn', 'customer']);
        });
    }

    /**
     * Atomically issue a Draft or Pending-Approval RefundAdjustment.
     * Enforces locks, caps, OrderPayment / StoreCredit / GL 2020/4095/4030 / AR updates, and invoice snapshot sync.
     */
    public function issue(RefundAdjustment $adjustment, ?User $actor = null, array $options = []): RefundAdjustment
    {
        $issued = DB::transaction(function () use ($adjustment, $actor, $options) {
            $lockedAdj = RefundAdjustment::where('id', $adjustment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdj->status === 'issued') {
                return $lockedAdj->fresh(['items', 'order.salesInvoice', 'orderReturn', 'orderPayment', 'storeCreditTransaction', 'journalEntry']);
            }

            if (!in_array($lockedAdj->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException("Adjustment #{$lockedAdj->adjustment_number} cannot be issued from status '{$lockedAdj->status}'.");
            }

            $order = Order::where('id', $lockedAdj->order_id)->lockForUpdate()->with(['items', 'user', 'salesInvoice'])->firstOrFail();

            $amount = round((float) $lockedAdj->adjustment_amount, 2);
            $channel = strtolower((string) $lockedAdj->settlement_channel);

            if ($order->order_status === 'cancelled' && $channel === 'receivable_credit') {
                throw new InvalidArgumentException("Cannot issue a receivable waiver for cancelled Order #{$order->order_number}.");
            }

            $orderReturn = $lockedAdj->order_return_id
                ? OrderReturn::where('id', $lockedAdj->order_return_id)->lockForUpdate()->first()
                : null;
            if ($orderReturn && $orderReturn->status === 'cancelled') {
                throw new InvalidArgumentException("Linked Return #{$orderReturn->return_number} has been cancelled.");
            }
            $eligibility = $this->calculateEligibility($order);
            $this->assertChannelAndCap($order, $eligibility, (string) $lockedAdj->category, $channel, $amount);

            $restockedCost = round((float) ($options['restocked_cost'] ?? 0.00), 2);
            if (
                $restockedCost <= 0
                && !empty($options['perform_restock'])
                && !in_array($order->order_status, ['cancelled', 'returned'], true)
            ) {
                $restockedCost = app(OrderReturnService::class)->restoreOrderInventory($order, 'refund_adjustment', $actor);
            }

            $refundPayment = null;
            $storeCreditTx = null;
            $restoredOrderCredit = 0.00;

            if ($channel === 'receivable_credit') {
                $newNonCash = round((float) ($order->non_cash_credited_amount ?? 0.00) + $amount, 2);
                $order->update(['non_cash_credited_amount' => $newNonCash]);
                $order->recalculatePaymentStatus();
            } else {
                // Monetary or Store Credit Settlement
                if ($channel === 'store_credit') {
                    $customer = $lockedAdj->customer ?? $order->user;
                    if (!$customer) {
                        throw new InvalidArgumentException('Store credit adjustments require a registered customer account.');
                    }

                    $storeCreditTx = StoreCreditService::credit(
                        $customer,
                        $amount,
                        "{$lockedAdj->adjustment_number} for Order #{$order->order_number}: {$lockedAdj->reason}",
                        'refund',
                        'RefundAdjustment',
                        (string) $lockedAdj->id,
                        $actor
                    );
                }

                // Record normalized OrderPayment refund voucher (Observer ignores type='refund')
                $refundPayment = $order->payments()->create([
                    'order_return_id' => $orderReturn?->id,
                    'payment_number' => OrderPayment::generatePaymentNumber(),
                    'payment_method' => $channel,
                    'provider' => 'manual',
                    'transaction_id' => $lockedAdj->adjustment_number,
                    'amount' => $amount,
                    'currency' => 'BDT',
                    'status' => 'completed',
                    'type' => 'refund',
                    'collected_at' => now(),
                    'notes' => "{$lockedAdj->adjustment_number} ({$lockedAdj->category}): {$lockedAdj->reason}",
                    'created_by_user_id' => $actor?->id ?? $lockedAdj->created_by_user_id,
                ]);

                $this->recordPosCashRefundMovementIfOpen($order, $amount, $channel, $lockedAdj->adjustment_number, $actor);

                $newTotalRefunded = round($eligibility['already_refunded'] + $amount, 2);

                // Restore prior order store_credit_amount once on full monetary refund threshold (G-04 & D-02 parity)
                if (
                    !empty($order->store_credit_amount)
                    && (float) $order->store_credit_amount > 0
                    && $newTotalRefunded >= ($eligibility['effective_paid'] - 0.01)
                ) {
                    $restoreResult = StoreCreditService::refundOrderCreditWithTransaction(
                        $order,
                        "{$lockedAdj->adjustment_number}: {$lockedAdj->reason}",
                        null,
                        $actor
                    );
                    $restoredOrderCredit = (float) ($restoreResult['amount'] ?? 0.00);
                    if ($storeCreditTx === null && !empty($restoreResult['transaction'])) {
                        $storeCreditTx = $restoreResult['transaction'];
                    }
                }

                $orderUpdates = ['amount_refunded' => $newTotalRefunded];
                if ($orderReturn && $orderReturn->return_type === 'rto') {
                    $orderUpdates['order_status'] = 'returned';
                } elseif (
                    $lockedAdj->category === 'direct_refund'
                    && $newTotalRefunded >= $eligibility['effective_paid']
                    && !in_array($order->order_status, ['cancelled', 'returned'], true)
                ) {
                    $orderUpdates['order_status'] = 'refunded';
                } elseif (
                    $lockedAdj->category === 'return_refund'
                    && $newTotalRefunded >= (float) $order->total_amount
                ) {
                    $orderUpdates['order_status'] = 'returned';
                }

                $order->update($orderUpdates);
                $order->recalculatePaymentStatus();
            }

            if ($orderReturn) {
                $qcCompleted = ($orderReturn->inspection_status !== 'pending' && !empty($orderReturn->inspected_at));
                $retStatus = $qcCompleted ? 'resolved' : 'received';
                $retRefundStatus = ($channel === 'store_credit') ? 'store_credit_issued' : 'processed';

                $priorIssuedReturnRefunds = (float) RefundAdjustment::where('order_return_id', $orderReturn->id)
                    ->where('id', '!=', $lockedAdj->id)
                    ->where('status', 'issued')
                    ->where('settlement_channel', '!=', 'receivable_credit')
                    ->sum('adjustment_amount');
                $retCumulativeRefund = round($priorIssuedReturnRefunds + ($channel === 'receivable_credit' ? 0.00 : $amount), 2);

                $orderReturn->update([
                    'refund_amount' => $retCumulativeRefund > 0 ? $retCumulativeRefund : ($channel === 'receivable_credit' ? $orderReturn->refund_amount : $amount),
                    'refund_method' => in_array($orderReturn->refund_method, ['none', ''], true) ? ($channel === 'receivable_credit' ? 'none' : $channel) : $orderReturn->refund_method,
                    'refund_status' => in_array($orderReturn->refund_status, ['none', 'pending', 'not_required'], true)
                        ? ($channel === 'receivable_credit' ? 'not_required' : $retRefundStatus)
                        : $orderReturn->refund_status,
                    'status' => $retStatus,
                    'resolved_at' => $qcCompleted ? ($orderReturn->resolved_at ?? now()) : null,
                ]);
                $order->update(['return_status' => $retStatus]);
            }

            app(SalesInvoiceService::class)->syncPaymentStatusSnapshot($order);

            // Post single authoritative double-entry JournalEntry
            $jeMeta = [
                'restored_order_credit' => $restoredOrderCredit,
            ];
            if (!empty($options['legacy_je_type'])) {
                $legacyType = (string) $options['legacy_je_type'];
                $jeMeta = array_merge($jeMeta, [
                    'reference_type' => $legacyType,
                    'reference_id' => $options['legacy_je_id'] ?? $lockedAdj->id,
                    'reference_number' => $legacyType === 'OrderRefund'
                        ? ($refundPayment?->payment_number ?: $lockedAdj->adjustment_number)
                        : ($options['legacy_je_number'] ?? $lockedAdj->adjustment_number),
                    'idempotency_key' => $legacyType === 'OrderRefund' && $refundPayment
                        ? "OREF-PAY-{$refundPayment->id}"
                        : ($options['legacy_idem_key'] ?? "RADJ-{$lockedAdj->id}"),
                ]);
            }
            $journalEntry = AccountingService::postRefundAdjustment($lockedAdj, $restockedCost, $actor, $jeMeta);

            $lockedAdj->update([
                'status' => 'issued',
                'approved_by_user_id' => $lockedAdj->approved_by_user_id ?? $actor?->id,
                'issued_by_user_id' => $actor?->id,
                'issued_at' => now(),
                'eligible_balance_snapshot' => $channel === 'receivable_credit'
                    ? $eligibility['remaining_receivable_adjustable']
                    : $eligibility['remaining_monetary_refundable'],
                'order_payment_id' => $refundPayment?->id,
                'store_credit_transaction_id' => $storeCreditTx?->id,
                'journal_entry_id' => $journalEntry?->id,
                'inventory_restocked' => $lockedAdj->inventory_restocked || ($restockedCost > 0),
            ]);

            OrderTimelineService::recordEvent(
                order: $order,
                eventType: 'accounting_adjusted',
                title: "Adjustment Issued ({$lockedAdj->adjustment_number}: ৳" . number_format($amount, 2) . ")",
                description: ucfirst(str_replace('_', ' ', (string) $lockedAdj->category)) . " via {$channel}. Reason: {$lockedAdj->reason}",
                actorName: $actor?->name ?? 'System',
                iconType: 'dollar',
                metadata: [
                    'adjustment_number' => $lockedAdj->adjustment_number,
                    'category' => $lockedAdj->category,
                    'settlement_channel' => $channel,
                    'amount' => $amount,
                ]
            );

            AuditLog::log(
                $actor,
                'refund_adjustment.issued',
                'RefundAdjustment',
                $lockedAdj->id,
                "Issued {$lockedAdj->adjustment_number} of ৳{$amount} via {$channel} on Order #{$order->order_number}."
            );

            return $lockedAdj->fresh(['items', 'order.salesInvoice', 'orderReturn', 'orderPayment', 'storeCreditTransaction', 'journalEntry']);
        });

        $this->enqueueRealizedRefundIfEligible($issued);

        return $issued;
    }

    /**
     * Emit GA4 Measurement Protocol `refund` strictly for genuinely issued monetary or store-credit
     * refunds with verified underlying cash/wallet settlement; excludes receivable_credit waivers and reversals.
     */
    private function enqueueRealizedRefundIfEligible(RefundAdjustment $adjustment): void
    {
        if (
            $adjustment->status !== 'issued'
            || $adjustment->settlement_channel === 'receivable_credit'
            || (float) ($adjustment->adjustment_amount ?? 0) <= 0
        ) {
            return;
        }

        $hasRealizedSettlement = $adjustment->settlement_channel === 'store_credit'
            ? ($adjustment->store_credit_transaction_id !== null)
            : ($adjustment->order_payment_id !== null);

        if (!$hasRealizedSettlement) {
            return;
        }

        \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($adjustment) {
            $freshAdj = RefundAdjustment::with(['items', 'order.items'])->find($adjustment->id);
            if (
                !$freshAdj
                || $freshAdj->status !== 'issued'
                || $freshAdj->settlement_channel === 'receivable_credit'
                || !$freshAdj->order
            ) {
                return;
            }

            $amount = round((float) $freshAdj->adjustment_amount, 2);
            $context = [
                'value' => $amount,
                'refund_adjustment_id' => $freshAdj->id,
                'order_return_id' => $freshAdj->order_return_id,
                'include_items' => false,
            ];

            // Include exact item lines ONLY for full item-linked return refunds whose line sum matches the adjustment total
            if ($freshAdj->category === 'return_refund' && $freshAdj->items->isNotEmpty()) {
                $lineSum = round((float) $freshAdj->items->sum('line_total'), 2);
                if (abs($lineSum - $amount) < 0.01) {
                    $context['include_items'] = true;
                    $context['items'] = $freshAdj->items->map(fn ($item, $idx) => [
                        'item_id' => (string) ($item->product_id ?? $item->order_item_id ?? $item->id),
                        'item_name' => substr((string) ($item->product_name ?: 'Product'), 0, 100),
                        'price' => round((float) ($item->unit_price ?? 0), 2),
                        'quantity' => max(1, (int) ($item->quantity ?? 1)),
                        'index' => $idx + 1,
                    ])->values()->all();
                }
            }

            app(\App\Services\Tracking\ConversionDispatcherService::class)->enqueueOrderEvent(
                $freshAdj->order,
                \App\Models\ConversionDispatch::EVENT_REFUND,
                $context
            );
        });
    }

    /**
     * Convenience helper for creating and immediately issuing an adjustment inside a single transaction.
     */
    public function createAndIssue(Order $order, array $data, ?User $actor = null, array $issueOptions = []): RefundAdjustment
    {
        $issued = DB::transaction(function () use ($order, $data, $actor, $issueOptions) {
            $data['submit_for_approval'] = false;
            $draft = $this->createDraft($order, $data, $actor);

            if ($draft->status === 'pending_approval') {
                throw new InvalidArgumentException("Adjustment #{$draft->adjustment_number} requires finance manager approval before issuance.");
            }

            return $this->issue($draft, $actor, $issueOptions);
        });

        $this->enqueueRealizedRefundIfEligible($issued);

        return $issued;
    }

    /**
     * Reverse an issued RefundAdjustment atomically (compensating GL reversal, wallet clawback check, payment & order sync).
     */
    public function reverse(RefundAdjustment $adjustment, string $reason, ?User $actor = null): RefundAdjustment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('A reversal reason is required.');
        }

        return DB::transaction(function () use ($adjustment, $cleanReason, $actor) {
            $lockedAdj = RefundAdjustment::where('id', $adjustment->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdj->status === 'reversed') {
                return $lockedAdj->fresh(['items', 'order.salesInvoice', 'journalEntry', 'reversalJournalEntry']);
            }

            if ($lockedAdj->status !== 'issued') {
                throw new InvalidArgumentException("Only issued adjustments can be reversed (current status: '{$lockedAdj->status}').");
            }

            $order = Order::where('id', $lockedAdj->order_id)->lockForUpdate()->with('salesInvoice')->firstOrFail();
            $amount = round((float) $lockedAdj->adjustment_amount, 2);
            $channel = strtolower((string) $lockedAdj->settlement_channel);

            if ($channel !== 'receivable_credit' && $order->order_status === 'cancelled') {
                $ocancJe = \App\Models\JournalEntry::where('idempotency_key', "OCANC-{$order->id}")
                    ->where('is_reversed', false)
                    ->first();
                if ($ocancJe && $lockedAdj->journal_entry_id && $ocancJe->id > (int) $lockedAdj->journal_entry_id) {
                    throw new InvalidArgumentException(
                        "Cannot reverse {$lockedAdj->adjustment_number}: pre-delivery order cancellation ({$ocancJe->entry_number}) has already settled its contra-revenue against Customer Advances."
                    );
                }
            }

            $directWalletAmount = ($channel === 'store_credit') ? $amount : 0.00;
            $orderCreditClawback = 0.00;

            if ($channel !== 'receivable_credit' && $order->order_status !== 'cancelled' && (float) ($order->store_credit_amount ?? 0) > 0) {
                $prevRefunded = round((float) ($order->amount_refunded ?? 0.00), 2);
                $eligibility = $this->calculateEligibility($order);
                $newRefundedCheck = max(0.00, round($prevRefunded - $amount, 2));

                if (
                    $prevRefunded >= ($eligibility['effective_paid'] - 0.01)
                    && $newRefundedCheck < ($eligibility['effective_paid'] - 0.01)
                ) {
                    $orderCreditClawback = min(
                        round((float) $order->store_credit_amount, 2),
                        StoreCreditService::getNetRestoredOrderCredit($order)
                    );
                }
            }

            $totalWalletDebit = round($directWalletAmount + $orderCreditClawback, 2);
            if ($totalWalletDebit > 0) {
                $customer = $lockedAdj->customer ?? $order->user;
                if (!$customer) {
                    throw new InvalidArgumentException('Cannot reverse store-credit adjustment without a customer wallet owner.');
                }

                $account = StoreCreditAccount::where('user_id', $customer->id)->lockForUpdate()->first();
                if ($account && $account->is_frozen) {
                    throw new InvalidArgumentException(
                        "Cannot reverse {$lockedAdj->adjustment_number}: customer store-credit wallet is frozen."
                    );
                }
                if (!$account || (float) $account->balance + 0.001 < $totalWalletDebit) {
                    $avail = $account ? round((float) $account->balance, 2) : 0.00;
                    throw new InvalidArgumentException(
                        "Cannot reverse {$lockedAdj->adjustment_number}: customer has already consumed part/all of the store credit (Available: ৳{$avail}, Required: ৳{$totalWalletDebit})."
                    );
                }

                if ($directWalletAmount > 0) {
                    StoreCreditService::debit(
                        $customer,
                        $directWalletAmount,
                        "Reversal of {$lockedAdj->adjustment_number}: {$cleanReason}",
                        'RefundAdjustmentReversal',
                        (string) $lockedAdj->id,
                        $actor
                    );
                }
                if ($orderCreditClawback > 0) {
                    StoreCreditService::debit(
                        $customer,
                        $orderCreditClawback,
                        "Reversal of restored order store credit ({$lockedAdj->adjustment_number}): {$cleanReason}",
                        'OrderCreditReversal',
                        (string) $order->id,
                        $actor
                    );
                }
            }

            $reversalJe = null;
            if ($lockedAdj->journalEntry && !$lockedAdj->journalEntry->is_reversed) {
                $reversalJe = AccountingService::reverseJournalEntry(
                    $lockedAdj->journalEntry,
                    "Reversal of {$lockedAdj->adjustment_number}: {$cleanReason}",
                    $actor?->id
                );
            }

            if ($channel === 'receivable_credit') {
                $newNonCash = max(0.00, round((float) ($order->non_cash_credited_amount ?? 0.00) - $amount, 2));
                $order->update(['non_cash_credited_amount' => $newNonCash]);
            } else {
                if ($lockedAdj->order_payment_id) {
                    OrderPayment::where('id', $lockedAdj->order_payment_id)->update([
                        'status' => 'reversed',
                        'notes' => trim(($lockedAdj->orderPayment?->notes ? $lockedAdj->orderPayment->notes . ' | ' : '') . "REVERSED ({$lockedAdj->adjustment_number}): {$cleanReason}"),
                    ]);
                }

                $newRefunded = max(0.00, round((float) ($order->amount_refunded ?? 0.00) - $amount, 2));
                $updates = ['amount_refunded' => $newRefunded];
                if ($order->order_status === 'refunded' && $newRefunded < (float) $order->total_amount) {
                    $updates['order_status'] = 'delivered';
                }
                $order->update($updates);

                $this->reversePosCashRefundMovementIfOpen($order, $amount, $channel, $lockedAdj->adjustment_number, $actor);

                if ($lockedAdj->orderReturn) {
                    $ret = OrderReturn::where('id', $lockedAdj->orderReturn->id)->lockForUpdate()->first();
                    if ($ret) {
                        $remainingIssuedAdjs = RefundAdjustment::where('order_return_id', $ret->id)
                            ->where('id', '!=', $lockedAdj->id)
                            ->where('status', 'issued')
                            ->where('settlement_channel', '!=', 'receivable_credit')
                            ->orderByDesc('id')
                            ->get();

                        $remRetRefund = round((float) $remainingIssuedAdjs->sum('adjustment_amount'), 2);
                        $qcCompleted = ($ret->inspection_status !== 'pending' && !empty($ret->inspected_at));
                        $isReceived = !empty($ret->received_at);

                        if ($remRetRefund > 0) {
                            $latestRem = $remainingIssuedAdjs->first();
                            $remMethod = $latestRem ? strtolower((string) $latestRem->settlement_channel) : $ret->refund_method;
                            $remStatus = ($remMethod === 'store_credit') ? 'store_credit_issued' : 'processed';
                            $ret->update([
                                'refund_amount' => $remRetRefund,
                                'refund_method' => $remMethod,
                                'refund_status' => $remStatus,
                                'status' => $qcCompleted ? 'resolved' : ($isReceived ? 'received' : $ret->status),
                                'resolved_at' => $qcCompleted ? ($ret->resolved_at ?? now()) : null,
                            ]);
                        } else {
                            $preRefundStatus = $qcCompleted
                                ? 'qc_completed'
                                : ($isReceived
                                    ? 'received'
                                    : (in_array($ret->return_type, ['rto', 'failed_delivery'], true) ? 'in_transit' : 'initiated'));
                            $ret->update([
                                'refund_amount' => 0.00,
                                'refund_method' => 'none',
                                'refund_status' => 'pending',
                                'status' => $preRefundStatus,
                                'resolved_at' => null,
                            ]);
                        }

                        $order->update(['return_status' => $ret->status]);
                    }
                }
            }

            $order->recalculatePaymentStatus();
            app(SalesInvoiceService::class)->syncPaymentStatusSnapshot($order);

            $lockedAdj->update([
                'status' => 'reversed',
                'reversal_journal_entry_id' => $reversalJe?->id,
                'reversed_by_user_id' => $actor?->id,
                'reversed_at' => now(),
                'reversal_reason' => $cleanReason,
            ]);

            OrderTimelineService::recordEvent(
                order: $order,
                eventType: 'accounting_adjusted',
                title: "Adjustment Reversed ({$lockedAdj->adjustment_number})",
                description: "Reversed ৳" . number_format($amount, 2) . ". Reason: {$cleanReason}",
                actorName: $actor?->name ?? 'Finance Admin',
                iconType: 'x'
            );

            AuditLog::log(
                $actor,
                'refund_adjustment.reversed',
                'RefundAdjustment',
                $lockedAdj->id,
                "Reversed {$lockedAdj->adjustment_number} (৳{$amount}) on Order #{$order->order_number}: {$cleanReason}"
            );

            return $lockedAdj->fresh(['items', 'order.salesInvoice', 'journalEntry', 'reversalJournalEntry']);
        });
    }

    /**
     * Cancel an un-issued Draft or Pending-Approval adjustment (no accounting or wallet effect).
     */
    public function cancelDraft(RefundAdjustment $adjustment, string $reason, ?User $actor = null): RefundAdjustment
    {
        return DB::transaction(function () use ($adjustment, $reason, $actor) {
            $lockedAdj = RefundAdjustment::where('id', $adjustment->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedAdj->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException("Only draft or pending_approval adjustments can be cancelled (current status: '{$lockedAdj->status}').");
            }

            $lockedAdj->update([
                'status' => 'cancelled',
                'cancelled_by_user_id' => $actor?->id,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason) ?: 'Cancelled before issuance',
            ]);

            AuditLog::log(
                $actor,
                'refund_adjustment.cancelled',
                'RefundAdjustment',
                $lockedAdj->id,
                "Cancelled draft adjustment {$lockedAdj->adjustment_number}: {$lockedAdj->cancellation_reason}"
            );

            return $lockedAdj->fresh();
        });
    }

    private function assertChannelAndCap(Order $order, array $eligibility, string $category, string $channel, float $amount): void
    {
        if ($channel === 'receivable_credit') {
            if ($category === 'return_refund' || $category === 'direct_refund' || $category === 'store_credit_conversion') {
                throw new InvalidArgumentException("Category '{$category}' requires a monetary or store_credit settlement channel.");
            }
            if ($eligibility['remaining_receivable_adjustable'] <= 0) {
                throw new InvalidArgumentException("Order #{$order->order_number} has zero outstanding receivable balance to credit.");
            }
            if ($amount > ($eligibility['remaining_receivable_adjustable'] + 0.001)) {
                throw new InvalidArgumentException(
                    "Requested receivable credit (৳{$amount}) exceeds outstanding balance (৳{$eligibility['remaining_receivable_adjustable']})."
                );
            }
            return;
        }

        if ($category === 'receivable_adjustment') {
            throw new InvalidArgumentException("Category 'receivable_adjustment' must use settlement_channel='receivable_credit'.");
        }

        if ($category === 'store_credit_conversion' && $channel !== 'store_credit') {
            throw new InvalidArgumentException("Category 'store_credit_conversion' must use settlement_channel='store_credit'.");
        }

        if ($eligibility['effective_paid'] <= 0 && !in_array($order->payment_status, ['paid', 'partially_paid'], true)) {
            throw new InvalidArgumentException('Cannot issue a monetary or store-credit refund for an unpaid order. Use a non-cash receivable adjustment or collect payment first.');
        }

        if ($amount > ($eligibility['remaining_monetary_refundable'] + 0.001)) {
            throw new InvalidArgumentException(
                "Requested refund amount (৳{$amount}) exceeds remaining refundable balance (৳{$eligibility['remaining_monetary_refundable']})."
            );
        }

        if ($channel === 'store_credit' && !$order->user_id) {
            throw new InvalidArgumentException('Store credit adjustments require a registered customer account on the order.');
        }
    }

    private function requiresSeparateApproval(?User $actor, float $amount, string $channel, bool $submitFlag): bool
    {
        if ($submitFlag) {
            return true;
        }

        if (!$actor) {
            return false;
        }

        if ($actor->isSuperAdmin() || $actor->isAdmin() || $actor->hasPermission('accounting.manage') || $actor->hasPermission('finance.manage')) {
            return false;
        }

        return ($amount > self::APPROVAL_THRESHOLD_BDT) || ($channel === 'receivable_credit');
    }

    private function recordPosCashRefundMovementIfOpen(Order $order, float $amount, string $channel, string $adjNumber, ?User $actor = null): void
    {
        if ($order->order_source !== 'pos' || !$order->pos_register_session_id || $channel !== 'cash' || $amount <= 0) {
            return;
        }

        $session = PosRegisterSession::where('id', $order->pos_register_session_id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if ($session) {
            $session->increment('cash_refunds_amount', $amount);
            $session->recalculateExpectedCash();
            $session->save();

            PosCashMovement::create([
                'pos_register_session_id' => $session->id,
                'type' => 'cash_out',
                'amount' => $amount,
                'reason' => "POS cash refund ({$adjNumber}) on Order #{$order->order_number}",
                'user_id' => $actor?->id,
                'created_at' => now(),
            ]);
        }
    }

    private function reversePosCashRefundMovementIfOpen(Order $order, float $amount, string $channel, string $adjNumber, ?User $actor = null): void
    {
        if ($order->order_source !== 'pos' || !$order->pos_register_session_id || $channel !== 'cash' || $amount <= 0) {
            return;
        }

        $session = PosRegisterSession::where('id', $order->pos_register_session_id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if ($session) {
            $newCashRefunds = max(0.00, round((float) $session->cash_refunds_amount - $amount, 2));
            $session->cash_refunds_amount = $newCashRefunds;
            $session->recalculateExpectedCash();
            $session->save();

            PosCashMovement::create([
                'pos_register_session_id' => $session->id,
                'type' => 'cash_in',
                'amount' => $amount,
                'reason' => "Reversal of POS cash refund ({$adjNumber}) on Order #{$order->order_number}",
                'user_id' => $actor?->id,
                'created_at' => now(),
            ]);
        }
    }
}
