<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DocumentSequenceService;
use App\Services\GuestOrderAccessService;
use App\Services\IdempotencyService;
use App\Services\OrderAttributionService;
use App\Services\OrderTimelineService;
use App\Services\PromotionEngine;
use App\Services\SalesInvoiceService;
use App\Services\StoreCreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminOrderController extends Controller
{
    /**
     * Authoritative state transition matrix.
     * Prevents invalid or nonsensical status jumps (e.g., delivered -> pending, cancelled -> shipped).
     */
    public const VALID_TRANSITIONS = [
        'pending' => ['confirmed', 'processing', 'cancelled'],
        'confirmed' => ['processing', 'shipped', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
        'refunded' => [],
    ];

    public function counts(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $counts = [
            'all' => Order::count(),
            'pending' => Order::where('order_status', 'pending')->count(),
            'confirmed' => Order::where('order_status', 'confirmed')->count(),
            'processing' => Order::where('order_status', 'processing')->count(),
            'shipped' => Order::where('order_status', 'shipped')->count(),
            'delivered' => Order::where('order_status', 'delivered')->count(),
            'cancelled' => Order::where('order_status', 'cancelled')->count(),
            'refunded' => Order::where('order_status', 'refunded')->count(),
            'payment_pending' => Order::where('payment_status', 'pending')->count(),
            'payment_paid' => Order::where('payment_status', 'paid')->count(),
        ];

        return response()->json($counts);
    }

    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $query = Order::with([
            'items.product',
            'items.variant',
            'user',
            'cashierUser',
            'posRegisterSession.posRegister',
            'latestShipment',
            'shipments',
            'latestReturn',
            'salesInvoice',
        ]);

        if ($request->filled('source') && $request->input('source') !== 'all') {
            $sourceFilter = strtolower(trim((string) $request->input('source')));
            if ($sourceFilter === 'web') {
                $query->whereIn('order_source', ['online', 'web'])
                    ->where(function ($q) {
                        $q->where('origin_type', 'web')->orWhereNull('origin_type');
                    });
            } elseif ($sourceFilter === 'api') {
                $query->where('origin_type', 'api');
            } elseif ($sourceFilter === 'online') {
                $query->whereIn('order_source', ['online', 'web']);
            } elseif ($sourceFilter === 'admin') {
                $query->where(function ($q) {
                    $q->where('order_source', 'admin')->orWhere('origin_type', 'admin');
                });
            } else {
                $query->where('order_source', $sourceFilter);
            }
        }

        if ($request->filled('acquisition_channel') && $request->input('acquisition_channel') !== 'all') {
            $acqFilter = strtolower(trim((string) $request->input('acquisition_channel')));
            if ($acqFilter === 'google') {
                $query->whereIn('acquisition_channel', ['google_ads', 'google_organic', 'google_maps']);
            } elseif (in_array($acqFilter, ['web', 'api', 'pos', 'admin'], true)) {
                $query->where(function ($q) use ($acqFilter) {
                    $q->where('origin_type', $acqFilter)->orWhere('acquisition_channel', $acqFilter);
                });
            } else {
                $query->where('acquisition_channel', $acqFilter);
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_email', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%")
                  ->orWhere('tracking_code', 'like', "%{$search}%")
                  ->orWhere('carrier', 'like', "%{$search}%")
                  ->orWhereHas('salesInvoices', function ($iq) use ($search) {
                      $iq->where('invoice_number', 'like', "%{$search}%");
                  });
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('order_status', $request->input('status'));
        }

        if ($request->filled('payment_status') && $request->input('payment_status') !== 'all') {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('payment_method') && $request->input('payment_method') !== 'all') {
            $query->where('payment_method', $request->input('payment_method'));
        }

        if ($request->filled('carrier') && $request->input('carrier') !== 'all') {
            $carrierFilter = trim((string) $request->input('carrier'));
            if (strtolower($carrierFilter) === 'none') {
                $query->where(function ($q) {
                    $q->whereNull('carrier')->orWhere('carrier', '');
                })->whereDoesntHave('shipments');
            } else {
                $query->where(function ($q) use ($carrierFilter) {
                    $q->where('carrier', 'like', "%{$carrierFilter}%")
                      ->orWhereHas('shipments', function ($sq) use ($carrierFilter) {
                          $sq->where('provider', 'like', "%{$carrierFilter}%");
                      });
                });
            }
        }

        if ($request->filled('device_type') && $request->input('device_type') !== 'all') {
            $deviceType = strtolower(trim((string) $request->input('device_type')));
            if ($deviceType === 'unknown') {
                $query->where(function ($q) {
                    $q->whereNull('device_type')->orWhere('device_type', '');
                });
            } else {
                $query->where('device_type', $deviceType);
            }
        }

        if ($request->filled('min_total')) {
            $query->where('total_amount', '>=', (float) $request->input('min_total'));
        }

        if ($request->filled('max_total')) {
            $query->where('total_amount', '<=', (float) $request->input('max_total'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['id', 'order_number', 'created_at', 'total_amount', 'order_status', 'payment_status', 'customer_name'];
        if (in_array($sortBy, $allowedSorts)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->latest();
        }

        $perPage = (int) $request->input('per_page', 25);
        $orders = $query->paginate($perPage);

        // Enrich each order with automated fraud & RTO return-risk metrics
        $orders->getCollection()->transform(fn ($order) => $this->enrichOrderRiskAndHistory($order));

        return response()->json($orders);
    }

    /**
     * Compute customer order/return counts and heuristic fraud/RTO risk metrics consistently
     * across both index() and show() without duplicating logic.
     */
    private function enrichOrderRiskAndHistory(Order $order): Order
    {
        $phone = $order->customer_phone;
        $email = $order->customer_email;

        $historyQuery = Order::where('id', '!=', $order->id);
        if (!empty($phone)) {
            $historyQuery->where('customer_phone', $phone);
        } elseif (!empty($email)) {
            $historyQuery->where('customer_email', $email);
        } else {
            $historyQuery->whereRaw('1 = 0');
        }

        $pastOrders = $historyQuery->select('id', 'order_status', 'payment_status')->get();
        $totalPast = $pastOrders->count();
        $cancelledOrReturned = $pastOrders->whereIn('order_status', ['cancelled', 'returned', 'refunded'])->count();
        $deliveredPast = $pastOrders->where('order_status', 'delivered')->count();

        $paymentMethod = strtolower((string) ($order->payment_method ?? ''));
        if ($cancelledOrReturned >= 2 || ($totalPast > 0 && ($cancelledOrReturned / $totalPast) >= 0.5)) {
            $riskLevel = 'high';
            $fraudScore = 85;
        } elseif (in_array($paymentMethod, ['cash_on_delivery', 'cod'], true) && $totalPast === 0) {
            $riskLevel = 'moderate';
            $fraudScore = 35;
        } elseif ($deliveredPast >= 2 && $cancelledOrReturned === 0) {
            $riskLevel = 'low';
            $fraudScore = 5;
        } else {
            $riskLevel = 'low';
            $fraudScore = 15;
        }

        $order->risk_level = $riskLevel;
        $order->fraud_score = $fraudScore;
        $order->customer_order_count = $totalPast + 1;
        $order->customer_return_count = $cancelledOrReturned;

        return $order;
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $user = $request->user();
        $isPrivileged = $user->isSuperAdmin() || $user->isAdmin();
        $canManageOrders = $isPrivileged || $user->hasPermission('orders.manage');
        $canOverridePrice = $isPrivileged || $user->hasPermission('orders.price_override');
        $canApproveDiscounts = $isPrivileged
            || $user->hasPermission('orders.approve_discounts')
            || $user->hasPermission('accounting.manage')
            || $user->hasPermission('finance.manage');
        $canManageReturns = $isPrivileged || $user->hasPermission('returns.manage') || $canManageOrders;
        $canViewTelemetry = $isPrivileged || $user->hasPermission('analytics.view') || $user->hasPermission('settings.manage');
        $canViewIp = $canViewTelemetry || $user->hasPermission('security.ip_block') || $user->hasPermission('customers.view') || $user->hasPermission('customers.manage');
        $canViewFinancialDiagnostics = $isPrivileged
            || $user->hasPermission('finance.reports_view')
            || $user->hasPermission('finance.drilldown')
            || $user->hasPermission('accounting.view')
            || $user->hasPermission('accounting.manage');
        $canViewAccountingLinks = $isPrivileged
            || $user->hasPermission('accounting.view')
            || $user->hasPermission('accounting.manage')
            || $user->hasPermission('finance.reports_view');
        $canViewCustomerProfile = $isPrivileged || $user->hasPermission('customers.view') || $user->hasPermission('customers.manage');
        $canViewAuditLogs = $isPrivileged || $user->hasPermission('audit_logs.view');

        $with = [
            'items.product.primaryImage',
            'items.variant',
            'shipments',
            'latestShipment',
            'returns.items.product',
            'latestReturn',
            'timelineEvents',
            'payments.createdByUser:id,name',
            'salesInvoice',
            'cashierUser:id,name',
            'posRegisterSession:id,pos_register_id,opened_at,closed_at,status',
            'posRegisterSession.posRegister:id,name',
            'adjustments.items',
            'adjustments.orderReturn',
            'adjustments.orderPayment',
            'adjustments.storeCreditTransaction',
            'adjustments.createdBy:id,name',
            'adjustments.approvedBy:id,name',
            'adjustments.issuedBy:id,name',
            'adjustments.reversedBy:id,name',
            'conversionDispatches',
        ];

        if ($canViewCustomerProfile) {
            $with[] = 'user:id,name,email,phone,customer_id,customer_type,status,created_at';
        }
        if ($canViewAccountingLinks) {
            $with[] = 'adjustments.journalEntry';
            $with[] = 'adjustments.reversalJournalEntry';
        }

        $query = Order::with($with);

        $order = ctype_digit($id)
            ? $query->findOrFail((int) $id)
            : $query->where('order_number', $id)->firstOrFail();

        $this->enrichOrderRiskAndHistory($order);

        // Complete chronological timeline in memory (never mutates DB during GET)
        $order->setRelation('timelineEvents', OrderTimelineService::buildReadOnlyTimeline($order));

        // Authoritative financial settlement breakdown
        $financialSummary = app(\App\Services\RefundAdjustmentService::class)->buildOrderFinancialSummary($order);
        $order->setAttribute('financial_summary', $financialSummary);
        $order->setAttribute('gross_total', $financialSummary['gross_total']);
        $order->setAttribute('paid_amount', $financialSummary['paid_amount']);
        $order->setAttribute('effective_collectible_total', $financialSummary['effective_collectible_total']);
        $order->setAttribute('outstanding_balance', $financialSummary['outstanding_balance']);

        $order->setAttribute('valid_transitions', $canManageOrders ? (self::VALID_TRANSITIONS[$order->order_status] ?? []) : []);
        $order->setAttribute('capabilities', [
            'can_manage_orders' => $canManageOrders,
            'can_override_price' => $canOverridePrice,
            'can_approve_discounts' => $canApproveDiscounts,
            'can_manage_returns' => $canManageReturns,
            'can_view_telemetry' => $canViewTelemetry,
            'can_view_ip' => $canViewIp,
            'can_view_financial_diagnostics' => $canViewFinancialDiagnostics,
            'can_view_accounting' => $canViewAccountingLinks,
            'can_view_customer_profile' => $canViewCustomerProfile,
            'can_view_audit_logs' => $canViewAuditLogs,
        ]);

        // Gate sensitive IP, telemetry, and margin diagnostics by explicit permissions
        $visibleOrderFields = [];
        if ($canViewIp) {
            $visibleOrderFields[] = 'ip_address';
        }
        if ($canViewTelemetry) {
            $visibleOrderFields[] = 'fbp';
            $visibleOrderFields[] = 'telemetry_session_id';
            $visibleOrderFields[] = 'ga_client_id';
            $visibleOrderFields[] = 'ga_session_id';
        }
        if ($canViewFinancialDiagnostics) {
            $visibleOrderFields[] = 'cogs_amount';
            $visibleOrderFields[] = 'gross_profit';
            $order->items->each(function ($item) {
                $item->makeVisible(['cogs_unit_cost', 'cogs_total', 'gross_profit']);
            });

            $cogs = round((float) ($order->cogs_amount ?? 0.00), 2);
            $grossProfit = round((float) ($order->gross_profit ?? 0.00), 2);
            $netProductSales = max(0.00, round((float) $order->subtotal - (float) $order->discount_amount, 2));
            $order->setAttribute('financial_diagnostics', [
                'cogs_amount' => $cogs,
                'gross_profit' => $grossProfit,
                'gross_margin_percent' => $netProductSales > 0 ? round(($grossProfit / $netProductSales) * 100, 2) : 0.00,
            ]);
        }

        if (!empty($visibleOrderFields)) {
            $order->makeVisible($visibleOrderFields);
        }

        $hasFbp = !empty($order->fbp);
        $rawFbp = $order->fbp ? (string) $order->fbp : null;
        if (!$canViewTelemetry) {
            // Keep conversion dispatches sanitized (no raw request/response excerpts for non-telemetry roles)
            $order->conversionDispatches->each(function ($dispatch) {
                $dispatch->makeHidden(['request_payload', 'response_excerpt']);
            });
        }

        $payload = $order->toArray();
        $payload['has_fbp'] = $hasFbp;
        if (!$canViewTelemetry) {
            $payload['fbp'] = $rawFbp !== null ? ('fb.••••' . substr($rawFbp, -4)) : null;
        }

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'customer_phone' => 'nullable|string|max:30',
            'user_id' => 'nullable|exists:users,id',
            'shipping_address' => 'required|array',
            'shipping_address.full_name' => 'required|string',
            'shipping_address.address_line1' => 'required|string',
            'shipping_address.city' => 'required|string',
            'shipping_address.state' => 'nullable|string',
            'shipping_address.postal_code' => 'required|string',
            'shipping_address.country' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.variant_id' => 'nullable|exists:product_variants,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.price_override_reason' => 'nullable|string|max:500',
            'payment_status' => 'required|in:pending,paid,failed',
            'payment_method' => 'required|string',
            'order_status' => 'required|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'carrier' => 'nullable|string|max:100',
            'tracking_code' => 'nullable|string|max:100',
            'shipping_amount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('adminordercreate:' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            $validated,
            function () use ($request, $validated) {
                try {
                    return DB::transaction(function () use ($request, $validated) {
            $subtotal = 0;
            $orderItemsData = [];
            $overriddenItems = [];

            foreach ($validated['items'] as $item) {
                $product = Product::with(['primaryImage', 'images'])->where('id', $item['product_id'])->lockForUpdate()->firstOrFail();
                $cataloguePrice = (float) $product->price;
                $variant = null;
                if (!empty($item['variant_id'])) {
                    $variant = ProductVariant::where('id', $item['variant_id'])->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
                    if (!$variant->is_active) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["The selected variant '{$variant->name}' is inactive and cannot be ordered."],
                        ]);
                    }
                    $cataloguePrice = (float) $variant->effective_price;
                }

                $submittedPrice = isset($item['unit_price']) ? round((float) $item['unit_price'], 2) : null;
                $unitPrice = $cataloguePrice;
                $isOverridden = false;
                $overrideReason = null;

                if ($submittedPrice !== null && abs($submittedPrice - $cataloguePrice) > 0.001) {
                    // Check permission: user must have 'orders.price_override' or be Super Admin / Admin
                    $user = $request->user();
                    if (!$user->isSuperAdmin() && !$user->isAdmin() && !$user->hasPermission('orders.price_override')) {
                        abort(403, 'Unauthorized price override. Missing required permission: orders.price_override');
                    }

                    // Zero-price protection
                    if ($submittedPrice <= 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["Zero-dollar or negative price overrides are strictly prohibited without administrative authorization."],
                        ]);
                    }

                    // Mandatory reason (minimum 5 characters)
                    $reason = trim($item['price_override_reason'] ?? ($request->input('price_override_reason') ?? ''));
                    if (strlen($reason) < 5) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["A valid price override reason (minimum 5 characters) is required when modifying catalogue prices."],
                        ]);
                    }

                    $isOverridden = true;
                    $overrideReason = $reason;
                    $unitPrice = $submittedPrice;
                    $overriddenItems[] = [
                        'product_name' => $product->name,
                        'catalogue_price' => $cataloguePrice,
                        'override_price' => $unitPrice,
                        'reason' => $overrideReason,
                    ];
                }

                $quantity = (int) $item['quantity'];
                $totalPrice = round($unitPrice * $quantity, 2);
                $subtotal += $totalPrice;

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'product_name' => $product->name,
                    'product_sku' => $variant ? $variant->sku : $product->sku,
                    'product_image' => $product->primaryImage?->image_url ?? $product->images?->first()?->image_url,
                    'variant_name' => $variant?->name,
                    'variant_attributes' => $variant?->variant_attributes,
                    'unit_price' => $unitPrice,
                    'original_unit_price' => $cataloguePrice,
                    'is_price_overridden' => $isOverridden,
                    'override_reason' => $overrideReason,
                    'quantity' => $quantity,
                    'total_price' => $totalPrice,
                ];
            }

            $shipping = (float) ($validated['shipping_amount'] ?? 0);
            $tax = (float) ($validated['tax_amount'] ?? (Setting::isVatEnabled() ? round($subtotal * (Setting::getVatRate() / 100), 2) : 0.00));
            $discount = (float) ($validated['discount_amount'] ?? 0);
            $totalAmount = max(0, $subtotal + $shipping + $tax - $discount);

            $orderNumber = DocumentSequenceService::nextOrderNumber();
            $attribution = OrderAttributionService::resolveFromRequest($request, [], 'admin');

            $order = Order::create([
                'user_id' => $validated['user_id'] ?? null,
                'order_number' => $orderNumber,
                'order_source' => 'admin',
                ...$attribution,
                'customer_name' => $validated['customer_name'],
                'customer_email' => $validated['customer_email'],
                'customer_phone' => $validated['customer_phone'] ?? null,
                'shipping_address' => $validated['shipping_address'],
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'shipping_amount' => $shipping,
                'discount_amount' => $discount,
                'total_amount' => $totalAmount,
                'payment_status' => $validated['payment_status'],
                'payment_method' => $validated['payment_method'],
                'order_status' => $validated['order_status'],
                'carrier' => $validated['carrier'] ?? null,
                'tracking_code' => $validated['tracking_code'] ?? null,
                'notes' => $validated['notes'] ?? 'Order created via Admin Console.',
                'ip_address' => $request->ip(),
                'shipped_at' => $validated['order_status'] === 'shipped' ? now() : null,
                'delivered_at' => $validated['order_status'] === 'delivered' ? now() : null,
            ]);

            foreach ($orderItemsData as $itemData) {
                $order->items()->create($itemData);
            }

            // Issue persisted immutable SalesInvoice snapshot 1:1 with order
            app(SalesInvoiceService::class)->issueForOrder($order, $request->user()?->id);

            // Fulfill FIFO COGS and decrement inventory once (unless created cancelled)
            if ($order->order_status !== 'cancelled') {
                $order = \App\Services\InventoryCostingService::fulfillOrderAndComputeCogs($order);
            }

            // Record initial payment BEFORE/WITH Sale JE alignment:
            // - If pre-delivery (pending/processing/shipped): Dr Cash/Bank/MFS -> Cr 2020 (Advance)
            // - If delivered & paid: Dr Cash/Bank/MFS -> Cr 2020, and postOrderSale() Dr 2020 -> Cr Revenue (net 2020=0, 1100=0)
            if ($order->payment_status === 'paid' && $order->total_amount > 0) {
                $order->payments()->create([
                    'payment_number' => \App\Models\OrderPayment::generatePaymentNumber(),
                    'payment_method' => $order->payment_method ?: 'cash',
                    'provider' => 'manual',
                    'amount' => $order->total_amount,
                    'currency' => 'BDT',
                    'status' => 'completed',
                    'type' => 'full_payment',
                    'collected_at' => now(),
                    'notes' => 'Initial payment upon admin order creation',
                    'created_by_user_id' => $request->user()?->id,
                ]);
            }

            // If created directly as delivered, recognize Revenue & AR/Clearing/2020 on GL
            if ($order->order_status === 'delivered') {
                AccountingService::postOrderSale($order);
            }

            app(SalesInvoiceService::class)->syncPaymentStatusSnapshot($order);

            if (!empty($overriddenItems)) {
                AuditLog::log(
                    $request->user(),
                    'order.price_override',
                    'Order',
                    $order->id,
                    "Admin {$request->user()->name} applied price override(s) on Order #{$order->order_number}.",
                    null,
                    ['overrides' => $overriddenItems]
                );
            }

            AuditLog::log(
                $request->user(),
                'order.created',
                'Order',
                $order->id,
                "Created order #{$order->order_number} for customer {$order->customer_name} (Total: \${$order->total_amount}).",
                null,
                $order->toArray()
            );

            return response()->json([
                'message' => "Order {$order->order_number} created successfully.",
                'order' => $order->load(['items.product', 'user', 'salesInvoice', 'payments']),
            ], 201);
                    });
                } catch (\InvalidArgumentException|\LogicException $e) {
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            },
            $request->user()?->id
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::with('items')->findOrFail($id);
        $oldValues = $order->toArray();
        $oldStatus = $order->order_status;
        $oldPaymentStatus = $order->payment_status;

        $validated = $request->validate([
            'order_number' => 'prohibited',
            'invoice_number' => 'prohibited',
            'customer_name' => 'sometimes|required|string|max:255',
            'customer_email' => 'sometimes|required|email|max:255',
            'customer_phone' => 'nullable|string|max:30',
            'order_status' => 'sometimes|required|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'payment_status' => 'sometimes|required|in:pending,paid,failed',
            'carrier' => 'nullable|string|max:100',
            'tracking_code' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'shipping_address' => 'nullable|array',
            'billing_address' => 'nullable|array',
        ]);

        // State machine transition validation
        if (isset($validated['order_status']) && $validated['order_status'] !== $oldStatus) {
            $newStatus = $validated['order_status'];
            $allowedNext = self::VALID_TRANSITIONS[$oldStatus] ?? [];
            if (!in_array($newStatus, $allowedNext)) {
                return response()->json([
                    'message' => "Invalid order status transition from '{$oldStatus}' to '{$newStatus}'.",
                    'errors' => [
                        'order_status' => ["Cannot transition order from '{$oldStatus}' to '{$newStatus}'."]
                    ]
                ], 422);
            }

            if ($newStatus === 'shipped' && !$order->shipped_at) {
                $validated['shipped_at'] = now();
            }
            if ($newStatus === 'delivered') {
                if ($overpaymentBlock = $this->unsettledOverpaymentDeliveryBlock($order)) {
                    return $overpaymentBlock;
                }
                if (!$order->delivered_at) {
                    $validated['delivered_at'] = now();
                }
            }

            if ($newStatus === 'cancelled' && $oldStatus !== 'cancelled') {
                DB::transaction(function () use ($order, $request) {
                    $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->with('items')->firstOrFail();
                    if ($lockedOrder->order_status === 'cancelled') {
                        return;
                    }
                    $this->restoreOrderInventory($lockedOrder, 'cancellation');
                    if ((float) ($lockedOrder->store_credit_amount ?? 0) > 0) {
                        StoreCreditService::refundOrderCredit($lockedOrder, "Store credit restored on cancellation of Order #{$lockedOrder->order_number}");
                    }
                    AccountingService::postOrderCancellation($lockedOrder);
                    PromotionEngine::reverseOrderRedemptions($lockedOrder, "Order cancelled by {$request->user()->name}");
                    app(SalesInvoiceService::class)->cancelForOrder($lockedOrder, "Order cancelled by {$request->user()->name}");
                    OrderTimelineService::recordEvent(
                        order: $lockedOrder,
                        eventType: 'cancelled',
                        title: 'Order Cancelled',
                        description: "Order marked as cancelled by {$request->user()->name}. Inventory, promotions, and accounting reversed.",
                        actorName: $request->user()->name,
                        iconType: 'x'
                    );
                });
            }
        }

        // Payment status rule validation
        if (isset($validated['payment_status']) && $validated['payment_status'] !== $oldPaymentStatus) {
            $newPaymentStatus = $validated['payment_status'];
            if ($newPaymentStatus === 'paid') {
                if (($validated['order_status'] ?? $oldStatus) === 'cancelled' || $oldStatus === 'cancelled') {
                    return response()->json(['message' => 'Cannot mark a cancelled order as paid.'], 422);
                }

                $isCod = in_array(strtolower($order->payment_method), ['cash_on_delivery', 'cod', 'cash', 'pos_cash']);
                if (!$isCod) {
                    return response()->json([
                        'message' => 'Online payment cannot be marked as paid without verified provider confirmation.',
                        'errors' => [
                            'payment_status' => ['Online payment orders require verified gateway provider confirmation.']
                        ]
                    ], 422);
                }

                DB::transaction(function () use ($order, $request) {
                    $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
                    $outstanding = round((float) $lockedOrder->outstanding_balance, 2);
                    if ($outstanding > 0) {
                        $lockedOrder->recordPayment(
                            amount: $outstanding,
                            paymentMethod: 'cash_on_delivery',
                            type: 'collection',
                            provider: 'manual',
                            transactionId: null,
                            notes: "Cash on delivery marked collected by " . $request->user()->name,
                            userId: $request->user()->id,
                            status: 'completed'
                        );
                    } else {
                        $lockedOrder->recalculatePaymentStatus();
                    }
                });
                $order->refresh();
                unset($validated['payment_status']);
            } elseif ((float) $order->paid_amount > 0 || in_array($oldPaymentStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
                return response()->json([
                    'message' => "Cannot overwrite payment status to '{$newPaymentStatus}' on an order with recorded collections or refunds.",
                    'errors' => [
                        'payment_status' => ["Payment status cannot be reset to '{$newPaymentStatus}' after collections or refunds."],
                    ],
                ], 422);
            }
        }

        try {
            $wasDirty = DB::transaction(function () use ($order, $validated) {
                $order->fill($validated);
                $dirty = $order->isDirty();
                $order->save();
                return $dirty;
            });
        } catch (\RuntimeException | \InvalidArgumentException | \LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($order->payment_status === 'paid' && !in_array($oldPaymentStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
            \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($order) {
                $freshOrder = $order->fresh(['items']);
                if ($freshOrder && $freshOrder->payment_status === 'paid') {
                    app(\App\Services\Tracking\ConversionDispatcherService::class)
                        ->enqueueOrderEvent($freshOrder, \App\Models\ConversionDispatch::EVENT_PURCHASE);
                }
            });
        }

        if ($wasDirty) {
            AuditLog::log(
                $request->user(),
                'order.updated',
                'Order',
                $order->id,
                "Updated details for order #{$order->order_number}.",
                $oldValues,
                $order->toArray()
            );
        }

        return response()->json([
            'message' => "Order #{$order->order_number} updated successfully.",
            'order' => $order->fresh(['items.product', 'user', 'payments', 'shipments']),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::with('items')->findOrFail($id);
        $oldStatus = $order->order_status;
        $oldPaymentStatus = $order->payment_status;

        $validated = $request->validate([
            'order_number' => 'prohibited',
            'invoice_number' => 'prohibited',
            'order_status' => 'required|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'carrier' => 'nullable|string|max:100',
            'tracking_code' => 'nullable|string|max:100',
            'payment_status' => 'nullable|in:pending,paid,failed',
            'notes' => 'nullable|string',
        ]);

        $newStatus = $validated['order_status'];

        // Validate state transition if status is changing
        if ($newStatus !== $oldStatus) {
            $allowedNext = self::VALID_TRANSITIONS[$oldStatus] ?? [];
            if (!in_array($newStatus, $allowedNext)) {
                return response()->json([
                    'message' => "Invalid order status transition from '{$oldStatus}' to '{$newStatus}'.",
                    'errors' => [
                        'order_status' => ["Cannot transition order from '{$oldStatus}' to '{$newStatus}'."]
                    ]
                ], 422);
            }
        }

        // Validate payment status changes if passed
        if (isset($validated['payment_status']) && $validated['payment_status'] !== $oldPaymentStatus) {
            $newPaymentStatus = $validated['payment_status'];

            if ($newPaymentStatus === 'paid') {
                if ($newStatus === 'cancelled' || $oldStatus === 'cancelled') {
                    return response()->json(['message' => 'Cannot mark a cancelled order as paid.'], 422);
                }

                $isCod = in_array(strtolower($order->payment_method), ['cash_on_delivery', 'cod', 'cash', 'pos_cash']);
                if (!$isCod) {
                    return response()->json([
                        'message' => 'Online payment cannot be marked as paid without verified provider confirmation.',
                        'errors' => [
                            'payment_status' => ['Online payment orders require verified gateway provider confirmation.']
                        ]
                    ], 422);
                }

                // For COD, record remaining balance under row lock without over-collecting
                DB::transaction(function () use ($order, $request) {
                    $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
                    $outstanding = round((float) $lockedOrder->outstanding_balance, 2);
                    if ($outstanding > 0) {
                        $lockedOrder->recordPayment(
                            amount: $outstanding,
                            paymentMethod: 'cash_on_delivery',
                            type: 'collection',
                            provider: 'manual',
                            transactionId: null,
                            notes: "Cash on delivery marked collected by " . $request->user()->name,
                            userId: $request->user()->id,
                            status: 'completed'
                        );
                    } else {
                        $lockedOrder->recalculatePaymentStatus();
                    }
                });
                $order->refresh();
            } elseif ((float) $order->paid_amount > 0 || in_array($oldPaymentStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
                return response()->json([
                    'message' => "Cannot overwrite payment status to '{$newPaymentStatus}' on an order with recorded collections or refunds.",
                    'errors' => [
                        'payment_status' => ["Payment status cannot be reset to '{$newPaymentStatus}' after collections or refunds."],
                    ],
                ], 422);
            } else {
                $order->update(['payment_status' => $newPaymentStatus]);
                app(SalesInvoiceService::class)->syncPaymentStatusSnapshot($order);
            }
        }

        // Handle timestamps
        if ($newStatus === 'shipped' && !$order->shipped_at) {
            $order->shipped_at = now();
        }
        if ($newStatus === 'delivered') {
            if ($overpaymentBlock = $this->unsettledOverpaymentDeliveryBlock($order)) {
                return $overpaymentBlock;
            }
            if (!$order->delivered_at) {
                $order->delivered_at = now();
            }
        }

        // If transitioning to cancelled from non-delivered, restore variant stock, store credit, accounting & promotions
        if ($newStatus === 'cancelled' && $oldStatus !== 'cancelled') {
            DB::transaction(function () use ($order, $request) {
                $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->with('items')->firstOrFail();
                if ($lockedOrder->order_status === 'cancelled') {
                    return;
                }
                $this->restoreOrderInventory($lockedOrder, 'cancellation');
                if ((float) ($lockedOrder->store_credit_amount ?? 0) > 0) {
                    StoreCreditService::refundOrderCredit($lockedOrder, "Store credit restored on cancellation of Order #{$lockedOrder->order_number}");
                }
                AccountingService::postOrderCancellation($lockedOrder);
                PromotionEngine::reverseOrderRedemptions($lockedOrder, "Order cancelled by {$request->user()->name}");
                app(SalesInvoiceService::class)->cancelForOrder($lockedOrder, "Order cancelled by {$request->user()->name}");
                OrderTimelineService::recordEvent(
                    order: $lockedOrder,
                    eventType: 'cancelled',
                    title: 'Order Cancelled',
                    description: "Order marked as cancelled by {$request->user()->name}. Inventory, promotions, and accounting reversed.",
                    actorName: $request->user()->name,
                    iconType: 'x'
                );
            });
        } elseif ($newStatus === 'confirmed' && $oldStatus !== 'confirmed') {
            OrderTimelineService::recordEvent(
                order: $order,
                eventType: 'confirmed',
                title: 'Order Confirmed',
                description: "Order confirmed by {$request->user()->name}. Prepared for fulfillment.",
                actorName: $request->user()->name,
                iconType: 'check'
            );
        } elseif ($newStatus === 'delivered' && $oldStatus !== 'delivered') {
            OrderTimelineService::recordEvent(
                order: $order,
                eventType: 'delivered',
                title: 'Order Delivered',
                description: "Order marked delivered by {$request->user()->name}.",
                actorName: $request->user()->name,
                iconType: 'check'
            );
        }

        try {
            DB::transaction(function () use ($order, $newStatus, $validated) {
                $order->update([
                    'order_status' => $newStatus,
                    'carrier' => $validated['carrier'] ?? $order->carrier,
                    'tracking_code' => $validated['tracking_code'] ?? $order->tracking_code,
                    'notes' => $validated['notes'] ?? $order->notes,
                ]);
            });
        } catch (\RuntimeException | \InvalidArgumentException | \LogicException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($order->payment_status === 'paid' && !in_array($oldPaymentStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
            \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($order) {
                $freshOrder = $order->fresh(['items']);
                if ($freshOrder && $freshOrder->payment_status === 'paid') {
                    app(\App\Services\Tracking\ConversionDispatcherService::class)
                        ->enqueueOrderEvent($freshOrder, \App\Models\ConversionDispatch::EVENT_PURCHASE);
                }
            });
        }

        if ($newStatus === 'cancelled' && $oldStatus !== 'cancelled' && $order->payment_status !== 'paid') {
            \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($order) {
                app(\App\Services\Tracking\ConversionDispatcherService::class)->enqueueOrderEvent(
                    $order->fresh(['items']),
                    \App\Models\ConversionDispatch::EVENT_ORDER_CANCELLED,
                    ['reason' => 'admin_cancelled']
                );
            });
        }

        AuditLog::log(
            $request->user(),
            'order.status_updated',
            'Order',
            $order->id,
            "Order {$order->order_number} fulfillment status updated from '{$oldStatus}' to '{$newStatus}'.",
            ['status' => $oldStatus, 'payment_status' => $oldPaymentStatus],
            ['status' => $newStatus, 'payment_status' => $order->payment_status, 'carrier' => $order->carrier, 'tracking_code' => $order->tracking_code]
        );

        return response()->json([
            'message' => "Order {$order->order_number} status updated to '{$newStatus}'.",
            'order' => $order->fresh(['items', 'user', 'payments', 'shipments']),
        ]);
    }

    /**
     * Record cash on delivery collection or manual payment under row lock and overpayment guards.
     */
    public function recordPayment(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'reference' => 'nullable|string|max:100',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('orderpay:' . $id . ':' . trim((string) $rawIdemKey)) : null;
        $fingerprintPayload = array_merge(
            collect($validated)->except(['idempotency_key'])->all(),
            ['order_id' => $id]
        );

        return IdempotencyService::run(
            $scopedIdemKey,
            $fingerprintPayload,
            function () use ($request, $id, $validated) {
                $txResult = DB::transaction(function () use ($request, $id, $validated) {
                    $order = Order::where('id', $id)->lockForUpdate()->firstOrFail();
                    $previousPaymentStatus = (string) $order->payment_status;

                    if (in_array($order->order_status, ['cancelled', 'refunded'], true) || $order->payment_status === 'refunded') {
                        return response()->json([
                            'message' => "Cannot record payment for a {$order->order_status} or refunded order.",
                        ], 422);
                    }

                    $isCod = in_array(strtolower((string) $order->payment_method), ['cash_on_delivery', 'cod', 'cash', 'pos_cash'], true);
                    if (!$isCod) {
                        return response()->json([
                            'message' => 'Online payment cannot be manually marked as paid without gateway verification.',
                            'errors' => [
                                'payment_method' => ['Online payment orders require verified gateway provider confirmation.'],
                            ],
                        ], 422);
                    }

                    $outstanding = round((float) $order->outstanding_balance, 2);
                    $requestedAmount = isset($validated['amount'])
                        ? round((float) $validated['amount'], 2)
                        : $outstanding;

                    if ((float) $order->total_amount > 0 && ($outstanding <= 0 || $requestedAmount > ($outstanding + 0.01))) {
                        return response()->json([
                            'message' => $outstanding <= 0
                                ? "Order #{$order->order_number} is already fully paid."
                                : "Payment amount (৳{$requestedAmount}) exceeds remaining outstanding balance (৳{$outstanding}).",
                        ], 422);
                    }

                    if ($requestedAmount <= 0) {
                        return response()->json([
                            'message' => 'Payment amount must be greater than zero.',
                        ], 422);
                    }

                    $reference = $validated['reference_number'] ?? $validated['reference'] ?? null;
                    $paymentType = ($requestedAmount + 0.01 >= $outstanding) ? 'full_payment' : 'partial_payment';

                    $payment = $order->recordPayment(
                        amount: $requestedAmount,
                        paymentMethod: 'cash_on_delivery',
                        type: $paymentType,
                        provider: 'manual',
                        transactionId: $reference,
                        notes: $validated['notes'] ?? ("COD collection recorded by " . $request->user()->name),
                        userId: $request->user()->id,
                        status: 'completed'
                    );

                    AuditLog::log(
                        $request->user(),
                        'order.payment_recorded',
                        'Order',
                        $order->id,
                        "Recorded COD payment of ৳{$requestedAmount} for Order #{$order->order_number}.",
                        null,
                        $payment->toArray()
                    );

                    OrderTimelineService::recordEvent(
                        order: $order,
                        eventType: 'accounting_adjusted',
                        title: "Payment Collected (৳" . number_format($requestedAmount, 2) . ")",
                        description: "Cash on delivery payment of ৳" . number_format($requestedAmount, 2) . " received and verified by {$request->user()->name}.",
                        actorName: $request->user()->name,
                        iconType: 'dollar'
                    );

                    return [
                        'order_id' => $order->id,
                        'previous_payment_status' => $previousPaymentStatus,
                        'response' => response()->json([
                            'message' => "Payment of ৳{$requestedAmount} recorded successfully for Order #{$order->order_number}.",
                            'payment' => $payment,
                            'order' => $order->fresh(['items', 'user', 'payments', 'shipments', 'salesInvoice']),
                        ]),
                    ];
                });

                if ($txResult instanceof \Illuminate\Http\JsonResponse) {
                    return $txResult;
                }

                if (!in_array($txResult['previous_payment_status'], ['paid', 'partially_refunded', 'refunded'], true)) {
                    $orderId = $txResult['order_id'];
                    \App\Services\Tracking\ConversionDispatcherService::deferAfterCommit(function () use ($orderId) {
                        $freshOrder = Order::with('items')->find($orderId);
                        if ($freshOrder && $freshOrder->payment_status === 'paid') {
                            app(\App\Services\Tracking\ConversionDispatcherService::class)
                                ->enqueueOrderEvent($freshOrder, \App\Models\ConversionDispatch::EVENT_PURCHASE);
                        }
                    });
                }

                return $txResult['response'];
            },
            $request->user()?->id
        );
    }

    private function archivalBlockReason(Order $order): ?string
    {
        if (in_array($order->order_status, ['delivered', 'refunded', 'returned'], true)) {
            return "Order #{$order->order_number} is '{$order->order_status}' with an issued invoice and cannot be archived/deleted.";
        }

        if (
            \App\Models\JournalEntry::where('reference_type', 'Order')
                ->where('reference_id', $order->id)
                ->where('status', 'posted')
                ->where('is_reversed', false)
                ->exists()
        ) {
            return "Order #{$order->order_number} has an active Sale Journal Entry and cannot be archived/deleted.";
        }

        if ((float) $order->paid_amount > 0 || (float) ($order->amount_refunded ?? 0) > 0) {
            return "Order #{$order->order_number} has completed payment/refund transactions and cannot be deleted; use refund or return workflows.";
        }

        if ((float) ($order->non_cash_credited_amount ?? 0) > 0) {
            return "Order #{$order->order_number} has approved non-cash receivable credits (৳" . number_format((float) $order->non_cash_credited_amount, 2) . ") and cannot be archived.";
        }

        if ($order->adjustments()->whereIn('status', ['issued', 'reversed'])->exists()) {
            return "Order #{$order->order_number} has issued or reversed RefundAdjustment documents (ADJ-*) that must be preserved for financial traceability.";
        }

        if ($order->adjustments()->whereIn('status', ['draft', 'pending_approval'])->exists()) {
            return "Order #{$order->order_number} has open draft or pending-approval RefundAdjustment documents; cancel those drafts first before archiving.";
        }

        if (
            \App\Models\JournalEntry::where('reference_type', 'OrderCancellation')
                ->where('reference_id', $order->id)
                ->where('status', 'posted')
                ->where('is_reversed', false)
                ->exists()
        ) {
            return "Order #{$order->order_number} has active cancellation Journal Entries on the General Ledger and cannot be archived.";
        }

        if ($order->returns()->where('status', '!=', 'cancelled')->exists()) {
            return "Order #{$order->order_number} has active return/RTO records that must be preserved.";
        }

        if ($order->amendments()->exists()) {
            return "Order #{$order->order_number} has immutable amendment history (AMD-*) that must be preserved.";
        }

        return null;
    }

    private function unsettledOverpaymentDeliveryBlock(Order $order): ?JsonResponse
    {
        $netPaid = round((float) $order->net_applied_paid_amount, 2);
        $total = round((float) $order->total_amount, 2);
        $excess = round($netPaid - $total, 2);

        if ($excess > 0.01) {
            return response()->json([
                'message' => "Order #{$order->order_number} has an unsettled amendment overpayment of ৳" . number_format($excess, 2) . ". Settle or convert excess customer advances before marking delivered.",
            ], 422);
        }

        return null;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        try {
            $orderNumber = DB::transaction(function () use ($request, $id) {
                $order = Order::with('items')->where('id', $id)->lockForUpdate()->firstOrFail();

                if ($blockReason = $this->archivalBlockReason($order)) {
                    throw new \InvalidArgumentException($blockReason);
                }

                $orderNumber = $order->order_number;
                $oldValues = $order->toArray();

                if ($order->order_status !== 'cancelled') {
                    $this->restoreOrderInventory($order, 'archival');
                    if ((float) ($order->store_credit_amount ?? 0) > 0) {
                        StoreCreditService::refundOrderCredit($order, "Store credit restored on archival of Order #{$orderNumber}");
                    }
                    AccountingService::postOrderCancellation($order);
                    PromotionEngine::reverseOrderRedemptions($order, "Order archived/deleted by {$request->user()->name}");
                }
                app(SalesInvoiceService::class)->cancelForOrder($order, "Originating order archived by {$request->user()->name}");
                app(GuestOrderAccessService::class)->revokeAllForOrder($order);

                OrderTimelineService::recordEvent(
                    order: $order,
                    eventType: 'cancelled',
                    title: 'Order Archived / Soft-Deleted',
                    description: "Order was safely archived by {$request->user()->name}. Financial history preserved.",
                    actorName: $request->user()->name,
                    iconType: 'x'
                );

                $order->items()->delete();
                $order->delete(); // Soft delete preserves foreign keys and journal entries

                AuditLog::log(
                    $request->user(),
                    'order.deleted',
                    'Order',
                    $id,
                    "Archived (soft-deleted) order #{$orderNumber}.",
                    $oldValues,
                    null
                );

                return $orderNumber;
            });

            return response()->json([
                'message' => "Order #{$orderNumber} deleted successfully.",
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function refund(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage', 'finance.manage');

        $order = Order::with('items')->findOrFail($id);

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
            'restock' => 'boolean',
            'amount' => 'nullable|numeric|min:0.01',
            'refund_method' => 'nullable|string|in:cash,bank_transfer,bkash,nagad,rocket,store_credit',
        ]);

        $rawIdemKey = $request->header('X-Idempotency-Key') ?: $request->input('idempotency_key');
        $scopedIdemKey = !empty($rawIdemKey) ? ('orderrefund:' . $id . ':' . trim((string) $rawIdemKey)) : null;

        return IdempotencyService::run(
            $scopedIdemKey,
            array_merge($validated, ['order_id' => $id]),
            function () use ($request, $order, $validated) {
                try {
                    $updatedOrder = app(\App\Services\OrderReturnService::class)->refundDirectOrder(
                        $order,
                        $validated,
                        $request->user()
                    );
                } catch (\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                    ], 422);
                }

                return response()->json([
                    'message' => "Order {$order->order_number} successfully refunded.",
                    'order' => $updatedOrder,
                ]);
            },
            $request->user()?->id
        );
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        try {
            $count = DB::transaction(function () use ($validated, $request) {
                $orders = Order::with('items')->whereIn('id', $validated['ids'])->lockForUpdate()->get();

                foreach ($orders as $order) {
                    if ($blockReason = $this->archivalBlockReason($order)) {
                        throw new \InvalidArgumentException($blockReason);
                    }
                }

                $count = 0;
                foreach ($orders as $order) {
                    $orderNumber = $order->order_number;
                    $oldValues = $order->toArray();

                    if ($order->order_status !== 'cancelled') {
                        $this->restoreOrderInventory($order, 'bulk_archival');
                        if ((float) ($order->store_credit_amount ?? 0) > 0) {
                            StoreCreditService::refundOrderCredit($order, "Store credit restored on bulk archival of Order #{$orderNumber}");
                        }
                        AccountingService::postOrderCancellation($order);
                        PromotionEngine::reverseOrderRedemptions($order, "Bulk archived by {$request->user()->name}");
                    }
                    app(SalesInvoiceService::class)->cancelForOrder($order, "Originating order bulk archived by {$request->user()->name}");
                    app(GuestOrderAccessService::class)->revokeAllForOrder($order);

                    OrderTimelineService::recordEvent(
                        order: $order,
                        eventType: 'cancelled',
                        title: 'Order Archived / Soft-Deleted',
                        description: "Order was safely archived by {$request->user()->name}.",
                        actorName: $request->user()->name,
                        iconType: 'x'
                    );

                    $order->items()->delete();
                    $order->delete(); // Soft delete
                    $count++;

                    AuditLog::log(
                        $request->user(),
                        'order.deleted',
                        'Order',
                        $order->id,
                        "Bulk archived order #{$orderNumber}.",
                        $oldValues,
                        null
                    );
                }

                return $count;
            });

            return response()->json([
                'message' => "Successfully deleted {$count} order(s).",
                'deleted_count' => $count,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Helper to safely and idempotently restore variant and product inventory with audit movements and FIFO layer recovery.
     */
    protected function restoreOrderInventory(Order $order, string $reason = 'cancellation'): void
    {
        app(\App\Services\OrderReturnService::class)->restoreOrderInventory($order, $reason, auth()->user());
    }

    /**
     * Get available couriers and pre-filled logistics params for an order
     */
    public function getCourierOptions(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::with(['items.product', 'shipments'])->findOrFail($id);
        $courierManager = app(\App\Services\Courier\CourierManager::class);
        $providers = $courierManager->getAvailableProviders();

        $activeShipment = $order->shipments()
            ->whereNotIn('status', ['cancelled', 'delivery_failed'])
            ->first();

        // Calculate approximate order weight based on item quantities
        $itemCount = $order->items->sum('quantity');
        $suggestedWeight = max(0.5, round($itemCount * 0.4, 2));

        $codAmount = $order->payment_status === 'paid' ? 0.00 : round((float) $order->outstanding_balance, 2);

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'shipping_address' => $order->shipping_address,
            'payment_status' => $order->payment_status,
            'suggested_cod_amount' => $codAmount,
            'suggested_weight' => $suggestedWeight,
            'default_provider' => $courierManager->getDefaultProvider(),
            'providers' => $providers,
            'active_shipment' => $activeShipment,
        ]);
    }

    /**
     * Book parcel with courier
     */
    public function bookShipment(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::with('items')->findOrFail($id);

        $validated = $request->validate([
            'provider' => 'required|string|in:steadfast,pathao,redx',
            'weight' => 'nullable|numeric|min:0.1',
            'cod_amount' => 'nullable|numeric|min:0',
            'pickup_store_id' => 'nullable|string',
            'notes' => 'nullable|string|max:500',
            'delivery_area' => 'nullable|string|max:150',
            'recipient_name' => 'nullable|string|max:255',
            'recipient_phone' => 'nullable|string|max:30',
            'recipient_address' => 'nullable|string',
            'recipient_city_id' => 'nullable|integer',
            'recipient_zone_id' => 'nullable|integer',
            'recipient_area_id' => 'nullable|integer',
        ]);

        try {
            $courierManager = app(\App\Services\Courier\CourierManager::class);
            $shipment = $courierManager->bookShipment($order, $validated);

            return response()->json([
                'message' => "Shipment successfully booked with {$shipment->provider}. Consignment: {$shipment->consignment_id}",
                'shipment' => $shipment,
                'order' => $order->fresh(['items', 'shipments', 'latestShipment']),
            ], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Poll on-demand live status for a shipment
     */
    public function trackShipment(Request $request, int $id, int $shipmentId): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $order = Order::findOrFail($id);
        $shipment = Shipment::where('order_id', $order->id)->findOrFail($shipmentId);

        $courierManager = app(\App\Services\Courier\CourierManager::class);
        $updatedShipment = $courierManager->syncShipmentStatus($shipment);

        return response()->json([
            'message' => "Shipment status refreshed: {$updatedShipment->status}",
            'shipment' => $updatedShipment,
            'order' => $order->fresh(['shipments', 'latestShipment']),
        ]);
    }

    /**
     * Cancel an active consignment with courier
     */
    public function cancelShipment(Request $request, int $id, int $shipmentId): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::findOrFail($id);
        $shipment = Shipment::where('order_id', $order->id)->findOrFail($shipmentId);

        if (!$shipment->canBeCancelled()) {
            return response()->json([
                'message' => "Shipment cannot be cancelled in status '{$shipment->status}'.",
            ], 422);
        }

        $courierManager = app(\App\Services\Courier\CourierManager::class);
        $courierManager->driver($shipment->provider)->cancelShipment($shipment->consignment_id);

        $shipment->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        \App\Models\AuditLog::log(
            $request->user(),
            'courier.cancelled',
            'Shipment',
            $shipment->id,
            "Cancelled consignment #{$shipment->consignment_id} ({$shipment->provider}) for Order #{$order->order_number}."
        );

        return response()->json([
            'message' => "Shipment #{$shipment->consignment_id} cancelled.",
            'shipment' => $shipment,
            'order' => $order->fresh(['shipments', 'latestShipment']),
        ]);
    }

    /**
     * Get printable dispatch label data
     */
    public function printShippingLabel(Request $request, int $id, int $shipmentId): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $order = Order::with('items.product')->findOrFail($id);
        $shipment = Shipment::where('order_id', $order->id)->findOrFail($shipmentId);

        return response()->json([
            'label' => [
                'order_number' => $order->order_number,
                'created_at' => $order->created_at->format('d M Y, h:i A'),
                'provider' => ucfirst($shipment->provider),
                'consignment_id' => $shipment->consignment_id,
                'tracking_code' => $shipment->tracking_code,
                'tracking_url' => $shipment->tracking_url,
                'recipient_name' => $shipment->recipient_name,
                'recipient_phone' => $shipment->recipient_phone,
                'recipient_address' => $shipment->recipient_address,
                'delivery_area' => $shipment->delivery_area,
                'cod_amount' => $shipment->cod_amount,
                'weight' => $shipment->weight . ' kg',
                'notes' => $shipment->notes,
                'items' => $order->items->map(function ($item) {
                    return [
                        'name' => $item->product_name ?: $item->product?->name,
                        'variant' => $item->variant_name,
                        'quantity' => $item->quantity,
                    ];
                }),
            ],
        ]);
    }

    /**
     * Get order lifecycle timeline events
     */
    public function getTimeline(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $order = Order::findOrFail($id);
        $timeline = OrderTimelineService::getTimeline($order);

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'timeline' => $timeline,
        ]);
    }

    /**
     * Get Pathao courier cities for booking dropdown
     */
    public function getPathaoCities(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        try {
            $courierManager = app(\App\Services\Courier\CourierManager::class);
            $cities = $courierManager->driver('pathao')->getCities();

            return response()->json(['cities' => $cities]);
        } catch (\Throwable $e) {
            return response()->json(['cities' => [], 'error' => $e->getMessage()], 200);
        }
    }

    /**
     * Get Pathao courier zones for a city
     */
    public function getPathaoZones(Request $request, int $cityId): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        try {
            $courierManager = app(\App\Services\Courier\CourierManager::class);
            $zones = $courierManager->driver('pathao')->getZones($cityId);

            return response()->json(['zones' => $zones]);
        } catch (\Throwable $e) {
            return response()->json(['zones' => [], 'error' => $e->getMessage()], 200);
        }
    }

    /**
     * Get Pathao courier areas for a zone
     */
    public function getPathaoAreas(Request $request, int $zoneId): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        try {
            $courierManager = app(\App\Services\Courier\CourierManager::class);
            $areas = $courierManager->driver('pathao')->getAreas($zoneId);

            return response()->json(['areas' => $areas]);
        } catch (\Throwable $e) {
            return response()->json(['areas' => [], 'error' => $e->getMessage()], 200);
        }
    }

    /**
     * Calculate courier delivery charge and COD estimate dynamically
     */
    public function calculateCourierPrice(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $order = Order::findOrFail($id);

        $validated = $request->validate([
            'provider' => 'required|string|in:pathao,steadfast,redx',
            'recipient_city_id' => 'required|integer',
            'recipient_zone_id' => 'required|integer',
            'recipient_area_id' => 'nullable|integer',
            'weight' => 'required|numeric|min:0.05|max:50',
            'pickup_store_id' => 'nullable|string',
            'delivery_type' => 'nullable|integer|in:48,12',
        ]);

        try {
            $courierManager = app(\App\Services\Courier\CourierManager::class);
            $result = $courierManager->calculateDeliveryPrice($validated['provider'], $validated);

            if (!$result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'Failed to calculate courier delivery price.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'pricing' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Price calculation error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get bulk printable thermal shipping labels for multiple orders (4x6 format)
     */
    public function bulkShippingLabels(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $validated = $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'integer|exists:orders,id',
        ]);

        $orders = Order::with(['items.product', 'latestShipment'])->whereIn('id', $validated['order_ids'])->get();
        $appName = config('app.name', 'INHALIQ');

        $labels = $orders->map(function ($order) use ($appName) {
            $shipment = $order->latestShipment;
            $shipAddress = $order->shipping_address ?? [];
            $addressStr = is_array($shipAddress) ? ($shipAddress['address_line1'] ?? $shipAddress['address'] ?? 'Customer Address') : 'Customer Address';
            $cityStr = is_array($shipAddress) ? ($shipAddress['city'] ?? 'Dhaka') : 'Dhaka';

            return [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'store_name' => $appName,
                'sender_phone' => config('store.phone', '01700000000'),
                'courier_name' => $shipment ? ucfirst($shipment->provider) : ($order->carrier ?: 'Steadfast Courier'),
                'delivery_type' => 'Standard Express (COD)',
                'consignment_id' => $shipment ? ($shipment->consignment_id ?: $shipment->tracking_code) : $order->order_number,
                'tracking_code' => $shipment ? $shipment->tracking_code : ($order->tracking_code ?: 'Pending'),
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone ?: 'N/A',
                'customer_address' => $addressStr,
                'customer_city' => $cityStr,
                'weight' => ($shipment ? $shipment->weight : 0.5) . ' kg',
                'cod_amount' => $order->payment_status === 'paid' ? 0 : (float) $order->total_amount,
                'notes' => $order->notes ?: 'Handle with care. Inspect before delivery.',
                'date' => $order->created_at->format('d M Y'),
                'items' => $order->items->map(function ($item) {
                    return [
                        'name' => $item->product_name ?: $item->product?->name,
                        'variant' => $item->variant_name,
                        'quantity' => $item->quantity,
                    ];
                }),
            ];
        });

        return response()->json([
            'labels' => $labels,
            'count' => $labels->count(),
        ]);
    }

    /**
     * Bulk Courier Booking for selected orders
     */
    public function bulkBookCourier(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $validated = $request->validate([
            'order_ids' => 'required_without:orders|array|min:1',
            'order_ids.*' => 'integer|exists:orders,id',
            'orders' => 'nullable|array|min:1',
            'orders.*.id' => 'required_with:orders|integer|exists:orders,id',
            'orders.*.recipient_city_id' => 'nullable|integer',
            'orders.*.recipient_zone_id' => 'nullable|integer',
            'orders.*.recipient_area_id' => 'nullable|integer',
            'orders.*.recipient_address' => 'nullable|string',
            'orders.*.recipient_phone' => 'nullable|string',
            'orders.*.cod_amount' => 'nullable|numeric|min:0',
            'orders.*.weight' => 'nullable|numeric|min:0.05',
            'orders.*.notes' => 'nullable|string|max:500',
            'provider' => 'nullable|string|in:steadfast,pathao,redx',
            'pickup_store_id' => 'nullable|string',
        ]);

        $provider = $validated['provider'] ?? 'steadfast';
        $pickupStoreId = $validated['pickup_store_id'] ?? null;

        // Build target order IDs and per-order parameter overrides
        $targetIds = [];
        $overridesByOrderId = [];

        if (!empty($validated['orders'])) {
            foreach ($validated['orders'] as $item) {
                $oId = (int) $item['id'];
                $targetIds[] = $oId;
                $overridesByOrderId[$oId] = $item;
            }
        } elseif (!empty($validated['order_ids'])) {
            $targetIds = array_map('intval', $validated['order_ids']);
        }

        $orders = Order::with(['latestShipment', 'items.product', 'shipments'])->whereIn('id', $targetIds)->get();

        $courierManager = app(\App\Services\Courier\CourierManager::class);
        $successCount = 0;
        $failedCount = 0;
        $messages = [];
        $results = [];

        foreach ($orders as $order) {
            // Check terminal statuses
            if ($order->order_status === 'cancelled' || $order->order_status === 'delivered') {
                $failedCount++;
                $msg = "Order #{$order->order_number} skipped (Status: {$order->order_status})";
                $messages[] = $msg;
                $results[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'success' => false,
                    'message' => $msg,
                ];
                continue;
            }

            // Check if active shipment exists
            $existingActive = $order->shipments
                ->whereNotIn('status', ['cancelled', 'delivery_failed'])
                ->first();

            if ($existingActive) {
                $failedCount++;
                $msg = "Order #{$order->order_number} already has active consignment (#{$existingActive->consignment_id}) with {$existingActive->provider}.";
                $messages[] = $msg;
                $results[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'success' => false,
                    'message' => $msg,
                    'consignment_id' => $existingActive->consignment_id,
                    'tracking_code' => $existingActive->tracking_code,
                ];
                continue;
            }

            try {
                $orderOverrides = $overridesByOrderId[$order->id] ?? [];
                $orderOverrides['provider'] = $provider;

                if (!empty($pickupStoreId)) {
                    $orderOverrides['pickup_store_id'] = $pickupStoreId;
                }

                // Pathao requires city & zone
                if ($provider === 'pathao') {
                    $cityId = $orderOverrides['recipient_city_id'] ?? $order->shipping_city_id;
                    $zoneId = $orderOverrides['recipient_zone_id'] ?? $order->shipping_zone_id;

                    if (empty($cityId) || empty($zoneId)) {
                        $failedCount++;
                        $msg = "Order #{$order->order_number}: Pathao requires explicitly selected City and Zone.";
                        $messages[] = $msg;
                        $results[] = [
                            'order_id' => $order->id,
                            'order_number' => $order->order_number,
                            'success' => false,
                            'message' => $msg,
                        ];
                        continue;
                    }

                    $orderOverrides['recipient_city_id'] = (int) $cityId;
                    $orderOverrides['recipient_zone_id'] = (int) $zoneId;
                    if (!empty($orderOverrides['recipient_area_id']) || !empty($order->shipping_area_id)) {
                        $orderOverrides['recipient_area_id'] = (int) ($orderOverrides['recipient_area_id'] ?? $order->shipping_area_id);
                    }
                }

                // Execute booking via standard atomic pipeline
                $shipment = $courierManager->bookShipment($order, $orderOverrides);

                // Dispatch WhatsApp notification if enabled
                try {
                    \App\Services\CustomerNotificationService::orderDispatched($order, $shipment);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("WhatsApp dispatch notice failed for Order #{$order->order_number}: " . $e->getMessage());
                }

                $successCount++;
                $results[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'success' => true,
                    'consignment_id' => $shipment->consignment_id,
                    'tracking_code' => $shipment->tracking_code,
                    'tracking_url' => $shipment->tracking_url,
                    'provider' => $shipment->provider,
                    'status' => $shipment->status,
                    'cod_amount' => $shipment->cod_amount,
                ];
            } catch (\Throwable $e) {
                $failedCount++;
                $errorMsg = "Order #{$order->order_number} failed: " . $e->getMessage();
                $messages[] = $errorMsg;
                $results[] = [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'success' => false,
                    'message' => $e->getMessage(),
                ];
            }
        }

        AuditLog::log(
            $request->user(),
            'courier.bulk_booked',
            'Order',
            null,
            "Bulk booked {$successCount} orders with {$provider}.",
            null,
            [
                'provider' => $provider,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'orders_processed' => count($targetIds),
            ]
        );

        return response()->json([
            'success' => $successCount > 0,
            'message' => "Bulk courier booking finished. {$successCount} succeeded, {$failedCount} failed.",
            'success_count' => $successCount,
            'failed_count' => $failedCount,
            'results' => $results,
            'details' => $messages,
        ]);
    }
}

