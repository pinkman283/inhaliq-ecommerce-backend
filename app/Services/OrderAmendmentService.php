<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OrderAmendmentService
{
    public const ELIGIBLE_ORDER_STATUSES = [
        'pending',
        'confirmed',
        'processing',
    ];

    public const VALID_REPRICING_MODES = [
        'preserve_discount',
        'proportional',
        'recalculate_promotions',
        'clear_discount',
    ];

    public const VALID_SHIPPING_MODES = [
        'preserve',
        'recalculate',
        'override',
    ];

    public const VALID_OVERPAYMENT_MODES = [
        'store_credit',
        'cash_refund',
        'keep_advance',
    ];

    public const STAFF_MAX_ITEM_DISCOUNT_PERCENT = 15.0;
    public const STAFF_MAX_ORDER_DISCOUNT_PERCENT = 15.0;
    public const STAFF_MAX_MANUAL_DISCOUNT_BDT = 2000.00;
    public const STAFF_MAX_ADDITIONAL_CHARGE_BDT = 2000.00;
    public const APPROVAL_THRESHOLD_DISCOUNT_BDT = 5000.00;

    public const CHARGE_TYPE_COA_MAP = [
        'other_income' => '4035',
        'shipping_surcharge' => '4030',
        'service_addon' => '4010',
    ];

    public function __construct(
        private SalesInvoiceService $salesInvoiceService
    ) {
    }

    /**
     * Authoritative pricing limits and permission capabilities for manual pricing adjustments.
     */
    public function getPricingPolicy(?User $actor, ?Order $order = null): array
    {
        $isPrivileged = $actor ? ($actor->isSuperAdmin() || $actor->isAdmin()) : false;
        $canManageOrders = $actor ? ($isPrivileged || $actor->hasPermission('orders.manage')) : false;
        $canOverridePrice = $actor ? ($isPrivileged || $actor->hasPermission('orders.price_override')) : false;
        $canApproveDiscounts = $actor
            ? ($isPrivileged
                || $actor->hasPermission('orders.approve_discounts')
                || $actor->hasPermission('accounting.manage')
                || $actor->hasPermission('finance.manage'))
            : false;

        $vatEnabled = Setting::isVatEnabled();
        $vatRate = $vatEnabled ? round((float) Setting::getVatRate(), 2) : 0.00;
        if (!$vatEnabled && $order) {
            $oldTax = round((float) $order->tax_amount, 2);
            $oldTaxableCharges = $this->sumTaxableCharges($order->additional_charges ?? []);
            $oldBase = max(0.00, round((float) $order->subtotal - (float) $order->discount_amount + $oldTaxableCharges, 2));
            if ($oldTax > 0 && $oldBase > 0) {
                $vatRate = round(($oldTax / $oldBase) * 100, 2);
            }
        }

        return [
            'can_manage_orders' => $canManageOrders,
            'can_override_price' => $canOverridePrice,
            'can_approve_discounts' => $canApproveDiscounts,
            'staff_max_item_discount_percent' => (float) Setting::get('amendment_staff_max_item_discount_percent', self::STAFF_MAX_ITEM_DISCOUNT_PERCENT),
            'staff_max_order_discount_percent' => (float) Setting::get('amendment_staff_max_order_discount_percent', self::STAFF_MAX_ORDER_DISCOUNT_PERCENT),
            'staff_max_manual_discount_bdt' => (float) Setting::get('amendment_staff_max_manual_discount_bdt', self::STAFF_MAX_MANUAL_DISCOUNT_BDT),
            'staff_max_additional_charge_bdt' => (float) Setting::get('amendment_staff_max_additional_charge_bdt', self::STAFF_MAX_ADDITIONAL_CHARGE_BDT),
            'approval_threshold_bdt' => (float) Setting::get('amendment_approval_threshold_bdt', self::APPROVAL_THRESHOLD_DISCOUNT_BDT),
            'vat_enabled' => $vatEnabled || $vatRate > 0,
            'vat_rate' => $vatRate,
        ];
    }

    /**
     * Evaluate whether an order can be amended right now and report any blocker metadata.
     *
     * @return array{eligible: bool, block_reason: ?string, shipment_blocker: ?array}
     */
    public function assertEligible(Order $order, bool $throwOnBlock = true): array
    {
        $blockReason = null;
        $shipmentBlocker = null;

        if (!in_array($order->order_status, self::ELIGIBLE_ORDER_STATUSES, true)) {
            $blockReason = in_array($order->order_status, ['delivered', 'returned'], true)
                ? "Order #{$order->order_number} is '{$order->order_status}'. Delivered orders cannot be directly amended; use Return/RMA or Exchange workflows."
                : "Order #{$order->order_number} cannot be amended in status '{$order->order_status}'. Only pending, confirmed, or processing orders are eligible.";
        } elseif ($order->order_source === 'pos') {
            $blockReason = "POS Order #{$order->order_number} cannot be amended through the pre-delivery order amendment workflow.";
        } elseif (
            JournalEntry::where('reference_type', 'Order')
                ->where('reference_id', $order->id)
                ->where('status', 'posted')
                ->where('is_reversed', false)
                ->exists()
        ) {
            $blockReason = "Order #{$order->order_number} already has a posted Sale Journal Entry on the General Ledger and cannot be directly amended.";
        } elseif ($order->returns()->where('status', '!=', 'cancelled')->exists()) {
            $blockReason = "Order #{$order->order_number} has active return/RTO records and cannot be amended.";
        } elseif ($order->adjustments()->where('status', '!=', 'cancelled')->exists()) {
            $blockReason = "Order #{$order->order_number} has active RefundAdjustment documents and cannot be amended.";
        } else {
            $activeShipment = $order->shipments()
                ->whereNotIn('status', ['cancelled', 'delivery_failed'])
                ->orderByDesc('id')
                ->first();

            if ($activeShipment) {
                $cancellable = $activeShipment->canBeCancelled();
                $shipmentBlocker = [
                    'shipment_id' => $activeShipment->id,
                    'provider' => $activeShipment->provider,
                    'consignment_id' => $activeShipment->consignment_id,
                    'tracking_code' => $activeShipment->tracking_code,
                    'status' => $activeShipment->status,
                    'cod_amount' => (float) $activeShipment->cod_amount,
                    'cancellable' => $cancellable,
                ];
                $blockReason = $cancellable
                    ? "Order #{$order->order_number} has an active shipment (#{$activeShipment->consignment_id}, {$activeShipment->provider}, status: '{$activeShipment->status}'). Cancel this shipment first before amending so courier COD/parcel data stays synchronized."
                    : "Order #{$order->order_number} has a dispatched shipment (#{$activeShipment->consignment_id}, status: '{$activeShipment->status}') that cannot be cancelled cleanly; item amendments are locked.";
            }
        }

        if ($blockReason !== null && $throwOnBlock) {
            throw new InvalidArgumentException($blockReason);
        }

        return [
            'eligible' => $blockReason === null,
            'block_reason' => $blockReason,
            'shipment_blocker' => $shipmentBlocker,
        ];
    }

    /**
     * Read-only simulation preview of an amendment request (no DB writes).
     *
     * @throws AuthorizationException|InvalidArgumentException
     */
    public function preview(Order $order, array $input, User $actor): array
    {
        $order->loadMissing([
            'items.product',
            'items.variant',
            'items.costLayers',
            'user',
            'payments',
            'activeSalesInvoice',
            'salesInvoice',
            'shipments',
            'returns',
            'adjustments',
            'promotion',
        ]);

        $eligibility = $this->assertEligible($order, throwOnBlock: false);
        $simulation = $this->buildSimulation($order, $input, $actor, strictCommit: false);

        return [
            'eligible' => $eligibility['eligible'] && empty($simulation['blocking_errors']),
            'block_reason' => $eligibility['block_reason'] ?? ($simulation['blocking_errors'][0] ?? null),
            'shipment_blocker' => $eligibility['shipment_blocker'],
            'pricing_policy' => $this->getPricingPolicy($actor, $order),
            'policy_evaluation' => $simulation['policy_evaluation'],
            'repricing_mode' => $simulation['repricing_mode'],
            'shipping_mode' => $simulation['shipping_mode'],
            'before' => $simulation['before'],
            'after' => $simulation['after'],
            'deltas' => $simulation['deltas'],
            'item_diffs' => $simulation['item_diffs'],
            'stock_impacts' => $simulation['stock_impacts'],
            'financial_impact' => $simulation['financial_impact'],
            'warnings' => $simulation['warnings'],
            'blocking_errors' => $simulation['blocking_errors'],
        ];
    }

    /**
     * Atomically validate, lock, adjust inventory & FIFO/LIFO cost layers, recalculate financials,
     * void/reissue SalesInvoice revision, settle overpayment/shortfall, and append immutable OrderAmendment.
     *
     * @return array{
     *   idempotent_replay: bool,
     *   amendment: OrderAmendment,
     *   order: Order,
     *   previous_invoice: mixed,
     *   current_invoice: mixed,
     *   journal_entry: ?JournalEntry
     * }
     *
     * @throws AuthorizationException|InvalidArgumentException|ConflictHttpException|RuntimeException
     */
    public function commit(Order $order, array $input, User $actor): array
    {
        $rawKey = isset($input['idempotency_key']) ? trim((string) $input['idempotency_key']) : null;
        $idemKey = ($rawKey !== null && $rawKey !== '') ? $rawKey : null;
        $requestFingerprint = $this->computePayloadFingerprint($order->id, $input);

        return DB::transaction(function () use ($order, $input, $actor, $idemKey, $requestFingerprint) {
            if ($idemKey !== null) {
                $existingAnywhere = OrderAmendment::where('idempotency_key', $idemKey)->lockForUpdate()->first();
                if ($existingAnywhere) {
                    if ((int) $existingAnywhere->order_id !== (int) $order->id) {
                        throw new ConflictHttpException('Idempotency key has already been used for another order.');
                    }

                    $storedFingerprint = $existingAnywhere->after_snapshot['request_fingerprint'] ?? null;
                    if ($storedFingerprint !== null && $storedFingerprint !== $requestFingerprint) {
                        throw new ConflictHttpException('Idempotency key conflict: amendment payload differs from original request.');
                    }

                    $freshOrder = Order::where('id', $order->id)
                        ->with(['items.product', 'items.variant', 'salesInvoice', 'activeSalesInvoice', 'salesInvoices', 'payments', 'amendments'])
                        ->firstOrFail();

                    return [
                        'idempotent_replay' => true,
                        'amendment' => $existingAnywhere->load(['actor:id,name', 'previousInvoice', 'newInvoice']),
                        'order' => $freshOrder,
                        'previous_invoice' => $existingAnywhere->previousInvoice,
                        'current_invoice' => $existingAnywhere->newInvoice,
                        'journal_entry' => JournalEntry::where('reference_type', 'OrderAmendment')
                            ->where('reference_id', $existingAnywhere->id)
                            ->with('lines.account')
                            ->first(),
                    ];
                }
            }

            /** @var Order $lockedOrder */
            $lockedOrder = Order::where('id', $order->id)
                ->with(['items.costLayers', 'user', 'payments', 'promotion', 'activeSalesInvoice', 'salesInvoice'])
                ->lockForUpdate()
                ->firstOrFail();

            // Re-verify eligibility inside lock (blocks active shipments & disallowed order states)
            $this->assertEligible($lockedOrder, throwOnBlock: true);

            // Lock all referenced Products and ProductVariants in ascending ID order to avoid deadlocks
            [$productIds, $variantIds] = $this->collectSortedProductAndVariantIds($lockedOrder, $input['items'] ?? []);
            if (!empty($productIds)) {
                Product::whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
            }
            if (!empty($variantIds)) {
                ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get();
            }

            // Refresh order items relations after acquiring product/variant locks so stock checks reflect locked rows
            $lockedOrder->load(['items.product', 'items.variant', 'items.costLayers', 'user', 'payments', 'promotion']);

            $simulation = $this->buildSimulation($lockedOrder, $input, $actor, strictCommit: true);

            $overpayment = (float) $simulation['financial_impact']['overpayment_amount'];
            $overpaymentHandling = (string) ($input['overpayment_handling'] ?? ($overpayment > 0 ? ($lockedOrder->user ? 'store_credit' : 'cash_refund') : 'keep_advance'));
            if (!in_array($overpaymentHandling, self::VALID_OVERPAYMENT_MODES, true)) {
                throw new InvalidArgumentException("Unsupported overpayment_handling mode '{$overpaymentHandling}'.");
            }
            $refundChannel = strtolower(trim((string) ($input['refund_channel'] ?? 'cash')));

            if ($overpayment > 0 && $overpaymentHandling === 'store_credit' && !$lockedOrder->user) {
                throw new InvalidArgumentException('Store credit overpayment settlement requires a registered customer account; choose cash_refund or keep_advance for guest orders.');
            }

            // Check accounting period open BEFORE mutating inventory/invoices/balances if ledger or store credit changes occur
            $willTouchFinancialLedger = ($overpayment > 0 && in_array($overpaymentHandling, ['cash_refund', 'store_credit'], true))
                || !empty($input['supplemental_payment']);
            if ($willTouchFinancialLedger) {
                PeriodLockGuard::assertOpen(now()->toDateString());
            }

            $amendmentNumber = DocumentSequenceService::nextAmendmentNumber();
            $beforeSnapshot = $simulation['before'];
            $reason = trim((string) ($input['reason'] ?? ''));
            $internalNotes = isset($input['internal_notes']) ? trim((string) $input['internal_notes']) : null;

            $actualCogsDelta = 0.00;
            $appliedDiffs = [];

            /** @var array<string, OrderItem> $oldByKey */
            $oldByKey = $lockedOrder->items->keyBy(fn (OrderItem $i) => $this->itemKey($i->product_id, $i->variant_id));

            // Pass 1: Execute all removals & quantity decreases FIRST (LIFO release + restock)
            foreach ($simulation['operations'] as $op) {
                $key = $op['key'];
                if ($op['action'] === 'removed') {
                    /** @var OrderItem $oldItem */
                    $oldItem = $oldByKey->get($key);
                    $res = InventoryCostingService::releaseDeltaForOrderItem(
                        $lockedOrder,
                        $oldItem,
                        (int) $op['old_quantity'],
                        (int) $op['old_quantity'],
                        $amendmentNumber,
                        $actor
                    );
                    $actualCogsDelta = round($actualCogsDelta + $res['cogs_delta'], 2);

                    $oldItem->update([
                        'cogs_total' => 0.00,
                        'cogs_unit_cost' => 0.00,
                        'gross_profit' => 0.00,
                    ]);
                    $oldItem->delete();

                    $op['cogs_delta'] = $res['cogs_delta'];
                    $appliedDiffs[$key] = $op;
                } elseif ($op['action'] === 'qty_decreased') {
                    /** @var OrderItem $oldItem */
                    $oldItem = $oldByKey->get($key);
                    $releaseQty = (int) $op['old_quantity'] - (int) $op['new_quantity'];
                    $res = InventoryCostingService::releaseDeltaForOrderItem(
                        $lockedOrder,
                        $oldItem,
                        $releaseQty,
                        (int) $op['old_quantity'],
                        $amendmentNumber,
                        $actor
                    );
                    $actualCogsDelta = round($actualCogsDelta + $res['cogs_delta'], 2);

                    $newLineTotal = $op['new_total_price'];
                    $newLineCogs = max(0.00, round((float) $oldItem->cogs_total + $res['cogs_delta'], 2));
                    $oldItem->update([
                        'unit_price' => $op['new_unit_price'],
                        'original_unit_price' => $op['original_unit_price'],
                        'is_price_overridden' => $op['is_price_overridden'],
                        'override_reason' => $op['override_reason'],
                        'quantity' => $op['new_quantity'],
                        'total_price' => $newLineTotal,
                        'discount_amount' => $op['new_discount_amount'],
                        'promo_discount_amount' => $op['new_promo_discount_amount'],
                        'manual_discount_type' => $op['new_manual_discount_type'],
                        'manual_discount_value' => $op['new_manual_discount_value'],
                        'manual_discount_amount' => $op['new_manual_discount_amount'],
                        'manual_discount_reason' => $op['new_manual_discount_reason'],
                        'order_manual_discount_amount' => $op['new_order_manual_discount_amount'],
                        'tax_amount' => $op['new_tax_amount'],
                        'net_total' => $op['new_net_total'],
                        'cogs_total' => $newLineCogs,
                        'cogs_unit_cost' => $op['new_quantity'] > 0 ? round($newLineCogs / $op['new_quantity'], 4) : 0.00,
                        'gross_profit' => round($newLineTotal - $newLineCogs, 2),
                    ]);

                    $op['cogs_delta'] = $res['cogs_delta'];
                    $appliedDiffs[$key] = $op;
                }
            }

            // Pass 2: Execute additions, quantity increases, price-only changes & preserve unchanged allocation updates
            foreach ($simulation['operations'] as $op) {
                $key = $op['key'];
                if ($op['action'] === 'added') {
                    $product = Product::with(['primaryImage', 'images'])->findOrFail($op['product_id']);
                    $variant = !empty($op['variant_id']) ? ProductVariant::findOrFail($op['variant_id']) : null;
                    $image = $product->primaryImage?->image_url ?? $product->images?->first()?->image_url;

                    /** @var OrderItem $newItem */
                    $newItem = $lockedOrder->items()->create([
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'product_name' => $product->name,
                        'product_sku' => $variant ? $variant->sku : $product->sku,
                        'product_image' => $image,
                        'variant_name' => $variant?->name,
                        'variant_attributes' => $variant?->variant_attributes,
                        'unit_price' => $op['new_unit_price'],
                        'original_unit_price' => $op['original_unit_price'],
                        'is_price_overridden' => $op['is_price_overridden'],
                        'override_reason' => $op['override_reason'],
                        'quantity' => $op['new_quantity'],
                        'discount_amount' => $op['new_discount_amount'],
                        'promo_discount_amount' => $op['new_promo_discount_amount'],
                        'manual_discount_type' => $op['new_manual_discount_type'],
                        'manual_discount_value' => $op['new_manual_discount_value'],
                        'manual_discount_amount' => $op['new_manual_discount_amount'],
                        'manual_discount_reason' => $op['new_manual_discount_reason'],
                        'order_manual_discount_amount' => $op['new_order_manual_discount_amount'],
                        'tax_amount' => $op['new_tax_amount'],
                        'total_price' => $op['new_total_price'],
                        'net_total' => $op['new_net_total'],
                    ]);

                    $res = InventoryCostingService::consumeDeltaForOrderItem(
                        $lockedOrder,
                        $newItem,
                        (int) $op['new_quantity'],
                        $amendmentNumber,
                        $actor
                    );
                    $actualCogsDelta = round($actualCogsDelta + $res['cogs_delta'], 2);

                    $newLineCogs = round($res['cogs_delta'], 2);
                    $newItem->update([
                        'cogs_total' => $newLineCogs,
                        'cogs_unit_cost' => $op['new_quantity'] > 0 ? round($newLineCogs / $op['new_quantity'], 4) : 0.00,
                        'gross_profit' => round($op['new_total_price'] - $newLineCogs, 2),
                    ]);

                    $op['cogs_delta'] = $res['cogs_delta'];
                    $appliedDiffs[$key] = $op;
                } elseif ($op['action'] === 'qty_increased') {
                    /** @var OrderItem $oldItem */
                    $oldItem = $oldByKey->get($key);
                    $addQty = (int) $op['new_quantity'] - (int) $op['old_quantity'];

                    $res = InventoryCostingService::consumeDeltaForOrderItem(
                        $lockedOrder,
                        $oldItem,
                        $addQty,
                        $amendmentNumber,
                        $actor
                    );
                    $actualCogsDelta = round($actualCogsDelta + $res['cogs_delta'], 2);

                    $newLineTotal = $op['new_total_price'];
                    $newLineCogs = round((float) $oldItem->cogs_total + $res['cogs_delta'], 2);
                    $oldItem->update([
                        'unit_price' => $op['new_unit_price'],
                        'original_unit_price' => $op['original_unit_price'],
                        'is_price_overridden' => $op['is_price_overridden'],
                        'override_reason' => $op['override_reason'],
                        'quantity' => $op['new_quantity'],
                        'total_price' => $newLineTotal,
                        'discount_amount' => $op['new_discount_amount'],
                        'promo_discount_amount' => $op['new_promo_discount_amount'],
                        'manual_discount_type' => $op['new_manual_discount_type'],
                        'manual_discount_value' => $op['new_manual_discount_value'],
                        'manual_discount_amount' => $op['new_manual_discount_amount'],
                        'manual_discount_reason' => $op['new_manual_discount_reason'],
                        'order_manual_discount_amount' => $op['new_order_manual_discount_amount'],
                        'tax_amount' => $op['new_tax_amount'],
                        'net_total' => $op['new_net_total'],
                        'cogs_total' => $newLineCogs,
                        'cogs_unit_cost' => $op['new_quantity'] > 0 ? round($newLineCogs / $op['new_quantity'], 4) : 0.00,
                        'gross_profit' => round($newLineTotal - $newLineCogs, 2),
                    ]);

                    $op['cogs_delta'] = $res['cogs_delta'];
                    $appliedDiffs[$key] = $op;
                } elseif (in_array($op['action'], ['price_changed', 'discount_changed', 'unchanged'], true)) {
                    /** @var OrderItem $oldItem */
                    $oldItem = $oldByKey->get($key);
                    $newLineTotal = $op['new_total_price'];
                    $lineCogs = round((float) ($oldItem->cogs_total ?? 0.00), 2);
                    $oldItem->update([
                        'unit_price' => $op['new_unit_price'],
                        'original_unit_price' => $op['original_unit_price'],
                        'is_price_overridden' => $op['is_price_overridden'],
                        'override_reason' => $op['override_reason'],
                        'total_price' => $newLineTotal,
                        'discount_amount' => $op['new_discount_amount'],
                        'promo_discount_amount' => $op['new_promo_discount_amount'],
                        'manual_discount_type' => $op['new_manual_discount_type'],
                        'manual_discount_value' => $op['new_manual_discount_value'],
                        'manual_discount_amount' => $op['new_manual_discount_amount'],
                        'manual_discount_reason' => $op['new_manual_discount_reason'],
                        'order_manual_discount_amount' => $op['new_order_manual_discount_amount'],
                        'tax_amount' => $op['new_tax_amount'],
                        'net_total' => $op['new_net_total'],
                        'gross_profit' => round($newLineTotal - $lineCogs, 2),
                    ]);

                    if (in_array($op['action'], ['price_changed', 'discount_changed'], true)) {
                        $op['cogs_delta'] = 0.00;
                        $appliedDiffs[$key] = $op;
                    }
                }
            }

            // Reload active items to recompute exact order COGS & totals
            $activeItems = $lockedOrder->items()->get();
            $newOrderCogs = round((float) $activeItems->sum('cogs_total'), 2);
            $afterFinancials = $simulation['after'];
            $newTotalAmount = (float) $afterFinancials['total_amount'];
            $oldStoreCredit = (float) ($lockedOrder->store_credit_amount ?? 0.00);
            $newStoreCredit = (float) $afterFinancials['store_credit_amount'];
            $excessCheckoutStoreCredit = max(0.00, round($oldStoreCredit - $newStoreCredit, 2));

            $newPromotionDetails = $afterFinancials['promotion_discount_details'] ?? [];
            $newPromotionId = array_key_exists('promotion_id', $afterFinancials)
                ? $afterFinancials['promotion_id']
                : $lockedOrder->promotion_id;

            $lockedOrder->update([
                'subtotal' => $afterFinancials['subtotal'],
                'discount_amount' => $afterFinancials['discount_amount'],
                'promo_discount_amount' => $afterFinancials['promo_discount_amount'],
                'manual_discount_amount' => $afterFinancials['manual_discount_amount'],
                'order_manual_discount' => $afterFinancials['order_manual_discount'],
                'additional_charges' => $afterFinancials['additional_charges'],
                'additional_charges_total' => $afterFinancials['additional_charges_total'],
                'shipping_amount' => $afterFinancials['shipping_amount'],
                'tax_amount' => $afterFinancials['tax_amount'],
                'store_credit_amount' => $newStoreCredit,
                'total_amount' => $newTotalAmount,
                'cogs_amount' => $newOrderCogs,
                'gross_profit' => round($newTotalAmount - $newOrderCogs, 2),
                'promotion_id' => $newPromotionId,
                'promotion_discount_details' => $newPromotionDetails,
            ]);

            if ($excessCheckoutStoreCredit > 0 && $lockedOrder->user) {
                StoreCreditService::credit(
                    $lockedOrder->user,
                    $excessCheckoutStoreCredit,
                    "Checkout store credit restored on amendment {$amendmentNumber} for Order #{$lockedOrder->order_number}: {$reason}",
                    'refund',
                    'OrderAmendment',
                    $amendmentNumber,
                    $actor
                );
            }

            // Persist immutable amendment row first so journal entries & refund records can link $amendment->id
            $amendment = OrderAmendment::create([
                'order_id' => $lockedOrder->id,
                'amendment_number' => $amendmentNumber,
                'idempotency_key' => $idemKey,
                'actor_user_id' => $actor->id,
                'order_number_snapshot' => $lockedOrder->order_number,
                'reason' => $reason,
                'internal_notes' => $internalNotes,
                'repricing_mode' => $simulation['repricing_mode'],
                'shipping_mode' => $simulation['shipping_mode'],
                'subtotal_delta' => $simulation['deltas']['subtotal_delta'],
                'discount_delta' => $simulation['deltas']['discount_delta'],
                'additional_charges_delta' => $simulation['deltas']['additional_charges_delta'],
                'shipping_delta' => $simulation['deltas']['shipping_delta'],
                'tax_delta' => $simulation['deltas']['tax_delta'],
                'store_credit_delta' => $simulation['deltas']['store_credit_delta'],
                'total_delta' => $simulation['deltas']['total_delta'],
                'cogs_delta' => $actualCogsDelta,
                'before_snapshot' => $beforeSnapshot,
                'after_snapshot' => array_merge($afterFinancials, [
                    'cogs_amount' => $newOrderCogs,
                    'overpayment_amount' => $overpayment,
                    'overpayment_handling' => $overpayment > 0 ? $overpaymentHandling : null,
                    'refund_channel' => ($overpayment > 0 && $overpaymentHandling === 'cash_refund') ? $refundChannel : null,
                    'request_fingerprint' => $requestFingerprint,
                ]),
                'item_diffs' => array_values($appliedDiffs),
            ]);

            $settlementJe = null;
            if ($overpayment > 0 && in_array($overpaymentHandling, ['cash_refund', 'store_credit'], true)) {
                $paymentMethodLabel = $overpaymentHandling === 'store_credit' ? 'store_credit' : $refundChannel;

                if ($overpaymentHandling === 'store_credit') {
                    StoreCreditService::credit(
                        $lockedOrder->user,
                        $overpayment,
                        "Overpayment converted to store credit on {$amendmentNumber} (Order #{$lockedOrder->order_number}): {$reason}",
                        'refund',
                        'OrderAmendment',
                        (string) $amendment->id,
                        $actor
                    );
                }

                // Append a new refund OrderPayment record (never mutate historical payment rows)
                $refundPayment = $lockedOrder->payments()->create([
                    'payment_number' => OrderPayment::generatePaymentNumber(),
                    'payment_method' => $paymentMethodLabel,
                    'provider' => 'amendment_overpayment',
                    'transaction_id' => $amendmentNumber,
                    'amount' => $overpayment,
                    'currency' => 'BDT',
                    'status' => 'completed',
                    'type' => 'refund',
                    'collected_at' => now(),
                    'notes' => "Pre-delivery overpayment ({$overpaymentHandling}) settled via {$amendmentNumber}: {$reason}",
                    'created_by_user_id' => $actor->id,
                ]);

                $lockedOrder->update([
                    'amount_refunded' => round((float) ($lockedOrder->amount_refunded ?? 0.00) + $overpayment, 2),
                ]);

                $settlementJe = AccountingService::postAmendmentOverpaymentSettlement(
                    $amendment,
                    $lockedOrder->fresh(),
                    $refundPayment,
                    $overpaymentHandling,
                    $overpayment,
                    $refundChannel,
                    $actor
                );
            }

            // Optional immediate supplemental collection for upward amendments
            if (!empty($input['supplemental_payment']) && is_array($input['supplemental_payment'])) {
                $supAmount = round((float) ($input['supplemental_payment']['amount'] ?? 0), 2);
                $supMethod = strtolower(trim((string) ($input['supplemental_payment']['payment_method'] ?? $lockedOrder->payment_method ?? 'cash')));
                $supRef = $input['supplemental_payment']['transaction_id'] ?? $input['supplemental_payment']['reference'] ?? null;
                $lockedOrder->refresh();
                $outstanding = round((float) $lockedOrder->outstanding_balance, 2);

                if ($supAmount <= 0 || $supAmount > ($outstanding + 0.01)) {
                    throw new InvalidArgumentException(
                        "Supplemental collection amount (৳{$supAmount}) must be positive and cannot exceed remaining balance (৳{$outstanding})."
                    );
                }

                $lockedOrder->recordPayment(
                    amount: $supAmount,
                    paymentMethod: $supMethod,
                    type: ($supAmount + 0.01 >= $outstanding) ? 'full_payment' : 'partial_payment',
                    provider: 'manual',
                    transactionId: $supRef,
                    notes: "Supplemental payment for amendment {$amendmentNumber} by {$actor->name}",
                    userId: $actor->id,
                    status: 'completed'
                );
            }

            $lockedOrder->refresh();
            $lockedOrder->recalculatePaymentStatus();

            // Supersede old issued invoice and issue new linked revision inside the same transaction
            $invoicePair = $this->salesInvoiceService->supersedeAndReissueForAmendment(
                $lockedOrder->fresh(['items.product', 'items.variant']),
                $actor->id,
                $reason,
                $amendmentNumber
            );

            // Attach invoice links on the newly created OrderAmendment directly via query builder
            // before commit since OrderAmendment::updating intentionally prevents user-level mutation
            DB::table('order_amendments')
                ->where('id', $amendment->id)
                ->update([
                    'previous_invoice_id' => $invoicePair['previous']?->id,
                    'new_invoice_id' => $invoicePair['current']?->id,
                ]);

            $freshAmendment = $amendment->fresh(['actor:id,name', 'previousInvoice', 'newInvoice']);

            OrderTimelineService::recordEvent(
                order: $lockedOrder,
                eventType: 'order_amended',
                title: "Order Edited ({$amendmentNumber})",
                description: "Order edited by {$actor->name}. Reason: {$reason}. Total: ৳" . number_format((float) $beforeSnapshot['total_amount'], 2) . " → ৳" . number_format($newTotalAmount, 2) . ".",
                actorName: $actor->name,
                iconType: 'edit',
                metadata: [
                    'amendment_number' => $amendmentNumber,
                    'previous_invoice_number' => $invoicePair['previous']?->invoice_number,
                    'new_invoice_number' => $invoicePair['current']?->invoice_number,
                    'total_delta' => $simulation['deltas']['total_delta'],
                ]
            );

            AuditLog::log(
                $actor,
                'order.amended',
                'Order',
                $lockedOrder->id,
                "Order #{$lockedOrder->order_number} amended ({$amendmentNumber}): {$reason}",
                $beforeSnapshot,
                $freshAmendment->after_snapshot
            );

            $overriddenOps = collect($appliedDiffs)->filter(fn ($d) => !empty($d['is_price_overridden']))->values()->all();
            if (!empty($overriddenOps)) {
                AuditLog::log(
                    $actor,
                    'order.price_override',
                    'Order',
                    $lockedOrder->id,
                    "Staff {$actor->name} applied price override(s) during {$amendmentNumber} on Order #{$lockedOrder->order_number}.",
                    null,
                    ['amendment_number' => $amendmentNumber, 'overrides' => $overriddenOps]
                );
            }

            return [
                'idempotent_replay' => false,
                'amendment' => $freshAmendment,
                'order' => $lockedOrder->fresh([
                    'items.product',
                    'items.variant',
                    'activeSalesInvoice',
                    'salesInvoice',
                    'salesInvoices',
                    'payments',
                    'amendments',
                ]),
                'previous_invoice' => $invoicePair['previous'],
                'current_invoice' => $invoicePair['current'],
                'journal_entry' => $settlementJe,
            ];
        });
    }

    /**
     * Collect supplemental payment on an amended pre-delivery order up to its remaining balance.
     *
     * @return array{payment: OrderPayment, order: Order}
     */
    public function collectSupplementalPayment(Order $order, array $input, User $actor): array
    {
        return DB::transaction(function () use ($order, $input, $actor) {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if (in_array($lockedOrder->order_status, ['cancelled', 'refunded', 'returned'], true)) {
                throw new InvalidArgumentException("Cannot collect supplemental payment on {$lockedOrder->order_status} Order #{$lockedOrder->order_number}.");
            }

            if (!$lockedOrder->amendments()->exists()) {
                throw new InvalidArgumentException("Supplemental amendment collection is only available on amended orders.");
            }

            PeriodLockGuard::assertOpen(now()->toDateString());

            $outstanding = round((float) $lockedOrder->outstanding_balance, 2);
            $amount = round((float) ($input['amount'] ?? 0), 2);
            if ($amount <= 0) {
                throw new InvalidArgumentException('Supplemental payment amount must be greater than zero.');
            }
            if ($outstanding <= 0 || $amount > ($outstanding + 0.01)) {
                throw new InvalidArgumentException("Supplemental payment (৳{$amount}) exceeds outstanding balance (৳{$outstanding}).");
            }

            $method = strtolower(trim((string) ($input['payment_method'] ?? $lockedOrder->payment_method ?? 'cash')));
            $reference = isset($input['transaction_id']) ? trim((string) $input['transaction_id']) : ($input['reference'] ?? null);
            $notes = $input['notes'] ?? "Supplemental payment recorded after amendment by {$actor->name}";

            $payment = $lockedOrder->recordPayment(
                amount: $amount,
                paymentMethod: $method,
                type: ($amount + 0.01 >= $outstanding) ? 'full_payment' : 'partial_payment',
                provider: 'manual',
                transactionId: $reference,
                notes: $notes,
                userId: $actor->id,
                status: 'completed'
            );

            OrderTimelineService::recordEvent(
                order: $lockedOrder,
                eventType: 'accounting_adjusted',
                title: "Supplemental Payment Collected (৳" . number_format($amount, 2) . ")",
                description: "Supplemental {$method} collection recorded after amendment by {$actor->name}.",
                actorName: $actor->name,
                iconType: 'dollar'
            );

            AuditLog::log(
                $actor,
                'order.amendment_payment_collected',
                'Order',
                $lockedOrder->id,
                "Collected supplemental payment ৳{$amount} ({$method}) for amended Order #{$lockedOrder->order_number}.",
                null,
                $payment->toArray()
            );

            return [
                'payment' => $payment,
                'order' => $lockedOrder->fresh(['items', 'payments', 'activeSalesInvoice', 'salesInvoice', 'amendments']),
            ];
        });
    }

    /**
     * Build full deterministic simulation of item diffs, stock/FIFO deltas, taxes, discounts, shipping, and settlement.
     */
    private function buildSimulation(Order $order, array $input, User $actor, bool $strictCommit): array
    {
        $submittedItems = $input['items'] ?? [];
        if (!is_array($submittedItems) || count($submittedItems) < 1) {
            throw new InvalidArgumentException('An amended order must contain at least one item. Use order cancellation to cancel the entire order.');
        }

        $repricingMode = (string) ($input['repricing_mode'] ?? 'preserve_discount');
        if (!in_array($repricingMode, self::VALID_REPRICING_MODES, true)) {
            throw new InvalidArgumentException("Invalid repricing_mode '{$repricingMode}'.");
        }

        $shippingMode = (string) ($input['shipping_mode'] ?? 'preserve');
        if (!in_array($shippingMode, self::VALID_SHIPPING_MODES, true)) {
            throw new InvalidArgumentException("Invalid shipping_mode '{$shippingMode}'.");
        }

        // Duplicate line guard in target payload
        $seenKeys = [];
        foreach ($submittedItems as $line) {
            $pId = (int) ($line['product_id'] ?? 0);
            $vId = !empty($line['variant_id']) ? (int) $line['variant_id'] : null;
            $key = $this->itemKey($pId, $vId);
            if (isset($seenKeys[$key])) {
                throw new InvalidArgumentException('Duplicate product/variant line in amendment payload. Combine quantities onto a single row.');
            }
            $seenKeys[$key] = true;
        }

        $oldItemsByKey = $order->items->keyBy(fn (OrderItem $i) => $this->itemKey($i->product_id, $i->variant_id));
        $warnings = [];
        $blockingErrors = [];
        $operations = [];
        $stockImpacts = [];
        $newSubtotal = 0.00;
        $estimatedCogsDelta = 0.00;
        $hasAnyChange = false;

        // Track target items
        $hydratedNewLines = [];
        foreach ($submittedItems as $line) {
            $productId = (int) $line['product_id'];
            $variantId = !empty($line['variant_id']) ? (int) $line['variant_id'] : null;
            $newQty = (int) ($line['quantity'] ?? 0);
            if ($newQty < 1) {
                throw new InvalidArgumentException('Item quantity must be at least 1. Omit removed items from the items list.');
            }

            $key = $this->itemKey($productId, $variantId);
            /** @var ?OrderItem $oldItem */
            $oldItem = $oldItemsByKey->get($key);

            $product = Product::find($productId);
            if (!$product) {
                throw new InvalidArgumentException("Product ID {$productId} was not found.");
            }

            $variant = null;
            if ($variantId !== null) {
                $variant = ProductVariant::where('id', $variantId)->where('product_id', $product->id)->first();
                if (!$variant) {
                    throw new InvalidArgumentException("Variant ID {$variantId} does not belong to product '{$product->name}'.");
                }
            } elseif ($product->variants()->where('is_active', true)->exists() && !$oldItem) {
                throw new InvalidArgumentException("Product '{$product->name}' requires selecting an active variant.");
            }

            $oldQty = $oldItem ? (int) $oldItem->quantity : 0;
            $isIncreasingOrAdding = ($oldItem === null) || ($newQty > $oldQty);

            if ($isIncreasingOrAdding) {
                if (!$product->is_active) {
                    $msg = "Product '{$product->name}' is inactive and cannot be added or increased.";
                    if ($strictCommit) {
                        throw new InvalidArgumentException($msg);
                    }
                    $blockingErrors[] = $msg;
                }
                if ($variant && !$variant->is_active) {
                    $msg = "Variant '{$variant->name}' is inactive and cannot be added or increased.";
                    if ($strictCommit) {
                        throw new InvalidArgumentException($msg);
                    }
                    $blockingErrors[] = $msg;
                }
            }

            $cataloguePrice = $variant ? (float) $variant->effective_price : (float) $product->price;
            $defaultUnitPrice = $oldItem ? (float) $oldItem->unit_price : $cataloguePrice;

            $hasExplicitPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null && $line['unit_price'] !== '';
            $submittedPrice = $hasExplicitPrice ? round((float) $line['unit_price'], 2) : null;

            $newUnitPrice = $defaultUnitPrice;
            $originalUnitPrice = $oldItem ? ($oldItem->original_unit_price ?? $cataloguePrice) : $cataloguePrice;
            $isPriceOverridden = $oldItem ? (bool) $oldItem->is_price_overridden : false;
            $overrideReason = $oldItem ? $oldItem->override_reason : null;

            $priceChangedByUser = false;
            if ($submittedPrice !== null && abs($submittedPrice - $defaultUnitPrice) > 0.001) {
                if (!$actor->isSuperAdmin() && !$actor->isAdmin() && !$actor->hasPermission('orders.price_override')) {
                    throw new AuthorizationException('Unauthorized price override. Missing required permission: orders.price_override');
                }

                if ($submittedPrice <= 0) {
                    throw new InvalidArgumentException('Zero or negative price overrides are prohibited.');
                }

                $overrideReasonInput = trim((string) ($line['price_override_reason'] ?? ($input['price_override_reason'] ?? '')));
                if (strlen($overrideReasonInput) < 5) {
                    throw new InvalidArgumentException('A valid price override reason (minimum 5 characters) is required when changing item unit prices.');
                }

                $newUnitPrice = $submittedPrice;
                $isPriceOverridden = abs($submittedPrice - $cataloguePrice) > 0.001;
                $overrideReason = $isPriceOverridden ? $overrideReasonInput : null;
                $priceChangedByUser = true;
            }

            $lineTotal = round($newUnitPrice * $newQty, 2);
            $newSubtotal = round($newSubtotal + $lineTotal, 2);

            // Item-level manual discount parsing (omitted key on existing item preserves existing; explicit 'none'/null removes)
            $oldItemManualType = $oldItem?->manual_discount_type;
            $oldItemManualVal = $oldItem?->manual_discount_value !== null ? round((float) $oldItem->manual_discount_value, 2) : null;
            $oldItemManualReason = $oldItem?->manual_discount_reason;

            $hasItemDiscKey = array_key_exists('manual_discount_type', $line);
            if ($hasItemDiscKey) {
                $rawType = strtolower(trim((string) ($line['manual_discount_type'] ?? '')));
                if ($rawType === '' || $rawType === 'none') {
                    $newItemManualType = null;
                    $newItemManualVal = null;
                    $newItemManualReason = null;
                } elseif (in_array($rawType, ['percentage', 'fixed'], true)) {
                    $val = round((float) ($line['manual_discount_value'] ?? 0), 2);
                    if ($val <= 0) {
                        throw new InvalidArgumentException("Item manual discount value for '{$product->name}' must be greater than zero.");
                    }
                    if ($rawType === 'percentage' && $val > 100) {
                        throw new InvalidArgumentException("Item manual discount percentage for '{$product->name}' cannot exceed 100%.");
                    }
                    $discReason = trim((string) ($line['manual_discount_reason'] ?? ''));
                    if (strlen($discReason) < 3) {
                        throw new InvalidArgumentException("A manual discount reason (minimum 3 characters) is required for '{$product->name}'.");
                    }
                    $newItemManualType = $rawType;
                    $newItemManualVal = $val;
                    $newItemManualReason = $discReason;
                } else {
                    throw new InvalidArgumentException("Invalid manual_discount_type '{$rawType}' for '{$product->name}'.");
                }
            } else {
                $newItemManualType = $oldItemManualType;
                $newItemManualVal = $oldItemManualVal;
                $newItemManualReason = $oldItemManualReason;
            }

            $itemManualChanged = ($newItemManualType !== $oldItemManualType)
                || (round((float) ($newItemManualVal ?? 0), 2) !== round((float) ($oldItemManualVal ?? 0), 2))
                || ((string) ($newItemManualReason ?? '') !== (string) ($oldItemManualReason ?? ''));

            $deltaQty = $newQty - $oldQty;
            $action = 'unchanged';
            $lineCogsDelta = 0.00;
            $availableStock = $variant ? (int) $variant->stock_quantity : (int) $product->stock_quantity;

            if ($oldItem === null) {
                $action = 'added';
                $hasAnyChange = true;
                $sim = InventoryCostingService::simulateConsumeDelta($product, $variant, $newQty);
                $lineCogsDelta = $sim['cogs_delta'];
                if ($availableStock < $newQty) {
                    $label = $variant ? "{$product->name} ({$variant->name})" : $product->name;
                    $msg = "Insufficient stock for '{$label}'. Available: {$availableStock}, requested: {$newQty}.";
                    if ($strictCommit) {
                        throw new InvalidArgumentException($msg);
                    }
                    $blockingErrors[] = $msg;
                }
            } elseif ($deltaQty > 0) {
                $action = 'qty_increased';
                $hasAnyChange = true;
                $sim = InventoryCostingService::simulateConsumeDelta($product, $variant, $deltaQty);
                $lineCogsDelta = $sim['cogs_delta'];
                if ($availableStock < $deltaQty) {
                    $label = $variant ? "{$product->name} ({$variant->name})" : $product->name;
                    $msg = "Insufficient stock for '{$label}'. Available: {$availableStock}, requested additional: {$deltaQty}.";
                    if ($strictCommit) {
                        throw new InvalidArgumentException($msg);
                    }
                    $blockingErrors[] = $msg;
                }
            } elseif ($deltaQty < 0) {
                $action = 'qty_decreased';
                $hasAnyChange = true;
                $sim = InventoryCostingService::simulateReleaseDelta($oldItem, abs($deltaQty), $oldQty);
                $lineCogsDelta = $sim['cogs_delta'];
            } elseif ($priceChangedByUser) {
                $action = 'price_changed';
                $hasAnyChange = true;
            } elseif ($itemManualChanged) {
                $action = 'discount_changed';
                $hasAnyChange = true;
            }

            $estimatedCogsDelta = round($estimatedCogsDelta + $lineCogsDelta, 2);

            $stockImpacts[] = [
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'sku' => $variant ? $variant->sku : $product->sku,
                'name' => $product->name . ($variant ? " — {$variant->name}" : ''),
                'current_stock' => $availableStock,
                'stock_delta' => -$deltaQty,
                'projected_stock' => $availableStock - $deltaQty,
                'shortfall_units' => $deltaQty > $availableStock ? ($deltaQty - $availableStock) : 0,
            ];

            $hydratedNewLines[] = [
                'key' => $key,
                'action' => $action,
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'sku' => $variant ? $variant->sku : $product->sku,
                'product_name' => $product->name,
                'variant_name' => $variant?->name,
                'catalogue_price' => $cataloguePrice,
                'old_quantity' => $oldQty,
                'new_quantity' => $newQty,
                'delta_quantity' => $deltaQty,
                'old_unit_price' => $oldItem ? (float) $oldItem->unit_price : null,
                'new_unit_price' => $newUnitPrice,
                'original_unit_price' => $originalUnitPrice,
                'is_price_overridden' => $isPriceOverridden,
                'override_reason' => $overrideReason,
                'price_changed_by_user' => $priceChangedByUser,
                'old_total_price' => $oldItem ? (float) $oldItem->total_price : 0.00,
                'new_total_price' => $lineTotal,
                'old_manual_discount_type' => $oldItemManualType,
                'old_manual_discount_value' => $oldItemManualVal,
                'old_manual_discount_amount' => $oldItem ? round((float) ($oldItem->manual_discount_amount ?? 0), 2) : 0.00,
                'old_manual_discount_reason' => $oldItemManualReason,
                'new_manual_discount_type' => $newItemManualType,
                'new_manual_discount_value' => $newItemManualVal,
                'new_manual_discount_reason' => $newItemManualReason,
                'cogs_delta' => $lineCogsDelta,
            ];
        }

        // Removed existing items
        foreach ($oldItemsByKey as $key => $oldItem) {
            if (isset($seenKeys[$key])) {
                continue;
            }
            $hasAnyChange = true;
            $sim = InventoryCostingService::simulateReleaseDelta($oldItem, (int) $oldItem->quantity, (int) $oldItem->quantity);
            $estimatedCogsDelta = round($estimatedCogsDelta + $sim['cogs_delta'], 2);

            $product = $oldItem->product ?: Product::find($oldItem->product_id);
            $variant = $oldItem->variant_id ? ($oldItem->variant ?: ProductVariant::find($oldItem->variant_id)) : null;
            $currentStock = $variant ? (int) $variant->stock_quantity : (int) ($product?->stock_quantity ?? 0);

            $stockImpacts[] = [
                'product_id' => $oldItem->product_id,
                'variant_id' => $oldItem->variant_id,
                'sku' => $oldItem->product_sku,
                'name' => $oldItem->product_name . ($oldItem->variant_name ? " — {$oldItem->variant_name}" : ''),
                'current_stock' => $currentStock,
                'stock_delta' => +(int) $oldItem->quantity,
                'projected_stock' => $currentStock + (int) $oldItem->quantity,
                'shortfall_units' => 0,
            ];

            $operations[] = [
                'key' => $key,
                'action' => 'removed',
                'product_id' => $oldItem->product_id,
                'variant_id' => $oldItem->variant_id,
                'sku' => $oldItem->product_sku,
                'product_name' => $oldItem->product_name,
                'variant_name' => $oldItem->variant_name,
                'old_quantity' => (int) $oldItem->quantity,
                'new_quantity' => 0,
                'delta_quantity' => -(int) $oldItem->quantity,
                'old_unit_price' => (float) $oldItem->unit_price,
                'new_unit_price' => null,
                'old_total_price' => (float) $oldItem->total_price,
                'new_total_price' => 0.00,
                'new_discount_amount' => 0.00,
                'new_promo_discount_amount' => 0.00,
                'new_manual_discount_type' => null,
                'new_manual_discount_value' => null,
                'new_manual_discount_amount' => 0.00,
                'new_manual_discount_reason' => null,
                'new_order_manual_discount_amount' => 0.00,
                'new_tax_amount' => 0.00,
                'new_net_total' => 0.00,
                'cogs_delta' => $sim['cogs_delta'],
            ];
        }

        // Discount decomposition: separate existing promos from item & order manual discounts
        $oldSubtotal = round((float) $order->subtotal, 2);
        $oldTotalDiscount = round((float) $order->discount_amount, 2);
        $oldManualDiscountTotal = round((float) ($order->manual_discount_amount ?? 0.00), 2);
        $oldPromoDiscount = round((float) ($order->promo_discount_amount ?? 0.00), 2);
        if ($oldPromoDiscount <= 0 && $oldManualDiscountTotal <= 0 && $oldTotalDiscount > 0) {
            $oldPromoDiscount = $oldTotalDiscount;
        }
        $oldOrderManualDiscount = is_array($order->order_manual_discount) ? $order->order_manual_discount : null;
        $oldOrderManualAmount = round((float) ($oldOrderManualDiscount['amount'] ?? 0.00), 2);
        $oldItemManualTotal = round((float) $order->items->sum('manual_discount_amount'), 2);
        if ($oldItemManualTotal <= 0 && $oldManualDiscountTotal > $oldOrderManualAmount) {
            $oldItemManualTotal = round(max(0.00, $oldManualDiscountTotal - $oldOrderManualAmount), 2);
        }
        $oldCharges = is_array($order->additional_charges) ? array_values($order->additional_charges) : [];
        $oldChargesTotal = round((float) ($order->additional_charges_total ?? collect($oldCharges)->sum(fn ($c) => (float) ($c['amount'] ?? 0))), 2);
        $oldTaxableChargesTotal = $this->sumTaxableCharges($oldCharges);

        $newPromoDiscount = $this->resolveAmendedDiscount(
            $order,
            $repricingMode,
            $oldSubtotal,
            $oldPromoDiscount,
            $newSubtotal,
            $warnings
        );

        // Shipping computation
        $oldShipping = round((float) $order->shipping_amount, 2);
        $newShipping = $oldShipping;
        $shippingCalc = null;
        if ($shippingMode === 'recalculate') {
            $shippingCalc = ShippingZoneResolver::resolveAndCalculate(
                $order->shipping_address ?? [],
                $newSubtotal,
                $order->shipping_method
            );
            $newShipping = round((float) $shippingCalc['shipping_fee'], 2);
        } elseif ($shippingMode === 'override') {
            if (!array_key_exists('shipping_amount', $input) || $input['shipping_amount'] === null) {
                throw new InvalidArgumentException('shipping_amount is required when shipping_mode is override.');
            }
            $newShipping = max(0.00, round((float) $input['shipping_amount'], 2));
        }

        [$newPromotionDetails, $newPromotionId, $newShipping] = $this->synchronizePromotionDetails(
            $order,
            $repricingMode,
            $shippingMode,
            $newSubtotal,
            $oldPromoDiscount,
            $newPromoDiscount,
            $newShipping,
            $shippingCalc,
            $warnings
        );

        // Step 1: Allocate promotional discount across active items
        $allocInput = array_map(fn ($l) => [
            'product_id' => $l['product_id'],
            'line_total' => $l['new_total_price'],
        ], $hydratedNewLines);
        $promoAllocated = PromotionEngine::allocateDiscountToItems($allocInput, $newPromoDiscount, 0.0);

        // Step 2: Compute & validate item-level manual discounts (% or fixed BDT)
        $remainingAfterItemDiscounts = [];
        $newItemManualTotal = 0.00;
        foreach ($hydratedNewLines as $idx => &$lineRef) {
            $linePromo = min($lineRef['new_total_price'], round((float) ($promoAllocated[$idx]['discount_amount'] ?? 0.00), 2));
            $lineRef['new_promo_discount_amount'] = $linePromo;

            $maxItemEligible = max(0.00, round($lineRef['new_total_price'] - $linePromo, 2));
            $itemManualAmt = 0.00;
            if ($lineRef['new_manual_discount_type'] === 'percentage') {
                $itemManualAmt = round($lineRef['new_total_price'] * ((float) $lineRef['new_manual_discount_value'] / 100), 2);
            } elseif ($lineRef['new_manual_discount_type'] === 'fixed') {
                $itemManualAmt = round((float) $lineRef['new_manual_discount_value'], 2);
            }

            if ($itemManualAmt > $maxItemEligible + 0.001) {
                throw new InvalidArgumentException(
                    "Manual discount (৳" . number_format($itemManualAmt, 2) . ") for '{$lineRef['product_name']}' exceeds remaining eligible line value (৳" . number_format($maxItemEligible, 2) . ") after promotions."
                );
            }

            $itemManualAmt = min($maxItemEligible, $itemManualAmt);
            $lineRef['new_manual_discount_amount'] = $itemManualAmt;
            $newItemManualTotal = round($newItemManualTotal + $itemManualAmt, 2);
            $remainingAfterItemDiscounts[$idx] = max(0.00, round($lineRef['new_total_price'] - $linePromo - $itemManualAmt, 2));
        }
        unset($lineRef);

        // Step 3: Resolve order-level manual discount (% or fixed BDT) & allocate consistently across eligible items
        [$newOrderManualDiscount, $orderManualAllocated] = $this->resolveOrderManualDiscount(
            $order,
            $input,
            $remainingAfterItemDiscounts
        );
        $newOrderManualAmount = round((float) ($newOrderManualDiscount['amount'] ?? 0.00), 2);

        $newManualDiscountTotal = round($newItemManualTotal + $newOrderManualAmount, 2);
        $newDiscount = round($newPromoDiscount + $newManualDiscountTotal, 2);
        if ($newDiscount > $newSubtotal + 0.001) {
            throw new InvalidArgumentException('Total combined discounts cannot exceed merchandise subtotal.');
        }

        // Step 4: Additional order charges (fixed BDT or % of subtotal / after_discounts, duplicate guard, configurable taxability)
        $chargesResolution = $this->resolveAdditionalCharges(
            $order,
            $input,
            $newSubtotal,
            $newDiscount
        );
        $newCharges = $chargesResolution['charges'];
        $newChargesTotal = $chargesResolution['total'];
        $taxableChargesTotal = $chargesResolution['taxable_total'];

        // Step 5: Policy, discount limit & elevated approval checks
        $policyEvaluation = $this->enforcePricingPolicy(
            $actor,
            $hydratedNewLines,
            $newOrderManualDiscount,
            $newManualDiscountTotal,
            $newChargesTotal
        );

        // Step 6: Tax / VAT calculation (item net merchandise + taxable additional charges)
        $oldTax = round((float) $order->tax_amount, 2);
        $vatRate = 0.00;
        $oldTaxableBase = max(0.00, round($oldSubtotal - $oldTotalDiscount + $oldTaxableChargesTotal, 2));
        if (Setting::isVatEnabled()) {
            $vatRate = (float) Setting::getVatRate();
        } elseif ($oldTax > 0 && $oldTaxableBase > 0) {
            $vatRate = round(($oldTax / $oldTaxableBase) * 100, 4);
        }

        $merchandiseNet = max(0.00, round($newSubtotal - $newDiscount, 2));
        $itemsTaxTotal = $vatRate > 0 ? round($merchandiseNet * ($vatRate / 100), 2) : 0.00;
        $taxableBase = max(0.00, round($merchandiseNet + $taxableChargesTotal, 2));
        $newTax = $vatRate > 0 ? round($taxableBase * ($vatRate / 100), 2) : 0.00;
        $chargesTaxAmount = max(0.00, round($newTax - $itemsTaxTotal, 2));

        // Allocate item tax proportionally across item net totals
        $itemTaxRunning = 0.00;
        $lineCount = count($hydratedNewLines);
        foreach ($hydratedNewLines as $idx => $line) {
            $orderManAlloc = round((float) ($orderManualAllocated[$idx] ?? 0.00), 2);
            $lineTotalDisc = round($line['new_promo_discount_amount'] + $line['new_manual_discount_amount'] + $orderManAlloc, 2);
            $lineNetBeforeTax = max(0.00, round($line['new_total_price'] - $lineTotalDisc, 2));

            $lineTax = 0.00;
            if ($itemsTaxTotal > 0 && $merchandiseNet > 0) {
                $lineTax = ($idx === $lineCount - 1)
                    ? max(0.00, round($itemsTaxTotal - $itemTaxRunning, 2))
                    : round($itemsTaxTotal * ($lineNetBeforeTax / $merchandiseNet), 2);
                $itemTaxRunning = round($itemTaxRunning + $lineTax, 2);
            }

            $line['new_order_manual_discount_amount'] = $orderManAlloc;
            $line['new_discount_amount'] = $lineTotalDisc;
            $line['new_tax_amount'] = $lineTax;
            $line['new_net_total'] = round($lineNetBeforeTax + $lineTax, 2);
            $operations[] = $line;
        }

        $grossAfter = round($merchandiseNet + $newChargesTotal + $newShipping + $newTax, 2);
        $oldStoreCredit = round((float) ($order->store_credit_amount ?? 0.00), 2);
        $newStoreCredit = min($oldStoreCredit, $grossAfter);
        $newTotal = max(0.00, round($grossAfter - $newStoreCredit, 2));

        $oldTotal = round((float) $order->total_amount, 2);

        $hasPromoChange = $newPromotionDetails !== ($order->promotion_discount_details ?? []);
        $hasOrderManualChange = json_encode($newOrderManualDiscount) !== json_encode($oldOrderManualDiscount);
        $hasChargesChange = json_encode($newCharges) !== json_encode($oldCharges);

        if (
            !$hasAnyChange
            && !$hasPromoChange
            && !$hasOrderManualChange
            && !$hasChargesChange
            && abs($newDiscount - $oldTotalDiscount) < 0.001
            && abs($newChargesTotal - $oldChargesTotal) < 0.001
            && abs($newShipping - $oldShipping) < 0.001
            && abs($newTax - $oldTax) < 0.001
            && abs($newTotal - $oldTotal) < 0.001
        ) {
            $msg = 'No item, quantity, price, or financial changes detected compared to the current order.';
            if ($strictCommit) {
                throw new InvalidArgumentException($msg);
            }
            $blockingErrors[] = $msg;
        }

        $netHeldBefore = round((float) $order->net_applied_paid_amount, 2);
        $overpayment = max(0.00, round($netHeldBefore - $newTotal, 2));
        $shortfall = max(0.00, round($newTotal - $netHeldBefore, 2));

        if ($overpayment > 0) {
            $warnings[] = "Amended total (৳" . number_format($newTotal, 2) . ") is below net collected payments (৳" . number_format($netHeldBefore, 2) . "), creating an overpayment of ৳" . number_format($overpayment, 2) . ".";
        }

        $activeInv = $order->activeSalesInvoice ?: $order->salesInvoice;

        $before = [
            'order_status' => $order->order_status,
            'payment_status' => $order->payment_status,
            'invoice_id' => $activeInv?->id,
            'invoice_number' => $activeInv?->invoice_number,
            'invoice_revision' => $activeInv?->revision_number ?? 1,
            'subtotal' => $oldSubtotal,
            'discount_amount' => $oldTotalDiscount,
            'promo_discount_amount' => $oldPromoDiscount,
            'manual_discount_amount' => $oldManualDiscountTotal,
            'item_manual_discount_amount' => $oldItemManualTotal,
            'order_manual_discount_amount' => $oldOrderManualAmount,
            'order_manual_discount' => $oldOrderManualDiscount,
            'additional_charges' => $oldCharges,
            'additional_charges_total' => $oldChargesTotal,
            'taxable_additional_charges_total' => $oldTaxableChargesTotal,
            'shipping_amount' => $oldShipping,
            'tax_amount' => $oldTax,
            'store_credit_amount' => $oldStoreCredit,
            'total_amount' => $oldTotal,
            'cogs_amount' => round((float) ($order->cogs_amount ?? 0.00), 2),
            'paid_amount' => round((float) $order->paid_amount, 2),
            'net_applied_paid_amount' => $netHeldBefore,
            'outstanding_balance' => round((float) $order->outstanding_balance, 2),
            'promotion_id' => $order->promotion_id,
            'promotion_discount_details' => $order->promotion_discount_details ?? [],
            'items' => $order->items->map(fn (OrderItem $i) => [
                'order_item_id' => $i->id,
                'product_id' => $i->product_id,
                'variant_id' => $i->variant_id,
                'sku' => $i->product_sku,
                'product_name' => $i->product_name,
                'variant_name' => $i->variant_name,
                'quantity' => (int) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'original_unit_price' => $i->original_unit_price !== null ? (float) $i->original_unit_price : null,
                'is_price_overridden' => (bool) ($i->is_price_overridden ?? false),
                'override_reason' => $i->override_reason,
                'discount_amount' => (float) ($i->discount_amount ?? 0),
                'promo_discount_amount' => (float) ($i->promo_discount_amount ?? 0),
                'manual_discount_type' => $i->manual_discount_type,
                'manual_discount_value' => $i->manual_discount_value !== null ? (float) $i->manual_discount_value : null,
                'manual_discount_amount' => (float) ($i->manual_discount_amount ?? 0),
                'manual_discount_reason' => $i->manual_discount_reason,
                'order_manual_discount_amount' => (float) ($i->order_manual_discount_amount ?? 0),
                'total_price' => (float) $i->total_price,
            ])->values()->all(),
        ];

        $after = [
            'subtotal' => $newSubtotal,
            'discount_amount' => $newDiscount,
            'promo_discount_amount' => $newPromoDiscount,
            'manual_discount_amount' => $newManualDiscountTotal,
            'item_manual_discount_amount' => $newItemManualTotal,
            'order_manual_discount_amount' => $newOrderManualAmount,
            'order_manual_discount' => $newOrderManualDiscount,
            'additional_charges' => $newCharges,
            'additional_charges_total' => $newChargesTotal,
            'taxable_additional_charges_total' => $taxableChargesTotal,
            'vat_rate' => round($vatRate, 2),
            'charges_tax_amount' => $chargesTaxAmount,
            'shipping_amount' => $newShipping,
            'tax_amount' => $newTax,
            'store_credit_amount' => $newStoreCredit,
            'total_amount' => $newTotal,
            'projected_cogs_amount' => max(0.00, round((float) ($order->cogs_amount ?? 0.00) + $estimatedCogsDelta, 2)),
            'promotion_id' => $newPromotionId,
            'promotion_discount_details' => $newPromotionDetails,
            'items' => array_values(array_filter($operations, fn ($op) => $op['action'] !== 'removed')),
        ];

        $deltas = [
            'subtotal_delta' => round($newSubtotal - $oldSubtotal, 2),
            'discount_delta' => round($newDiscount - $oldTotalDiscount, 2),
            'additional_charges_delta' => round($newChargesTotal - $oldChargesTotal, 2),
            'shipping_delta' => round($newShipping - $oldShipping, 2),
            'tax_delta' => round($newTax - $oldTax, 2),
            'store_credit_delta' => round($newStoreCredit - $oldStoreCredit, 2),
            'total_delta' => round($newTotal - $oldTotal, 2),
            'cogs_delta' => $estimatedCogsDelta,
        ];

        $itemDiffs = collect($operations)
            ->filter(fn ($op) => $op['action'] !== 'unchanged')
            ->values()
            ->all();

        $financialImpact = [
            'net_applied_paid_before' => $netHeldBefore,
            'new_total' => $newTotal,
            'overpayment_amount' => $overpayment,
            'shortfall_amount' => $shortfall,
            'checkout_store_credit_restored' => max(0.00, round($oldStoreCredit - $newStoreCredit, 2)),
            'projected_payment_status' => $overpayment > 0
                ? 'paid'
                : ($netHeldBefore >= $newTotal && $newTotal > 0 ? 'paid' : ($netHeldBefore > 0 ? 'partially_paid' : 'pending')),
        ];

        return [
            'repricing_mode' => $repricingMode,
            'shipping_mode' => $shippingMode,
            'before' => $before,
            'after' => $after,
            'deltas' => $deltas,
            'item_diffs' => $itemDiffs,
            'operations' => $operations,
            'stock_impacts' => $stockImpacts,
            'financial_impact' => $financialImpact,
            'policy_evaluation' => $policyEvaluation,
            'warnings' => $warnings,
            'blocking_errors' => $blockingErrors,
        ];
    }

    private function resolveAmendedDiscount(
        Order $order,
        string $repricingMode,
        float $oldSubtotal,
        float $oldDiscount,
        float $newSubtotal,
        array &$warnings
    ): float {
        if ($repricingMode === 'clear_discount') {
            return 0.00;
        }

        if ($repricingMode === 'proportional') {
            if ($oldSubtotal <= 0 || $oldDiscount <= 0) {
                return 0.00;
            }
            return min($newSubtotal, round($oldDiscount * ($newSubtotal / $oldSubtotal), 2));
        }

        if ($repricingMode === 'recalculate_promotions') {
            $promo = $order->promotion_id ? Promotion::find($order->promotion_id) : null;
            if (!$promo) {
                return min($oldDiscount, $newSubtotal);
            }
            $minOrderAmt = $promo->min_order_amount ?? $promo->minimum_order_amount ?? null;
            $promoName = $promo->name ?? $promo->title ?? 'Promotion';
            if ($minOrderAmt && $newSubtotal < (float) $minOrderAmt) {
                $warnings[] = "Amended subtotal (৳" . number_format($newSubtotal, 2) . ") dropped below promotion '{$promoName}' minimum spend (৳" . number_format((float) $minOrderAmt, 2) . "); promotion discount set to ৳0.00.";
                return 0.00;
            }
            if ($promo->discount_type === 'percentage') {
                $calc = round($newSubtotal * ((float) $promo->discount_value / 100), 2);
                if ($promo->max_discount_amount) {
                    $calc = min($calc, (float) $promo->max_discount_amount);
                }
                return min($newSubtotal, $calc);
            }
            if (in_array($promo->discount_type, ['fixed', 'fixed_amount'], true)) {
                return min($newSubtotal, round((float) $promo->discount_value, 2));
            }
            return min($oldDiscount, $newSubtotal);
        }

        // Default: preserve_discount capped cleanly to newSubtotal
        if ($oldDiscount > $newSubtotal) {
            $warnings[] = "Existing discount (৳" . number_format($oldDiscount, 2) . ") capped to amended subtotal (৳" . number_format($newSubtotal, 2) . ").";
        }
        return min($oldDiscount, $newSubtotal);
    }

    /**
     * Keep promotion_discount_details & promotion_id synchronized with amended discount and shipping calculations,
     * preventing stale free_shipping or discount allocations from distorting postOrderSale() GL postings.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: ?int, 2: float}
     */
    private function synchronizePromotionDetails(
        Order $order,
        string $repricingMode,
        string $shippingMode,
        float $newSubtotal,
        float $oldDiscount,
        float $newDiscount,
        float $newShipping,
        ?array $shippingCalc,
        array &$warnings
    ): array {
        $existingDetails = is_array($order->promotion_discount_details) ? $order->promotion_discount_details : [];
        $discountEntries = [];
        $shippingEntries = [];

        foreach ($existingDetails as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (($entry['discount_type'] ?? '') === 'free_shipping') {
                $shippingEntries[] = $entry;
            } else {
                $discountEntries[] = $entry;
            }
        }

        // 1. Synchronize order/product discount allocations
        if ($repricingMode === 'clear_discount' || $newDiscount <= 0.001) {
            $discountEntries = [];
        } elseif ($repricingMode === 'recalculate_promotions' && $order->promotion_id) {
            $promo = Promotion::find($order->promotion_id);
            if ($promo && $promo->discount_type !== 'free_shipping') {
                $promoName = $promo->name ?? $promo->title ?? 'Promotion';
                $discountEntries = [[
                    'promotion_id' => $promo->id,
                    'title' => $promoName,
                    'discount_type' => $promo->discount_type,
                    'discount_amount' => round($newDiscount, 2),
                ]];
            } elseif (empty($discountEntries)) {
                $discountEntries = [];
            }
        } elseif (abs($newDiscount - $oldDiscount) > 0.001 && !empty($discountEntries)) {
            $entrySum = array_sum(array_map(fn ($e) => (float) ($e['discount_amount'] ?? 0), $discountEntries));
            if ($entrySum > 0) {
                $running = 0.00;
                $rescaled = [];
                $lastIdx = count($discountEntries) - 1;
                foreach ($discountEntries as $idx => $entry) {
                    $origAmt = (float) ($entry['discount_amount'] ?? 0);
                    $scaled = ($idx === $lastIdx)
                        ? round(max(0.00, $newDiscount - $running), 2)
                        : round($newDiscount * ($origAmt / $entrySum), 2);
                    $running = round($running + $scaled, 2);
                    if ($scaled > 0) {
                        $entry['discount_amount'] = $scaled;
                        $rescaled[] = $entry;
                    }
                }
                $discountEntries = $rescaled;
            }
        }

        // 2. Synchronize free_shipping eligibility & allocations
        if ($repricingMode === 'clear_discount' || $shippingMode === 'override') {
            $shippingEntries = [];
        } elseif ($shippingMode === 'recalculate') {
            $promo = $order->promotion_id ? Promotion::find($order->promotion_id) : null;
            if (
                $repricingMode === 'recalculate_promotions'
                && $promo
                && $promo->discount_type === 'free_shipping'
            ) {
                $minOrderAmt = $promo->min_order_amount ?? $promo->minimum_order_amount ?? null;
                $promoName = $promo->name ?? $promo->title ?? 'Promotion';
                if ($minOrderAmt && $newSubtotal < (float) $minOrderAmt) {
                    $warnings[] = "Amended subtotal (৳" . number_format($newSubtotal, 2) . ") dropped below free-shipping promotion '{$promoName}' minimum (৳" . number_format((float) $minOrderAmt, 2) . "); free shipping removed.";
                    $shippingEntries = [];
                } else {
                    $baseRate = round((float) ($shippingCalc['base_rate'] ?? $newShipping), 2);
                    $newShipping = 0.00;
                    $shippingEntries = $baseRate > 0 ? [[
                        'promotion_id' => $promo->id,
                        'title' => $promoName,
                        'discount_type' => 'free_shipping',
                        'discount_amount' => $baseRate,
                    ]] : [];
                }
            } else {
                // Zone shipping recalculated directly; remove stale promotional free-shipping records
                $shippingEntries = [];
            }
        } elseif ($shippingMode === 'preserve' && $repricingMode === 'recalculate_promotions' && !empty($shippingEntries)) {
            $promo = $order->promotion_id ? Promotion::find($order->promotion_id) : null;
            $minOrderAmt = $promo?->min_order_amount ?? $promo?->minimum_order_amount ?? null;
            $promoName = $promo?->name ?? $promo?->title ?? 'Promotion';
            if ($promo && $promo->discount_type === 'free_shipping' && $minOrderAmt && $newSubtotal < (float) $minOrderAmt) {
                $warnings[] = "Subtotal dropped below free-shipping promotion '{$promoName}' threshold while shipping_mode=preserve; stale free-shipping promo metadata cleared.";
                $shippingEntries = [];
            }
        } elseif ($newShipping > 0.001 && !empty($shippingEntries)) {
            // Positive shipping fee charged means free_shipping discount no longer applies cleanly
            $shippingEntries = [];
        }

        $merged = array_values(array_merge($discountEntries, $shippingEntries));
        $promoId = ($repricingMode === 'clear_discount' || empty($merged)) ? null : $order->promotion_id;

        return [$merged, $promoId, $newShipping];
    }

    private function collectSortedProductAndVariantIds(Order $order, array $submittedItems): array
    {
        $pIds = $order->items->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all();
        $vIds = $order->items->pluck('variant_id')->filter()->map(fn ($id) => (int) $id)->all();

        foreach ($submittedItems as $line) {
            if (!empty($line['product_id'])) {
                $pIds[] = (int) $line['product_id'];
            }
            if (!empty($line['variant_id'])) {
                $vIds[] = (int) $line['variant_id'];
            }
        }

        $pIds = array_values(array_unique($pIds));
        $vIds = array_values(array_unique($vIds));
        sort($pIds);
        sort($vIds);

        return [$pIds, $vIds];
    }

    private function itemKey(int $productId, ?int $variantId): string
    {
        return $productId . ':' . ($variantId ?? 0);
    }

    private function resolveOrderManualDiscount(Order $order, array $input, array $remainingPerLine): array
    {
        if (!array_key_exists('order_manual_discount', $input)) {
            $rawDiscount = is_array($order->order_manual_discount) ? $order->order_manual_discount : null;
        } else {
            $rawDiscount = $input['order_manual_discount'];
        }

        if ($rawDiscount === null || !is_array($rawDiscount) || empty($rawDiscount['type'])) {
            return [null, array_fill_keys(array_keys($remainingPerLine), 0.00)];
        }

        $type = strtolower(trim((string) $rawDiscount['type']));
        if (!in_array($type, ['percentage', 'fixed'], true)) {
            throw new InvalidArgumentException("Invalid order manual discount type '{$type}'.");
        }

        $value = round((float) ($rawDiscount['value'] ?? 0), 2);
        if ($value <= 0) {
            throw new InvalidArgumentException('Order-level manual discount value must be greater than zero.');
        }
        if ($type === 'percentage' && $value > 100) {
            throw new InvalidArgumentException('Order-level manual discount percentage cannot exceed 100%.');
        }

        $reason = trim((string) ($rawDiscount['reason'] ?? ''));
        if (strlen($reason) < 3) {
            throw new InvalidArgumentException('A mandatory reason (minimum 3 characters) is required for an order-level manual discount.');
        }

        $eligibleKeys = [];
        $eligibleBase = 0.00;
        foreach ($remainingPerLine as $idx => $rem) {
            if ($rem > 0.001) {
                $eligibleKeys[] = $idx;
                $eligibleBase = round($eligibleBase + $rem, 2);
            }
        }

        if ($eligibleBase <= 0.001) {
            throw new InvalidArgumentException('No remaining eligible merchandise value is available to apply an order-level manual discount.');
        }

        if ($type === 'percentage') {
            $amount = min($eligibleBase, round($eligibleBase * ($value / 100), 2));
        } else {
            if ($value > $eligibleBase + 0.001) {
                throw new InvalidArgumentException(
                    "Order-level manual discount (৳" . number_format($value, 2) . ") cannot exceed eligible merchandise balance (৳" . number_format($eligibleBase, 2) . ")."
                );
            }
            $amount = min($eligibleBase, $value);
        }

        // Pro-rata allocation across eligible items with penny remainder placed on final eligible line
        $allocated = array_fill_keys(array_keys($remainingPerLine), 0.00);
        $running = 0.00;
        $lastEligiblePos = count($eligibleKeys) - 1;
        foreach ($eligibleKeys as $pos => $idx) {
            $allocAmt = ($pos === $lastEligiblePos)
                ? max(0.00, round($amount - $running, 2))
                : round($amount * ($remainingPerLine[$idx] / $eligibleBase), 2);
            $allocated[$idx] = min($remainingPerLine[$idx], $allocAmt);
            $running = round($running + $allocated[$idx], 2);
        }

        return [[
            'type' => $type,
            'value' => $value,
            'calculation_basis' => 'after_item_discounts',
            'eligible_base' => $eligibleBase,
            'amount' => $amount,
            'reason' => $reason,
        ], $allocated];
    }

    private function resolveAdditionalCharges(Order $order, array $input, float $newSubtotal, float $newDiscount): array
    {
        $rawCharges = !array_key_exists('additional_charges', $input)
            ? (is_array($order->additional_charges) ? $order->additional_charges : [])
            : ($input['additional_charges'] ?? []);

        if (!is_array($rawCharges) || empty($rawCharges)) {
            return ['charges' => [], 'total' => 0.00, 'taxable_total' => 0.00];
        }

        $afterDiscountsBase = max(0.00, round($newSubtotal - $newDiscount, 2));
        $seenNames = [];
        $normalized = [];
        $total = 0.00;
        $taxableTotal = 0.00;

        foreach ($rawCharges as $idx => $charge) {
            if (!is_array($charge)) {
                continue;
            }
            $name = trim((string) ($charge['name'] ?? ''));
            if (strlen($name) < 2 || strlen($name) > 120) {
                throw new InvalidArgumentException('Additional charge name must be between 2 and 120 characters.');
            }
            $canonicalName = strtolower(preg_replace('/\s+/', ' ', $name));
            if (isset($seenNames[$canonicalName])) {
                throw new InvalidArgumentException("Duplicate additional charge '{$name}' is not allowed.");
            }
            $seenNames[$canonicalName] = true;

            $type = strtolower(trim((string) ($charge['type'] ?? 'fixed')));
            if (!in_array($type, ['percentage', 'fixed'], true)) {
                throw new InvalidArgumentException("Invalid additional charge type '{$type}' for '{$name}'.");
            }

            $value = round((float) ($charge['value'] ?? 0), 2);
            if ($value <= 0) {
                throw new InvalidArgumentException("Additional charge '{$name}' value must be greater than zero.");
            }
            if ($type === 'percentage' && $value > 100) {
                throw new InvalidArgumentException("Additional charge percentage for '{$name}' cannot exceed 100%.");
            }

            $basis = $type === 'fixed'
                ? 'fixed_order'
                : strtolower(trim((string) ($charge['calculation_basis'] ?? 'after_discounts')));
            if ($type === 'percentage' && !in_array($basis, ['subtotal', 'after_discounts'], true)) {
                throw new InvalidArgumentException("Invalid calculation_basis '{$basis}' for percentage charge '{$name}'.");
            }

            $reason = trim((string) ($charge['reason'] ?? ''));
            if (strlen($reason) < 3) {
                throw new InvalidArgumentException("A mandatory reason (minimum 3 characters) is required for additional charge '{$name}'.");
            }

            $isTaxable = !empty($charge['is_taxable']);
            $chargeType = strtolower(trim((string) ($charge['charge_type'] ?? 'other_income')));
            if (!array_key_exists($chargeType, self::CHARGE_TYPE_COA_MAP)) {
                throw new InvalidArgumentException("Invalid additional charge_type '{$chargeType}' for '{$name}'.");
            }
            $accountCode = self::CHARGE_TYPE_COA_MAP[$chargeType];
            if ($accountCode === '4010' && $order->order_source === 'pos') {
                $accountCode = '4020';
            }

            $basisAmount = $type === 'fixed'
                ? $value
                : ($basis === 'subtotal' ? $newSubtotal : $afterDiscountsBase);
            $amount = $type === 'fixed'
                ? $value
                : round($basisAmount * ($value / 100), 2);

            $normalized[] = [
                'key' => $charge['key'] ?? ('chg_' . ($idx + 1) . '_' . substr(md5($canonicalName), 0, 6)),
                'name' => $name,
                'charge_type' => $chargeType,
                'account_code' => $accountCode,
                'type' => $type,
                'value' => $value,
                'calculation_basis' => $basis,
                'basis_amount' => $basisAmount,
                'amount' => $amount,
                'is_taxable' => $isTaxable,
                'reason' => $reason,
            ];

            $total = round($total + $amount, 2);
            if ($isTaxable) {
                $taxableTotal = round($taxableTotal + $amount, 2);
            }
        }

        return [
            'charges' => $normalized,
            'total' => $total,
            'taxable_total' => $taxableTotal,
        ];
    }

    private function sumTaxableCharges($charges): float
    {
        if (!is_array($charges)) {
            return 0.00;
        }
        $sum = 0.00;
        foreach ($charges as $c) {
            if (!empty($c['is_taxable'])) {
                $sum = round($sum + (float) ($c['amount'] ?? 0.00), 2);
            }
        }
        return $sum;
    }

    /**
     * Enforce staff vs manager/approver thresholds on manual discounts, price concessions, and extra charges.
     *
     * @throws AuthorizationException
     */
    private function enforcePricingPolicy(
        User $actor,
        array $lines,
        ?array $orderManualDiscount,
        float $totalManualDiscount,
        float $totalAdditionalCharges
    ): array {
        $policy = $this->getPricingPolicy($actor);
        $violations = [];
        $priceConcessionTotal = 0.00;

        foreach ($lines as $line) {
            $cataloguePrice = (float) ($line['catalogue_price'] ?? $line['new_unit_price']);
            $newUnitPrice = (float) $line['new_unit_price'];
            $qty = (int) $line['new_quantity'];
            if (!empty($line['price_changed_by_user']) && $cataloguePrice > 0 && $newUnitPrice < $cataloguePrice) {
                $dropPct = (($cataloguePrice - $newUnitPrice) / $cataloguePrice) * 100;
                $priceConcessionTotal = round($priceConcessionTotal + (($cataloguePrice - $newUnitPrice) * $qty), 2);
                if (!$policy['can_approve_discounts'] && $dropPct > $policy['staff_max_item_discount_percent'] + 0.001) {
                    $violations[] = "Unit price reduction (" . round($dropPct, 1) . "%) on '{$line['product_name']}' exceeds staff limit ({$policy['staff_max_item_discount_percent']}%).";
                }
            }

            if ($line['new_manual_discount_type'] === 'percentage') {
                $pct = (float) ($line['new_manual_discount_value'] ?? 0);
                if (!$policy['can_approve_discounts'] && $pct > $policy['staff_max_item_discount_percent'] + 0.001) {
                    $violations[] = "Item manual discount ({$pct}%) on '{$line['product_name']}' exceeds staff limit ({$policy['staff_max_item_discount_percent']}%).";
                }
            } elseif ($line['new_manual_discount_type'] === 'fixed') {
                $lineTotal = (float) $line['new_total_price'];
                $amt = (float) ($line['new_manual_discount_amount'] ?? 0);
                $effPct = $lineTotal > 0 ? ($amt / $lineTotal) * 100 : 0.0;
                if (!$policy['can_approve_discounts'] && $effPct > $policy['staff_max_item_discount_percent'] + 0.001 && $amt > 500.00) {
                    $violations[] = "Fixed item manual discount (৳" . number_format($amt, 2) . ") on '{$line['product_name']}' exceeds staff percentage cap ({$policy['staff_max_item_discount_percent']}%).";
                }
            }
        }

        if ($orderManualDiscount) {
            if ($orderManualDiscount['type'] === 'percentage') {
                $pct = (float) $orderManualDiscount['value'];
                if (!$policy['can_approve_discounts'] && $pct > $policy['staff_max_order_discount_percent'] + 0.001) {
                    $violations[] = "Order manual discount ({$pct}%) exceeds staff limit ({$policy['staff_max_order_discount_percent']}%).";
                }
            }
        }

        $combinedManualConcession = round($totalManualDiscount + $priceConcessionTotal, 2);
        if (!$policy['can_approve_discounts'] && $combinedManualConcession > $policy['staff_max_manual_discount_bdt'] + 0.001) {
            $violations[] = "Total manual discounts/concessions (৳" . number_format($combinedManualConcession, 2) . ") exceed staff approval threshold (৳" . number_format($policy['staff_max_manual_discount_bdt'], 2) . ").";
        }

        if (!$policy['can_approve_discounts'] && $totalAdditionalCharges > $policy['staff_max_additional_charge_bdt'] + 0.001) {
            $violations[] = "Total additional charges (৳" . number_format($totalAdditionalCharges, 2) . ") exceed staff limit (৳" . number_format($policy['staff_max_additional_charge_bdt'], 2) . ").";
        }

        if (!empty($violations) && !$policy['can_approve_discounts']) {
            throw new AuthorizationException($violations[0] . ' Elevated permission (orders.approve_discounts) is required.');
        }

        return [
            'requires_elevated_approval' => $combinedManualConcession > $policy['approval_threshold_bdt'],
            'authorized' => true,
            'total_manual_concession' => $combinedManualConcession,
            'exceeds_standard_staff_limit' => $combinedManualConcession > $policy['staff_max_manual_discount_bdt'],
            'violations' => $violations,
        ];
    }

    private function computePayloadFingerprint(int $orderId, array $input): string
    {
        $items = collect($input['items'] ?? [])
            ->map(fn ($l) => [
                'product_id' => (int) ($l['product_id'] ?? 0),
                'variant_id' => !empty($l['variant_id']) ? (int) $l['variant_id'] : null,
                'quantity' => (int) ($l['quantity'] ?? 0),
                'unit_price' => isset($l['unit_price']) && $l['unit_price'] !== '' ? round((float) $l['unit_price'], 2) : null,
                'price_override_reason' => isset($l['price_override_reason']) && trim((string) $l['price_override_reason']) !== ''
                    ? trim((string) $l['price_override_reason'])
                    : null,
                'manual_discount_type' => array_key_exists('manual_discount_type', $l)
                    ? (($l['manual_discount_type'] === null || trim((string) $l['manual_discount_type']) === '' || $l['manual_discount_type'] === 'none') ? null : strtolower(trim((string) $l['manual_discount_type'])))
                    : '__omitted__',
                'manual_discount_value' => array_key_exists('manual_discount_value', $l) && $l['manual_discount_value'] !== null && $l['manual_discount_value'] !== ''
                    ? round((float) $l['manual_discount_value'], 2)
                    : null,
                'manual_discount_reason' => isset($l['manual_discount_reason']) && trim((string) $l['manual_discount_reason']) !== ''
                    ? trim((string) $l['manual_discount_reason'])
                    : null,
            ])
            ->sortBy(fn ($l) => $l['product_id'] . ':' . ($l['variant_id'] ?? 0))
            ->values()
            ->all();

        $sup = null;
        if (!empty($input['supplemental_payment']) && is_array($input['supplemental_payment'])) {
            $sp = $input['supplemental_payment'];
            $sup = [
                'amount' => isset($sp['amount']) ? round((float) $sp['amount'], 2) : null,
                'payment_method' => isset($sp['payment_method']) && trim((string) $sp['payment_method']) !== ''
                    ? strtolower(trim((string) $sp['payment_method']))
                    : null,
                'transaction_id' => isset($sp['transaction_id']) && trim((string) $sp['transaction_id']) !== ''
                    ? trim((string) $sp['transaction_id'])
                    : null,
                'reference' => isset($sp['reference']) && trim((string) $sp['reference']) !== ''
                    ? trim((string) $sp['reference'])
                    : null,
            ];
        }

        $orderManualDisc = '__omitted__';
        if (array_key_exists('order_manual_discount', $input)) {
            $omd = $input['order_manual_discount'];
            $orderManualDisc = (!empty($omd) && is_array($omd)) ? [
                'type' => strtolower(trim((string) ($omd['type'] ?? ''))),
                'value' => round((float) ($omd['value'] ?? 0), 2),
                'reason' => trim((string) ($omd['reason'] ?? '')),
            ] : null;
        }

        $chargesNorm = '__omitted__';
        if (array_key_exists('additional_charges', $input)) {
            $chargesNorm = collect($input['additional_charges'] ?? [])
                ->map(fn ($c) => [
                    'name' => trim((string) ($c['name'] ?? '')),
                    'charge_type' => strtolower(trim((string) ($c['charge_type'] ?? 'other_income'))),
                    'type' => strtolower(trim((string) ($c['type'] ?? 'fixed'))),
                    'value' => round((float) ($c['value'] ?? 0), 2),
                    'calculation_basis' => strtolower(trim((string) ($c['calculation_basis'] ?? 'after_discounts'))),
                    'is_taxable' => !empty($c['is_taxable']),
                    'reason' => trim((string) ($c['reason'] ?? '')),
                ])
                ->values()
                ->all();
        }

        $normalized = [
            'order_id' => $orderId,
            'reason' => trim((string) ($input['reason'] ?? '')),
            'internal_notes' => isset($input['internal_notes']) && trim((string) $input['internal_notes']) !== ''
                ? trim((string) $input['internal_notes'])
                : null,
            'price_override_reason' => isset($input['price_override_reason']) && trim((string) $input['price_override_reason']) !== ''
                ? trim((string) $input['price_override_reason'])
                : null,
            'items' => $items,
            'order_manual_discount' => $orderManualDisc,
            'additional_charges' => $chargesNorm,
            'repricing_mode' => (string) ($input['repricing_mode'] ?? 'preserve_discount'),
            'shipping_mode' => (string) ($input['shipping_mode'] ?? 'preserve'),
            'shipping_amount' => isset($input['shipping_amount']) && $input['shipping_amount'] !== ''
                ? round((float) $input['shipping_amount'], 2)
                : null,
            'overpayment_handling' => isset($input['overpayment_handling']) && trim((string) $input['overpayment_handling']) !== ''
                ? trim((string) $input['overpayment_handling'])
                : null,
            'refund_channel' => isset($input['refund_channel']) && trim((string) $input['refund_channel']) !== ''
                ? strtolower(trim((string) $input['refund_channel']))
                : null,
            'supplemental_payment' => $sup,
        ];

        return hash('sha256', json_encode($normalized));
    }
}
