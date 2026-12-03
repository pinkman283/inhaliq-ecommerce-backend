<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\StoreCreditAccount;
use App\Models\StoreCreditTransaction;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DocumentSequenceService;
use App\Services\OrderTimelineService;
use App\Services\StoreCreditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class OrderReturnService
{
    /**
     * Create a new Return or RTO record.
     */
    public function createReturn(Order $order, array $data, ?User $actor = null): OrderReturn
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            $order = Order::where('id', $order->id)->lockForUpdate()->with('items', 'latestShipment')->firstOrFail();
            $returnType = $data['return_type'] ?? 'customer_return'; // rto, customer_return, failed_delivery, partial_rejection
            $shipment = $order->latestShipment;

            // Generate concurrency-safe unique return number: RET-YYYYMMDD-XXXX
            $returnNumber = DocumentSequenceService::nextReturnNumber();

            $status = in_array($returnType, ['rto', 'failed_delivery']) ? 'in_transit' : 'initiated';
            $orderReturnStatus = in_array($returnType, ['rto', 'failed_delivery']) ? 'rto_in_transit' : 'return_requested';

            $amountCollectedCourier = isset($data['amount_collected_courier']) 
                ? (float) $data['amount_collected_courier'] 
                : (float) ($order->amount_collected_courier ?? 0.00);

            $courierDeliveryFee = isset($data['courier_delivery_fee'])
                ? (float) $data['courier_delivery_fee']
                : (float) ($shipment?->courier_charge ?? 0.00);

            $courierRtoFee = isset($data['courier_rto_fee'])
                ? (float) $data['courier_rto_fee']
                : (float) ($shipment?->rto_charge ?? 0.00);

            $orderReturn = OrderReturn::create([
                'return_number' => $returnNumber,
                'order_id' => $order->id,
                'shipment_id' => $shipment?->id,
                'customer_id' => $order->user_id,
                'return_type' => $returnType,
                'status' => $status,
                'return_reason' => $data['return_reason'] ?? ($returnType === 'rto' ? 'Courier Return To Origin (Customer Refusal/Unreachable)' : 'Customer requested return'),
                'order_total_snapshot' => (float) $order->total_amount,
                'product_subtotal_snapshot' => (float) $order->subtotal,
                'shipping_charge_snapshot' => (float) $order->shipping_amount,
                'amount_collected_courier' => $amountCollectedCourier,
                'amount_expected_from_customer' => (float) ($data['amount_expected_from_customer'] ?? 0.00),
                'refund_amount' => 0.00,
                'refund_method' => $data['refund_method'] ?? 'none',
                'refund_status' => 'none',
                'courier_delivery_fee' => $courierDeliveryFee,
                'courier_rto_fee' => $courierRtoFee,
                'courier_tracking_code' => $data['courier_tracking_code'] ?? $shipment?->tracking_code,
                'inspection_status' => 'pending',
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $actor?->id,
            ]);

            // Add Return Line Items
            $itemsData = $data['items'] ?? [];

            if (empty($itemsData)) {
                // If items are not explicitly passed (e.g. for full parcel RTO), populate all order items
                foreach ($order->items as $orderItem) {
                    $orderReturn->items()->create([
                        'order_item_id' => $orderItem->id,
                        'product_id' => $orderItem->product_id,
                        'variant_id' => $orderItem->variant_id,
                        'quantity_returned' => $orderItem->quantity,
                        'return_reason' => $orderReturn->return_reason,
                        'condition' => 'unopened',
                        'qc_status' => 'pending',
                        'disposition' => 'pending',
                        'unit_price' => (float) $orderItem->unit_price,
                        'refund_unit_price' => (float) $orderItem->net_unit_price,
                        'refund_subtotal' => 0.00,
                    ]);
                }
            } else {
                foreach ($itemsData as $itemRow) {
                    $orderItemId = $itemRow['order_item_id'] ?? null;
                    $orderItem = $orderItemId ? OrderItem::find($orderItemId) : null;
                    $qty = max(1, (int) ($itemRow['quantity_returned'] ?? 1));
                    $unitPrice = $orderItem ? (float) $orderItem->unit_price : (float) ($itemRow['unit_price'] ?? 0);
                    $refundUnitPrice = $orderItem ? (float) $orderItem->net_unit_price : (float) ($itemRow['refund_unit_price'] ?? $unitPrice);

                    $orderReturn->items()->create([
                        'order_item_id' => $orderItem?->id,
                        'product_id' => $orderItem?->product_id ?? ($itemRow['product_id'] ?? null),
                        'variant_id' => $orderItem?->variant_id ?? ($itemRow['variant_id'] ?? null),
                        'quantity_returned' => $qty,
                        'return_reason' => $itemRow['return_reason'] ?? $orderReturn->return_reason,
                        'condition' => $itemRow['condition'] ?? 'unopened',
                        'qc_status' => 'pending',
                        'disposition' => 'pending',
                        'unit_price' => $unitPrice,
                        'refund_unit_price' => $refundUnitPrice,
                        'refund_subtotal' => 0.00,
                        'qc_notes' => $itemRow['qc_notes'] ?? null,
                    ]);
                }
            }

            // Update order return status and courier amount
            $order->update([
                'return_status' => $orderReturnStatus,
                'amount_collected_courier' => $amountCollectedCourier,
            ]);

            return $orderReturn->load(['items.product', 'items.orderItem', 'order', 'shipment']);
        });
    }

    /**
     * Mark return parcel physically received at warehouse.
     */
    public function receiveReturn(OrderReturn $return, array $data = [], ?User $actor = null): OrderReturn
    {
        return DB::transaction(function () use ($return, $data, $actor) {
            $lockedReturn = OrderReturn::where('id', $return->id)->lockForUpdate()->with('order')->firstOrFail();

            if ($lockedReturn->status === 'cancelled') {
                throw new InvalidArgumentException("Cancelled Return #{$lockedReturn->return_number} cannot be received at warehouse.");
            }

            if (in_array($lockedReturn->status, ['received', 'qc_completed', 'resolved'], true)) {
                throw new InvalidArgumentException("Return #{$lockedReturn->return_number} has already been received (status: '{$lockedReturn->status}').");
            }

            $lockedReturn->update([
                'status' => 'received',
                'received_at' => now(),
                'inspection_status' => 'pending',
                'notes' => !empty($data['notes']) ? ($lockedReturn->notes ? $lockedReturn->notes . "\n" . $data['notes'] : $data['notes']) : $lockedReturn->notes,
                'courier_tracking_code' => $data['courier_tracking_code'] ?? $lockedReturn->courier_tracking_code,
            ]);

            if ($lockedReturn->order) {
                $lockedReturn->order->update([
                    'return_status' => 'received',
                ]);
            }

            return $lockedReturn->fresh(['items.product', 'order', 'shipment']);
        });
    }

    /**
     * Perform QC Inspection and inventory disposition.
     * Restocks sellable items with new FIFO cost layer.
     * Quarantines/writes off damaged items without restocking sellable quantity.
     */
    public function inspectAndDispose(OrderReturn $return, array $itemsData, ?User $actor = null): OrderReturn
    {
        return DB::transaction(function () use ($return, $itemsData, $actor) {
            $lockedReturn = OrderReturn::where('id', $return->id)->lockForUpdate()->with('order')->firstOrFail();

            if ($lockedReturn->status === 'cancelled') {
                throw new InvalidArgumentException("Cancelled Return #{$lockedReturn->return_number} cannot undergo QC inspection.");
            }

            if ($lockedReturn->inspection_status !== 'pending' || !empty($lockedReturn->inspected_at)) {
                throw new InvalidArgumentException("QC inspection has already been completed for Return #{$lockedReturn->return_number}.");
            }

            $return = $lockedReturn;
            $totalRestockedCost = 0.00;
            $totalLossCost = 0.00;
            $totalRefundEligible = 0.00;
            $processedItems = 0;

            $hasDamage = false;
            $hasPass = false;

            foreach ($itemsData as $itemRow) {
                $returnItemId = $itemRow['id'] ?? null;
                $returnItem = $return->items()->find($returnItemId);
                if (!$returnItem) {
                    continue;
                }
                $processedItems++;

                $disposition = $itemRow['disposition'] ?? 'restock_sellable'; // restock_sellable, quarantine_damaged, write_off_loss, return_to_customer
                $condition = $itemRow['condition'] ?? $returnItem->condition;
                $qcStatus = $itemRow['qc_status'] ?? ($disposition === 'restock_sellable' ? 'passed' : 'damaged');
                $qcNotes = $itemRow['qc_notes'] ?? null;

                $qtyReturned = $returnItem->quantity_returned;
                $restockedQty = 0;
                $damagedQty = 0;
                $writeoffQty = 0;

                $orderItem = $returnItem->orderItem;
                $unitCost = 0.00;
                if ($orderItem) {
                    if ($orderItem->costLayers()->exists()) {
                        $unitCost = round((float) $orderItem->costLayers()->avg('unit_cost'), 2);
                    } elseif ($orderItem->cogs_unit_cost !== null && (float)$orderItem->cogs_unit_cost > 0) {
                        $unitCost = (float) $orderItem->cogs_unit_cost;
                    } elseif ($orderItem->variant && $orderItem->variant->cost_price !== null && (float)$orderItem->variant->cost_price > 0) {
                        $unitCost = (float) $orderItem->variant->cost_price;
                    } elseif ($orderItem->product && $orderItem->product->cost_price !== null && (float)$orderItem->product->cost_price > 0) {
                        $unitCost = (float) $orderItem->product->cost_price;
                    }
                }

                if ($disposition === 'restock_sellable') {
                    $restockedQty = (int) ($itemRow['restocked_quantity'] ?? $qtyReturned);
                    $hasPass = true;

                    // 1. Physically restock sellable stock
                    if ($returnItem->variant_id) {
                        ProductVariant::where('id', $returnItem->variant_id)->increment('stock_quantity', $restockedQty);
                    }
                    if ($returnItem->product_id) {
                        Product::where('id', $returnItem->product_id)->increment('stock_quantity', $restockedQty);
                    }

                    $currentBalance = 0;
                    if ($returnItem->product_id) {
                        $p = Product::find($returnItem->product_id);
                        $currentBalance = $p ? $p->stock_quantity : 0;
                    }

                    // 2. Record inventory movement
                    InventoryMovement::create([
                        'product_id' => $returnItem->product_id,
                        'variant_id' => $returnItem->variant_id,
                        'movement_type' => 'refund_restock',
                        'quantity' => $restockedQty,
                        'unit_cost' => $unitCost,
                        'total_cost' => round($restockedQty * $unitCost, 2),
                        'balance_after' => $currentBalance,
                        'reference_type' => 'OrderReturn',
                        'reference_id' => (string) $return->id,
                        'user_id' => $actor?->id,
                        'notes' => "Restocked from Return #{$return->return_number} (QC Passed)",
                    ]);

                    // 3. Create FIFO inventory cost layer
                    InventoryCostLayer::create([
                        'product_id' => $returnItem->product_id,
                        'variant_id' => $returnItem->variant_id,
                        'goods_receipt_item_id' => null,
                        'unit_cost' => $unitCost,
                        'initial_quantity' => $restockedQty,
                        'remaining_quantity' => $restockedQty,
                        'is_depleted' => false,
                    ]);

                    $totalRestockedCost += round($restockedQty * $unitCost, 2);
                    $itemRefundPrice = (float) ($itemRow['refund_unit_price'] ?? $returnItem->refund_unit_price);
                    $itemRefundSubtotal = round($restockedQty * $itemRefundPrice, 2);
                    $totalRefundEligible += $itemRefundSubtotal;

                } elseif ($disposition === 'quarantine_damaged' || $disposition === 'write_off_loss') {
                    $hasDamage = true;
                    if ($disposition === 'quarantine_damaged') {
                        $damagedQty = (int) ($itemRow['damaged_quantity'] ?? $qtyReturned);
                    } else {
                        $writeoffQty = (int) ($itemRow['writeoff_quantity'] ?? $qtyReturned);
                    }

                    $lossQty = $damagedQty ?: $writeoffQty;

                    // Do NOT increment sellable stock. Record shrinkage movement.
                    $currentBalance = 0;
                    if ($returnItem->product_id) {
                        $p = Product::find($returnItem->product_id);
                        $currentBalance = $p ? $p->stock_quantity : 0;
                    }

                    InventoryMovement::create([
                        'product_id' => $returnItem->product_id,
                        'variant_id' => $returnItem->variant_id,
                        'movement_type' => 'damage_writeoff',
                        'quantity' => -$lossQty,
                        'unit_cost' => $unitCost,
                        'total_cost' => round($lossQty * $unitCost, 2),
                        'balance_after' => $currentBalance,
                        'reference_type' => 'OrderReturn',
                        'reference_id' => (string) $return->id,
                        'user_id' => $actor?->id,
                        'notes' => "Damaged in transit / written off from Return #{$return->return_number} ({$disposition})",
                    ]);

                    $totalLossCost += round($lossQty * $unitCost, 2);
                    $itemRefundPrice = (float) ($itemRow['refund_unit_price'] ?? $returnItem->refund_unit_price);
                    $itemRefundSubtotal = round($lossQty * $itemRefundPrice, 2);
                    $totalRefundEligible += $itemRefundSubtotal;
                } else {
                    // return_to_customer or rejected
                    $itemRefundPrice = 0.00;
                    $itemRefundSubtotal = 0.00;
                }

                $returnItem->update([
                    'condition' => $condition,
                    'qc_status' => $qcStatus,
                    'disposition' => $disposition,
                    'restocked_quantity' => $restockedQty,
                    'damaged_quantity' => $damagedQty,
                    'writeoff_quantity' => $writeoffQty,
                    'refund_unit_price' => $itemRefundPrice,
                    'refund_subtotal' => $itemRefundSubtotal,
                    'qc_notes' => $qcNotes,
                ]);
            }

            if ($processedItems === 0) {
                throw new InvalidArgumentException("No valid return items were provided for QC inspection.");
            }

            $overallQcStatus = 'passed';
            if ($hasDamage && $hasPass) {
                $overallQcStatus = 'partial_damage';
            } elseif ($hasDamage && !$hasPass) {
                $overallQcStatus = 'rejected';
            }

            // Physical QC & Inventory Disposition Completed
            // Determine if Financial Settlement is also already done or not required
            $financialDone = in_array($return->refund_status, ['processed', 'store_credit_issued', 'not_required', 'accounting_adjusted']);

            // For zero-payment COD RTO where customer paid 0 and refund eligible is 0:
            if ($return->return_type === 'rto' && (float) ($return->amount_collected_courier ?? 0) <= 0 && $totalRefundEligible <= 0) {
                $financialDone = true;
                $return->refund_status = 'not_required';
                // Post RTO general ledger reversal entry if not already posted
                AccountingService::postOrderReturn($return);
            }

            $lifecycleStatus = $financialDone ? 'resolved' : 'qc_completed';
            $resolvedAt = $financialDone ? now() : null;

            $newRefundStatus = $return->refund_status;
            if ($totalRefundEligible > 0 && ($newRefundStatus === 'none' || $newRefundStatus === 'not_required')) {
                $newRefundStatus = 'pending';
            } elseif ($financialDone && $totalRefundEligible <= 0) {
                $newRefundStatus = 'not_required';
            }

            $return->update([
                'status' => $lifecycleStatus,
                'inspection_status' => $overallQcStatus,
                'inspected_at' => now(),
                'inspected_by_user_id' => $actor?->id,
                'refund_amount' => $totalRefundEligible,
                'refund_status' => $newRefundStatus,
                'resolved_at' => $resolvedAt,
            ]);

            $return->order->update([
                'return_status' => $lifecycleStatus,
            ]);

            // Post inventory QC entry in accounting
            AccountingService::postInventoryReturnQc($return, $totalRestockedCost, $totalLossCost);

            $freshReturn = $return->fresh(['items.product', 'items.orderItem', 'order', 'shipment']);

            if (
                $freshReturn->return_type === 'rto'
                && (float) ($freshReturn->amount_collected_courier ?? 0) <= 0
                && $totalRefundEligible <= 0
                && $freshReturn->order
                && $freshReturn->order->payment_status !== 'paid'
            ) {
                $rtoOrderId = $freshReturn->order->id;
                $rtoId = $freshReturn->id;
                \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($rtoOrderId, $rtoId) {
                    $freshOrder = Order::with('items')->find($rtoOrderId);
                    if ($freshOrder && $freshOrder->payment_status !== 'paid') {
                        app(\App\Services\Tracking\ConversionDispatcherService::class)->enqueueOrderEvent(
                            $freshOrder,
                            \App\Models\ConversionDispatch::EVENT_DELIVERY_FAILED,
                            ['order_return_id' => $rtoId, 'reason' => 'courier_rto_zero_collection']
                        );
                    }
                });
            }

            return $freshReturn;
        });
    }

    /**
     * Calculate refundable limits authoritatively under an active Order row lock.
     *
     * @return array{effective_paid: float, already_refunded: float, max_refundable: float}
     */
    public function calculateRefundEligibility(Order $order): array
    {
        $totalPaid = (float) $order->paid_amount;
        $courierCollected = (float) ($order->amount_collected_courier ?? 0);
        $effectivePaid = max($totalPaid, $courierCollected);

        // Backward compatibility for orders marked 'paid' before payment ledger rows exist
        if (
            $effectivePaid <= 0
            && in_array($order->payment_status, ['paid', 'partially_refunded'], true)
            && !$order->payments()->where('status', 'completed')->exists()
        ) {
            $effectivePaid = (float) $order->total_amount;
        }

        $effectivePaid = round($effectivePaid, 2);
        $alreadyRefunded = round((float) ($order->amount_refunded ?? 0), 2);
        $maxRefundable = round(max(0.00, $effectivePaid - $alreadyRefunded), 2);

        if ($effectivePaid <= 0 && !in_array($order->payment_status, ['paid', 'partially_paid'], true)) {
            throw new InvalidArgumentException("Cannot issue a refund for an unpaid order. Payment must be collected before issuing a refund.");
        }

        if ($order->payment_status === 'refunded' || ($effectivePaid > 0 && $alreadyRefunded >= $effectivePaid)) {
            throw new InvalidArgumentException("Order is already fully refunded.");
        }

        if ($maxRefundable <= 0) {
            throw new InvalidArgumentException("Order has zero remaining refundable balance.");
        }

        return [
            'effective_paid' => $effectivePaid,
            'already_refunded' => $alreadyRefunded,
            'max_refundable' => $maxRefundable,
        ];
    }

    /**
     * Issue refund (Cash, Bank, MFS, Store Credit, or zero-refund RTO settlement) and resolve the return.
     * Enforces pessimistic locking on both OrderReturn and Order, collection verification,
     * refundable caps, OrderPayment refund voucher recording, and SalesInvoice snapshot sync.
     */
    public function processRefund(OrderReturn $return, array $data, ?User $actor = null): OrderReturn
    {
        return DB::transaction(function () use ($return, $data, $actor) {
            $lockedReturn = OrderReturn::where('id', $return->id)->lockForUpdate()->firstOrFail();

            if ($lockedReturn->status === 'cancelled') {
                throw new InvalidArgumentException("Return #{$lockedReturn->return_number} has been cancelled and cannot be refunded.");
            }

            if (in_array($lockedReturn->refund_status, ['processed', 'store_credit_issued'], true)) {
                throw new InvalidArgumentException("Return #{$lockedReturn->return_number} has already been refunded.");
            }

            // Acquire pessimistic lock on the parent Order before validating balance or mutating state
            $order = Order::where('id', $lockedReturn->order_id)->lockForUpdate()->with('items', 'user')->firstOrFail();

            $refundAmount = round((float) ($data['refund_amount'] ?? $lockedReturn->refund_amount), 2);
            if ($refundAmount < 0) {
                throw new InvalidArgumentException("Refund amount cannot be negative.");
            }

            $refundMethod = strtolower((string) ($data['refund_method'] ?? ($lockedReturn->refund_method !== 'none' ? $lockedReturn->refund_method : 'cash')));
            $notes = $data['notes'] ?? $lockedReturn->notes;

            $isZeroRefund = ($refundAmount <= 0);

            if ($isZeroRefund) {
                if (!in_array($lockedReturn->return_type, ['rto', 'failed_delivery'], true) && $refundMethod !== 'none') {
                    throw new InvalidArgumentException("Refund amount must be greater than zero for non-RTO refunds.");
                }

                // A Return/RTO may ONLY be marked Resolved when all required actions (including QC) are complete
                $qcCompleted = ($lockedReturn->inspection_status !== 'pending' && !empty($lockedReturn->inspected_at));
                $lifecycleStatus = $qcCompleted ? 'resolved' : 'received';
                $resolvedAt = $qcCompleted ? now() : null;

                $lockedReturn->update([
                    'refund_amount' => $refundAmount,
                    'refund_method' => 'none',
                    'refund_status' => 'not_required',
                    'status' => $lifecycleStatus,
                    'resolved_at' => $resolvedAt,
                    'notes' => $notes,
                ]);

                $orderStatus = $lockedReturn->return_type === 'rto' ? 'returned' : $order->order_status;
                $order->update([
                    'order_status' => $orderStatus,
                    'return_status' => $lifecycleStatus,
                ]);

                // Double-entry zero-collection RTO reversal
                AccountingService::postOrderReturn($lockedReturn->fresh('order'));

                \App\Services\OrderTimelineService::recordEvent(
                    order: $order,
                    eventType: 'accounting_adjusted',
                    title: "RTO Accounting Adjusted",
                    description: "Unearned sales revenue and A/R reversed on General Ledger for Return #{$lockedReturn->return_number}.",
                    actorName: $actor?->name ?? 'Accounting System',
                    iconType: 'dollar',
                    metadata: ['return_number' => $lockedReturn->return_number, 'refund_amount' => 0.00, 'refund_method' => 'none']
                );
            } else {
                if ($refundMethod === 'none') {
                    throw new InvalidArgumentException("A valid refund method is required when refund amount is greater than zero.");
                }

                if ($notes !== $lockedReturn->notes) {
                    $lockedReturn->update(['notes' => $notes]);
                }

                app(RefundAdjustmentService::class)->createAndIssue(
                    $order,
                    [
                        'order_return_id' => $lockedReturn->id,
                        'category' => 'return_refund',
                        'settlement_channel' => $refundMethod,
                        'adjustment_amount' => $refundAmount,
                        'reason' => $lockedReturn->return_reason ?: "Return #{$lockedReturn->return_number} refund",
                        'internal_notes' => $notes,
                    ],
                    $actor,
                    [
                        'legacy_je_type' => 'OrderReturn',
                        'legacy_je_id' => $lockedReturn->id,
                        'legacy_je_number' => $lockedReturn->return_number,
                        'legacy_idem_key' => "ORET-{$lockedReturn->id}",
                    ]
                );
            }

            return $lockedReturn->fresh(['items.product', 'items.orderItem', 'order.salesInvoice', 'shipment', 'payments', 'adjustments']);
        });
    }

    /**
     * Handle RTO webhook event automatically when courier notifies Return To Merchant.
     */
    public function handleCourierRtoEvent(Shipment $shipment, array $webhookData): ?OrderReturn
    {
        return DB::transaction(function () use ($shipment, $webhookData) {
            $order = $shipment->order;
            if (!$order) {
                return null;
            }

            // Check if an RTO return record already exists for this order
            $existingReturn = OrderReturn::where('order_id', $order->id)
                ->where('return_type', 'rto')
                ->first();

            if ($existingReturn) {
                $existingReturn->update([
                    'status' => 'in_transit',
                    'courier_tracking_code' => $shipment->tracking_code,
                ]);
                return $existingReturn;
            }

            // Extract any collected COD from courier webhook (e.g. partial delivery fee collected)
            $collectedAmount = isset($webhookData['collected_amount']) ? (float) $webhookData['collected_amount'] : 0.00;
            $rtoFee = isset($webhookData['rto_charge']) ? (float) $webhookData['rto_charge'] : 0.00;

            if ($rtoFee > 0) {
                $shipment->update(['rto_charge' => $rtoFee]);
            }

            $createdRto = $this->createReturn($order, [
                'return_type' => 'rto',
                'return_reason' => $webhookData['reason'] ?? 'Courier Return To Origin (Consignment failed/refused)',
                'amount_collected_courier' => $collectedAmount,
                'courier_delivery_fee' => (float) $shipment->courier_charge,
                'courier_rto_fee' => $rtoFee,
                'courier_tracking_code' => $shipment->tracking_code,
                'notes' => 'RTO automatically initiated by ' . strtoupper($shipment->provider) . ' courier webhook update.',
            ]);

            if ($collectedAmount <= 0 && $order->payment_status !== 'paid') {
                $rtoOrderId = $order->id;
                $rtoId = $createdRto->id;
                \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($rtoOrderId, $rtoId) {
                    $freshOrder = Order::with('items')->find($rtoOrderId);
                    if ($freshOrder && $freshOrder->payment_status !== 'paid') {
                        app(\App\Services\Tracking\ConversionDispatcherService::class)->enqueueOrderEvent(
                            $freshOrder,
                            \App\Models\ConversionDispatch::EVENT_DELIVERY_FAILED,
                            ['order_return_id' => $rtoId, 'reason' => 'courier_rto_initiated']
                        );
                    }
                });
            }

            return $createdRto;
        });
    }

    /**
     * Restore physical inventory and FIFO cost layers for an order.
     *
     * @param Order $order
     * @param string $reason
     * @param User|null $actor
     * @return float Total restocked inventory valuation/cost
     */
    public function restoreOrderInventory(Order $order, string $reason = 'refund', ?User $actor = null): float
    {
        $alreadyRestored = InventoryMovement::where('reference_type', 'OrderRestock')
            ->where('reference_id', (string) $order->id)
            ->exists();

        if ($alreadyRestored) {
            return 0.00;
        }

        $totalCostRestocked = 0.00;

        foreach ($order->items as $item) {
            if (!$item->product_id) continue;

            $product = Product::where('id', $item->product_id)->lockForUpdate()->first();
            $variant = !empty($item->variant_id)
                ? ProductVariant::where('id', $item->variant_id)->lockForUpdate()->first()
                : null;

            if ($product) {
                // 1. Increment physical stock
                $product->increment('stock_quantity', $item->quantity);
                if ($variant) {
                    $variant->increment('stock_quantity', $item->quantity);
                }

                // 2. Restore FIFO cost layers
                $costLayersConsumed = $item->costLayers;
                $itemTotalCost = 0.00;

                if ($costLayersConsumed && $costLayersConsumed->isNotEmpty()) {
                    foreach ($costLayersConsumed as $consumed) {
                        $costLayer = InventoryCostLayer::find($consumed->inventory_cost_layer_id);
                        if ($costLayer) {
                            $costLayer->increment('remaining_quantity', $consumed->quantity_consumed);
                            if ($costLayer->remaining_quantity > 0 && $costLayer->is_depleted) {
                                $costLayer->update(['is_depleted' => false]);
                            }
                        } else {
                            InventoryCostLayer::create([
                                'product_id' => $product->id,
                                'variant_id' => $variant?->id,
                                'unit_cost' => $consumed->unit_cost,
                                'initial_quantity' => $consumed->quantity_consumed,
                                'remaining_quantity' => $consumed->quantity_consumed,
                                'is_depleted' => false,
                            ]);
                        }
                        $itemTotalCost += round($consumed->quantity_consumed * (float) $consumed->unit_cost, 2);
                    }
                } else {
                    $unitCost = ($item->cogs_unit_cost !== null && (float) $item->cogs_unit_cost > 0)
                        ? (float) $item->cogs_unit_cost
                        : (($variant && $variant->cost_price !== null && (float) $variant->cost_price > 0)
                            ? (float) $variant->cost_price
                            : ($product->cost_price !== null && (float) $product->cost_price > 0 ? (float) $product->cost_price : 0.00));

                    InventoryCostLayer::create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'unit_cost' => $unitCost,
                        'initial_quantity' => $item->quantity,
                        'remaining_quantity' => $item->quantity,
                        'is_depleted' => false,
                    ]);

                    $itemTotalCost += round($item->quantity * $unitCost, 2);
                }

                $totalCostRestocked += $itemTotalCost;

                // 3. Record auditable movement
                InventoryMovement::create([
                    'product_id' => $item->product_id,
                    'variant_id' => $item->variant_id,
                    'movement_type' => 'refund_restock',
                    'quantity' => $item->quantity,
                    'unit_cost' => (float) ($item->cogs_unit_cost ?? 0.00),
                    'total_cost' => round($item->quantity * (float) ($item->cogs_unit_cost ?? 0.00), 2),
                    'balance_after' => $product->fresh()->stock_quantity,
                    'reference_type' => 'OrderRestock',
                    'reference_id' => (string) $order->id,
                    'notes' => "Restocked {$item->quantity} unit(s) due to order {$reason} (#{$order->order_number})",
                    'user_id' => $actor?->id,
                ]);
            }
        }

        return round($totalCostRestocked, 2);
    }

    /**
     * Authoritative direct order refund service.
     * Enforces payment collection verification, refundable balance limits,
     * optional FIFO inventory restock, payment ledger recording, double-entry accounting entries, and timeline events.
     *
     * @param Order $order
     * @param array $data ['amount' => float, 'reason' => string, 'restock' => bool, 'refund_method' => string]
     * @param User|null $actor
     * @return Order
     * @throws InvalidArgumentException
     */
    public function refundDirectOrder(Order $order, array $data, ?User $actor = null): Order
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            // Lock order for update to ensure concurrency safety
            $order = Order::where('id', $order->id)->lockForUpdate()->with('items', 'user')->firstOrFail();

            // 1. Validate payment collection & remaining refundable balance under Order lock
            $eligibility = $this->calculateRefundEligibility($order);
            $effectivePaid = $eligibility['effective_paid'];
            $maxRefundable = $eligibility['max_refundable'];

            // 2. Verify requested refund amount against remaining collected balance
            $refundAmount = isset($data['amount']) ? round((float) $data['amount'], 2) : $maxRefundable;

            if ($refundAmount <= 0) {
                throw new InvalidArgumentException("Refund amount must be greater than zero.");
            }

            if ($refundAmount > ($maxRefundable + 0.001)) {
                throw new InvalidArgumentException("Requested refund amount (৳{$refundAmount}) exceeds maximum refundable balance (৳{$maxRefundable}).");
            }

            $reason = trim($data['reason'] ?? 'Order refunded by administrator');
            $refundMethod = strtolower($data['refund_method'] ?? 'cash');
            $restock = !empty($data['restock']);

            // Guard against double-restock if order was already cancelled or returned
            if (in_array($order->order_status, ['cancelled', 'returned'], true)) {
                $restock = false;
            }

            // 3. Inventory restock with FIFO cost layer recovery if requested
            $restockedCost = 0.00;
            if ($restock) {
                $restockedCost = $this->restoreOrderInventory($order, 'refund', $actor);
            }

            // 4. Issue formal RefundAdjustment (creates OrderPayment refund, optional StoreCredit, GL, POS movement, & invoice sync)
            $adjustment = app(RefundAdjustmentService::class)->createAndIssue(
                $order,
                [
                    'category' => 'direct_refund',
                    'settlement_channel' => $refundMethod,
                    'adjustment_amount' => $refundAmount,
                    'reason' => $reason,
                    'restock' => $restock,
                ],
                $actor,
                [
                    'restocked_cost' => $restockedCost,
                    'legacy_je_type' => 'OrderRefund',
                    'legacy_je_id' => $order->id,
                ]
            );

            $order->refresh();
            $order->update([
                'notes' => ($order->notes ? $order->notes . "\n" : "")
                    . "Refunded ৳{$refundAmount} ({$adjustment->adjustment_number}): {$reason}"
                    . ($restock ? " (Restocked)" : ""),
            ]);

            AuditLog::log(
                $actor,
                'order.refunded',
                'Order',
                $order->id,
                "Order {$order->order_number} refunded ৳{$refundAmount} via {$refundMethod} ({$adjustment->adjustment_number}). Reason: {$reason}"
            );

            return $order->fresh(['items', 'payments', 'salesInvoice', 'adjustments']);
        });
    }

    private function recordPosCashRefundIfOpen(Order $order, float $refundAmount, string $refundMethod): void
    {
        if (
            $order->order_source === 'pos'
            && $order->pos_register_session_id
            && $refundMethod === 'cash'
            && $refundAmount > 0
        ) {
            $session = PosRegisterSession::where('id', $order->pos_register_session_id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($session) {
                $session->increment('cash_refunds_amount', $refundAmount);
                $session->recalculateExpectedCash();
                $session->save();
            }
        }
    }
}
