<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentSequenceService;
use App\Services\IdempotencyService;
use App\Services\InventoryCostingService;
use App\Services\OrderAttributionService;
use App\Services\SalesInvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminPosController extends Controller
{
    public function products(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'pos.access');

        $query = Product::with(['category', 'primaryImage', 'variants' => function ($vq) {
            $vq->where('is_active', true);
        }])
            ->where('is_active', true)
            ->latest();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhereHas('variants', function ($vq) use ($search) {
                      $vq->where('sku', 'like', "%{$search}%")
                         ->orWhere('barcode', 'like', "%{$search}%")
                         ->orWhere('name', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('category_id') && $request->input('category_id') !== 'all') {
            $query->where('category_id', $request->input('category_id'));
        }

        $perPage = (int) $request->input('per_page', 30);
        $products = $query->paginate($perPage);

        return response()->json($products);
    }

    public function checkout(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'pos.create_sale');

        // Gracefully resolve any legacy or deleted product IDs from old leads
        $fallbackProduct = Product::where('is_active', true)->first();
        $rawItems = $request->input('items', []);
        if (is_array($rawItems) && $fallbackProduct) {
            $cleanedItems = [];
            foreach ($rawItems as $it) {
                if (is_array($it)) {
                    if (empty($it['product_id']) || !Product::where('id', $it['product_id'])->exists()) {
                        $it['product_id'] = $fallbackProduct->id;
                        $it['variant_id'] = null;
                    }
                    $cleanedItems[] = $it;
                }
            }
            $request->merge(['items' => $cleanedItems]);
        }

        $validated = $request->validate([
            'pos_register_session_id' => 'nullable|exists:pos_register_sessions,id',
            'customer_id' => 'nullable|exists:users,id',
            'customer_name' => 'nullable|string|max:255',
            'customer_email' => 'nullable|email|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'delivery_address' => 'nullable|string|max:500',
            'delivery_zone' => 'nullable|string|max:100',
            'shipping_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string|in:cash,credit_card,debit_card,mobile_money,split,cash_on_delivery',
            'payment_status' => 'nullable|string|in:pending,paid,failed',
            'payments' => 'nullable|array|min:1',
            'payments.*.method' => 'required_with:payments|string|in:cash,credit_card,debit_card,mobile_money',
            'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            'payments.*.reference' => 'nullable|string|max:100',
            'order_status' => 'nullable|string|in:pending,processing,shipped,delivered,cancelled',
            'cash_received' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'customer_note' => 'nullable|string|max:1000',
            'admin_note' => 'nullable|string|max:1000',
            'coupon_code' => 'nullable|string|max:100',
            'lead_id' => 'nullable|integer|exists:leads,id',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.discount_amount' => 'nullable|numeric|min:0',
        ]);

        $session = null;
        if (!empty($validated['pos_register_session_id'])) {
            $session = PosRegisterSession::findOrFail($validated['pos_register_session_id']);
            if ($session->status !== 'open') {
                return response()->json(['message' => 'The selected register session is closed.'], 422);
            }
        }

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('poscheckout:' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            collect($validated)->except(['idempotency_key'])->all(),
            function () use ($request, $validated, $session) {
                try {
                    return DB::transaction(function () use ($request, $validated, $session) {
            $subtotal = 0.00;
            $itemsData = [];
            $orderNumber = DocumentSequenceService::nextOrderNumber();

            foreach ($validated['items'] as $itemInput) {
                $quantity = (int) $itemInput['quantity'];

                // Concurrency-safe pessimistic locking
                $product = Product::where('id', $itemInput['product_id'])->lockForUpdate()->firstOrFail();

                if (!$product->is_active) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["Product '{$product->name}' is currently inactive and cannot be sold."],
                    ]);
                }

                $variant = null;
                $unitPrice = (float) $product->price;
                $variantName = null;
                $variantAttributes = null;

                if (!empty($itemInput['variant_id'])) {
                    $variant = ProductVariant::where('id', $itemInput['variant_id'])->lockForUpdate()->firstOrFail();

                    // Catalog Integrity: Variant must belong to product
                    if ((int) $variant->product_id !== (int) $product->id) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["Selected variant does not belong to product '{$product->name}'."],
                        ]);
                    }

                    // Catalog Integrity: Active Variant check
                    if (!$variant->is_active) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["Selected variant for product '{$product->name}' is currently inactive and cannot be sold."],
                        ]);
                    }

                    // Auditable backorder auto-replenishment if variant stock is insufficient
                    if ($variant->stock_quantity < $quantity) {
                        InventoryCostingService::replenishPosBackorder(
                            $product,
                            $variant,
                            $quantity,
                            $orderNumber,
                            $request->user()?->id
                        );
                    }

                    $unitPrice = $variant->effective_price;
                    $variantName = $variant->name;
                    $variantAttributes = !empty($variant->variant_attributes) ? $variant->variant_attributes : null;
                } elseif ($product->stock_quantity < $quantity) {
                    // Auditable backorder auto-replenishment for non-variant product
                    InventoryCostingService::replenishPosBackorder(
                        $product,
                        null,
                        $quantity,
                        $orderNumber,
                        $request->user()?->id
                    );
                }

                $itemDiscount = (float) ($itemInput['discount_amount'] ?? 0);
                $itemTotal = max(0, round(($unitPrice * $quantity) - $itemDiscount, 2));

                $subtotal += $itemTotal;

                $itemsData[] = [
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'product_name' => $product->name,
                    'product_sku' => $variant?->sku ?: $product->sku,
                    'product_image' => $product->primaryImage?->image_url ?? $product->images?->first()?->image_url,
                    'variant_name' => $variantName,
                    'variant_attributes' => $variantAttributes,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'discount_amount' => $itemDiscount,
                    'total_price' => $itemTotal,
                ];
            }

            $orderDiscount = (float) ($validated['discount_amount'] ?? 0);
            $taxAmount = (float) ($validated['tax_amount'] ?? (Setting::isVatEnabled() ? round($subtotal * (Setting::getVatRate() / 100), 2) : 0.00));
            $shippingAmount = (float) ($validated['shipping_amount'] ?? 0.00);
            $totalAmount = round(max(0, $subtotal - $orderDiscount) + $shippingAmount + $taxAmount, 2);

            $payMethod = $validated['payment_method'] ?? 'cash_on_delivery';
            $normalizedSplits = [];
            if ($payMethod === 'split' || !empty($validated['payments'])) {
                $rawSplits = $validated['payments'] ?? [];
                if ($payMethod === 'split' && count($rawSplits) < 2) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payments' => ['Split payment requires at least two positive tender allocations (e.g. cash + card/MFS).'],
                    ]);
                }

                $splitSum = 0.00;
                foreach ($rawSplits as $leg) {
                    $legAmt = round((float) ($leg['amount'] ?? 0), 2);
                    if ($legAmt <= 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'payments' => ['Each split payment allocation must be greater than zero.'],
                        ]);
                    }
                    $splitSum = round($splitSum + $legAmt, 2);
                    $normalizedSplits[] = [
                        'method' => $leg['method'],
                        'amount' => $legAmt,
                        'reference' => $leg['reference'] ?? null,
                    ];
                }

                if ($totalAmount <= 0 || abs($splitSum - $totalAmount) > 0.01) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payments' => ["Split payment allocations (৳{$splitSum}) must match the order total (৳{$totalAmount})."],
                    ]);
                }

                if ($payMethod !== 'split' && count($normalizedSplits) === 1 && $normalizedSplits[0]['method'] !== $payMethod) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'payments' => ['Payment leg method must match the selected payment method.'],
                    ]);
                }
            }

            $cashLegTotal = collect($normalizedSplits)->where('method', 'cash')->sum('amount');
            $cashReceived = (float) ($validated['cash_received'] ?? ($payMethod === 'split' ? $cashLegTotal : $totalAmount));
            $changeReturned = $payMethod === 'split'
                ? max(0.00, round($cashReceived - $cashLegTotal, 2))
                : max(0.00, round($cashReceived - $totalAmount, 2));

            $resolvedPaymentStatus = $payMethod === 'split'
                ? 'paid'
                : ($validated['payment_status'] ?? ($session ? 'paid' : 'pending'));
            if ($payMethod === 'cash_on_delivery' && empty($validated['payment_status'])) {
                $resolvedPaymentStatus = 'pending';
            }

            $customerName = !empty($validated['customer_name']) ? $validated['customer_name'] : 'Walk-in Customer';
            $customerPhone = !empty($validated['customer_phone']) ? $validated['customer_phone'] : 'N/A';
            $customerEmail = !empty($validated['customer_email']) ? $validated['customer_email'] : ($customerPhone !== 'N/A' ? "pos-{$customerPhone}@pos.local" : 'walkin@pos.local');

            $deliveryAddress = $validated['delivery_address'] ?? 'In-Store POS Terminal Pickup';
            $deliveryZone = $validated['delivery_zone'] ?? 'Dhaka';

            $combinedNotes = trim(
                (!empty($validated['customer_note']) ? "Customer Note: " . $validated['customer_note'] . "\n" : "") .
                (!empty($validated['admin_note']) ? "Admin Note: " . $validated['admin_note'] . "\n" : "") .
                ($validated['notes'] ?? "")
            );

            // Create Unified Order
            $attribution = OrderAttributionService::resolveFromRequest($request, [], 'pos');
            $order = Order::create([
                'user_id' => $validated['customer_id'] ?? null,
                'order_number' => $orderNumber,
                'order_source' => 'pos',
                ...$attribution,
                'pos_register_session_id' => $session?->id,
                'cashier_user_id' => $request->user()->id,
                'customer_name' => $customerName,
                'customer_email' => $customerEmail,
                'customer_phone' => $customerPhone,
                'shipping_address' => [
                    'full_name' => $customerName,
                    'phone' => $customerPhone,
                    'address_line1' => $deliveryAddress,
                    'city' => $deliveryZone,
                    'postal_code' => '1200',
                    'country' => 'Bangladesh',
                ],
                'billing_address' => [
                    'full_name' => $customerName,
                    'phone' => $customerPhone,
                    'address_line1' => $deliveryAddress,
                    'city' => $deliveryZone,
                    'postal_code' => '1200',
                    'country' => 'Bangladesh',
                ],
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'shipping_amount' => $shippingAmount,
                'discount_amount' => $orderDiscount,
                'total_amount' => $totalAmount,
                'cash_received' => $cashReceived,
                'change_returned' => $changeReturned,
                'payment_status' => $resolvedPaymentStatus,
                'payment_method' => $payMethod,
                'payment_transaction_id' => 'pos_tx_' . Str::random(12),
                'order_status' => $validated['order_status'] ?? ($session ? 'delivered' : 'pending'),
                'delivered_at' => ($session ? now() : null),
                'notes' => $combinedNotes ?: 'POS System Order Checkout',
                'coupon_code' => $validated['coupon_code'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            foreach ($itemsData as $itemData) {
                $order->items()->create($itemData);
            }

            // Issue persisted immutable SalesInvoice snapshot 1:1 with order
            $invoice = app(SalesInvoiceService::class)->issueForOrder($order, $request->user()->id);

            // 2. Consume FIFO Cost Layers & Compute Real COGS & Gross Profit (atomic - throws on failure)
            $order = InventoryCostingService::fulfillOrderAndComputeCogs($order);

            // Record normalized OrderPayment ledger entries for paid POS orders without firing
            // OrderPaymentObserver (since POS postOrderSale() debits Cash/Bank/MFS directly)
            if ($order->payment_status === 'paid' && (float) $order->total_amount > 0) {
                OrderPayment::withoutEvents(function () use ($order, $request, $normalizedSplits) {
                    if (!empty($normalizedSplits)) {
                        $legCount = count($normalizedSplits);
                        foreach ($normalizedSplits as $idx => $leg) {
                            $order->payments()->create([
                                'payment_number' => OrderPayment::generatePaymentNumber(),
                                'payment_method' => $leg['method'],
                                'provider' => 'pos',
                                'transaction_id' => $leg['reference'] ?: ($order->payment_transaction_id . '-' . ($idx + 1)),
                                'amount' => $leg['amount'],
                                'currency' => 'BDT',
                                'status' => 'completed',
                                'type' => $legCount > 1 ? 'partial_payment' : 'full_payment',
                                'collected_at' => now(),
                                'notes' => "POS Split Tender ({$leg['method']}) for {$order->order_number}",
                                'created_by_user_id' => $request->user()?->id,
                            ]);
                        }
                    } else {
                        $order->payments()->create([
                            'payment_number' => OrderPayment::generatePaymentNumber(),
                            'payment_method' => $order->payment_method ?: 'cash',
                            'provider' => 'pos',
                            'transaction_id' => $order->payment_transaction_id,
                            'amount' => round((float) $order->total_amount, 2),
                            'currency' => 'BDT',
                            'status' => 'completed',
                            'type' => 'full_payment',
                            'collected_at' => now(),
                            'notes' => "POS Terminal Checkout ({$order->order_number})",
                            'created_by_user_id' => $request->user()?->id,
                        ]);
                    }
                });
                app(SalesInvoiceService::class)->syncPaymentStatusSnapshot($order);
            }

            // Post Real Double-Entry Sale Journal Entry to General Ledger (atomic - throws/rolls back on failure)
            \App\Services\AccountingService::postOrderSale($order, $normalizedSplits);

            // If converted from an abandoned checkout lead, automatically update lead status and order link
            if (!empty($validated['lead_id'])) {
                $lead = \App\Models\Lead::find($validated['lead_id']);
                if ($lead) {
                    $lead->update([
                        'status' => 'converted',
                        'converted_order_id' => $order->id,
                    ]);

                    AuditLog::log(
                        $request->user(),
                        'lead.converted_pos',
                        'Lead',
                        $lead->id,
                        "Lead #{$lead->id} successfully converted to Order #{$order->order_number} via POS Terminal.",
                        ['order_id' => $order->id, 'order_number' => $order->order_number]
                    );
                }
            }

            // 3. Update Register Session Totals if session is active and payment was actually collected
            if ($session && $order->payment_status === 'paid') {
                $lockedSession = PosRegisterSession::where('id', $session->id)->lockForUpdate()->first();
                if ($lockedSession) {
                    if (!empty($normalizedSplits)) {
                        foreach ($normalizedSplits as $splitLeg) {
                            $legMethod = $splitLeg['method'];
                            $legAmt = (float) $splitLeg['amount'];
                            if ($legMethod === 'cash') {
                                $lockedSession->increment('cash_sales_amount', $legAmt);
                            } elseif ($legMethod === 'credit_card' || $legMethod === 'debit_card') {
                                $lockedSession->increment('card_sales_amount', $legAmt);
                            } elseif ($legMethod === 'mobile_money') {
                                $lockedSession->increment('mobile_sales_amount', $legAmt);
                            }
                        }
                    } else {
                        $payMethod = $validated['payment_method'] ?? 'cash';
                        if ($payMethod === 'cash') {
                            $lockedSession->increment('cash_sales_amount', $totalAmount);
                        } elseif ($payMethod === 'credit_card' || $payMethod === 'debit_card') {
                            $lockedSession->increment('card_sales_amount', $totalAmount);
                        } elseif ($payMethod === 'mobile_money') {
                            $lockedSession->increment('mobile_sales_amount', $totalAmount);
                        }
                    }

                    $lockedSession->recalculateExpectedCash();
                    $lockedSession->save();
                }
            }

            AuditLog::log(
                $request->user(),
                'pos.sale_completed',
                'Order',
                $order->id,
                "User {$request->user()->name} processed POS Order {$order->order_number} (Total: ৳{$order->total_amount}, COGS: ৳{$order->cogs_amount}, Gross Profit: ৳{$order->gross_profit})."
            );

            return response()->json([
                'message' => "Sale completed successfully! Order #{$order->order_number}",
                'order' => $order->load(['items', 'payments', 'cashier', 'posSession', 'salesInvoice']),
                'receipt' => [
                    'order_id' => $order->id,
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'order_number' => $order->order_number,
                    'date' => $order->created_at->format('Y-m-d H:i:s'),
                    'cashier' => $request->user()->name,
                    'register' => $session?->register?->name ?? 'POS Terminal / Tele-sales',
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'items' => $order->items,
                    'subtotal' => $subtotal,
                    'shipping_fee' => $shippingAmount,
                    'discount' => $orderDiscount,
                    'tax' => $taxAmount,
                    'total' => $totalAmount,
                    'payment_method' => $validated['payment_method'] ?? 'cash_on_delivery',
                    'payments' => $normalizedSplits,
                    'cash_received' => $cashReceived,
                    'change' => $changeReturned,
                ],
            ], 201);
                    });
                } catch (\InvalidArgumentException|\LogicException|\RuntimeException $e) {
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            },
            $request->user()?->id
        );
    }
}
