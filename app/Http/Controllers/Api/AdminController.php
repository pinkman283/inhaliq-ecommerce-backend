<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function analytics(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'analytics.view', 'finance.reports_view');

        $totalRevenue = Order::where('payment_status', 'paid')->sum('total_amount');
        $totalOrders = Order::count();
        $totalCustomers = User::where('role', 'customer')->count();
        $totalProducts = Product::count();
        $lowStockProducts = Product::where('stock_quantity', '<=', 10)->count();

        // Recent orders
        $recentOrders = Order::latest()->take(8)->with('items')->get();

        // Top selling products ordered by realized non-cancelled order volume (fallback cleanly when zero sales exist)
        $topSoldIds = \App\Models\OrderItem::query()
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->whereNotIn('orders.order_status', ['cancelled', 'returned', 'refunded'])
            ->selectRaw('order_items.product_id, SUM(order_items.quantity) as total_qty')
            ->groupBy('order_items.product_id')
            ->orderByDesc('total_qty')
            ->take(5)
            ->pluck('order_items.product_id')
            ->all();

        $topProducts = !empty($topSoldIds)
            ? Product::with('primaryImage')->whereIn('id', $topSoldIds)->get()
                ->sortBy(fn ($p) => array_search($p->id, $topSoldIds, true))
                ->values()
            : Product::with('primaryImage')->orderByDesc('is_best_seller')->orderByDesc('id')->take(5)->get();

        // Real monthly revenue, COGS, and expense trend over the last 6 calendar months
        $sixMonthsStart = \Carbon\Carbon::now()->subMonths(5)->startOfMonth();
        $monthlyOrders = Order::where('created_at', '>=', $sixMonthsStart)
            ->whereNotIn('order_status', ['cancelled', 'refunded'])
            ->selectRaw("YEAR(created_at) as yr, MONTH(created_at) as mo, COUNT(*) as order_count, COALESCE(SUM(total_amount), 0) as sales_sum, COALESCE(SUM(cogs_amount), 0) as cogs_sum")
            ->groupByRaw('YEAR(created_at), MONTH(created_at)')
            ->get()
            ->keyBy(fn ($r) => sprintf('%04d-%02d', (int) $r->yr, (int) $r->mo));

        $monthlyExpenses = \App\Models\Expense::where('expense_date', '>=', $sixMonthsStart->toDateString())
            ->selectRaw("YEAR(expense_date) as yr, MONTH(expense_date) as mo, COALESCE(SUM(amount), 0) as exp_sum")
            ->groupByRaw('YEAR(expense_date), MONTH(expense_date)')
            ->get()
            ->keyBy(fn ($r) => sprintf('%04d-%02d', (int) $r->yr, (int) $r->mo));

        $salesTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $cursor = \Carbon\Carbon::now()->subMonths($i);
            $ym = $cursor->format('Y-m');
            $oRow = $monthlyOrders->get($ym);
            $eRow = $monthlyExpenses->get($ym);

            $salesVal = round((float) ($oRow->sales_sum ?? 0), 2);
            $cogsVal = round((float) ($oRow->cogs_sum ?? 0), 2);
            $expVal = round((float) ($eRow->exp_sum ?? 0), 2);

            $salesTrend[] = [
                'month' => $cursor->format('M'),
                'sales' => $salesVal,
                'orders' => (int) ($oRow->order_count ?? 0),
                'cogs' => $cogsVal,
                'expenses' => $expVal,
                'profit' => round($salesVal - $cogsVal - $expVal, 2),
            ];
        }

        return response()->json([
            'stats' => [
                'total_revenue' => round($totalRevenue, 2),
                'total_orders' => $totalOrders,
                'total_customers' => $totalCustomers,
                'total_products' => $totalProducts,
                'low_stock_count' => $lowStockProducts,
                'pending_orders' => Order::where('order_status', 'pending')->count(),
                'confirmed_orders' => Order::where('order_status', 'confirmed')->count(),
                'processing_orders' => Order::where('order_status', 'processing')->count(),
                'shipped_orders' => Order::where('order_status', 'shipped')->count(),
                'delivered_orders' => Order::where('order_status', 'delivered')->count(),
                'cancelled_orders' => Order::where('order_status', 'cancelled')->count(),
                'refunded_orders' => Order::where('order_status', 'refunded')->count(),
                'pending_payments' => Order::where('payment_status', 'pending')->count(),
                'paid_payments' => Order::where('payment_status', 'paid')->count(),
            ],
            'recent_orders' => $recentOrders,
            'top_products' => $topProducts,
            'sales_trend' => $salesTrend,
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage');

        $query = Order::with(['items', 'user'])->latest();

        if ($request->filled('status')) {
            $query->where('order_status', $request->input('status'));
        }

        $orders = $query->paginate(15);
        return response()->json($orders);
    }

    public function updateOrderStatus(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.manage');

        $order = Order::findOrFail($id);

        $validated = $request->validate([
            'order_status' => 'required|in:pending,processing,shipped,delivered,cancelled',
            'payment_status' => 'nullable|in:pending,paid,failed,refunded',
            'carrier' => 'nullable|string',
            'tracking_code' => 'nullable|string',
        ]);

        if ($validated['order_status'] === 'shipped' && !$order->shipped_at) {
            $order->shipped_at = now();
        }
        if ($validated['order_status'] === 'delivered' && !$order->delivered_at) {
            $order->delivered_at = now();
        }

        $order->update($validated);

        return response()->json([
            'message' => 'Order status updated successfully',
            'order' => $order,
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'products.view', 'products.manage');

        $query = Product::with(['category', 'primaryImage', 'variants'])->latest();

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%");
        }

        $products = $query->paginate(20);
        return response()->json($products);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'products.manage');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'brand' => 'nullable|string|max:255',
            'price' => 'required|numeric|min:0',
            'compare_at_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'required|integer|min:0',
            'short_description' => 'nullable|string',
            'description' => 'required|string',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'is_best_seller' => 'boolean',
            'image_url' => 'nullable|string|url',
        ]);

        $slug = Str::slug($validated['name']) . '-' . Str::random(4);
        $sku = 'PRD-' . strtoupper(Str::random(6));

        $product = Product::create([
            'category_id' => $validated['category_id'],
            'name' => $validated['name'],
            'slug' => $slug,
            'brand' => $validated['brand'] ?? 'Premium Tech',
            'sku' => $sku,
            'price' => $validated['price'],
            'compare_at_price' => $validated['compare_at_price'] ?? null,
            'stock_quantity' => $validated['stock_quantity'],
            'short_description' => $validated['short_description'] ?? null,
            'description' => $validated['description'],
            'is_featured' => $validated['is_featured'] ?? false,
            'is_new_arrival' => $validated['is_new_arrival'] ?? true,
            'is_best_seller' => $validated['is_best_seller'] ?? false,
            'is_active' => true,
            'rating_average' => 0.00,
            'review_count' => 0,
        ]);

        if (!empty($validated['image_url'])) {
            $product->images()->create([
                'image_url' => $validated['image_url'],
                'alt_text' => $product->name,
                'is_primary' => true,
                'display_order' => 0,
            ]);
        }

        return response()->json([
            'message' => 'Product created successfully',
            'product' => $product->load(['category', 'primaryImage']),
        ], 201);
    }

    public function updateProduct(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'products.manage');

        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'category_id' => 'sometimes|required|exists:categories,id',
            'price' => 'sometimes|required|numeric|min:0',
            'compare_at_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'sometimes|required|integer|min:0',
            'short_description' => 'nullable|string',
            'description' => 'sometimes|required|string',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'is_best_seller' => 'boolean',
            'is_active' => 'boolean',
        ]);

        $product->update($validated);

        return response()->json([
            'message' => 'Product updated successfully',
            'product' => $product->load(['category', 'primaryImage', 'variants']),
        ]);
    }

    public function deleteProduct(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'products.manage');

        $product = Product::findOrFail($id);
        $product->delete();

        return response()->json(['message' => 'Product deleted successfully']);
    }
}
