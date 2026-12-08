<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\CsvSanitizer;
use App\Services\SalesInvoiceService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSalesController extends Controller
{
    /**
     * Get paginated sales history with comprehensive filtering and KPI aggregates.
     */
    public function index(Request $request): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage', 'finance.reports_view');

        $query = Order::with(['items.product', 'items.variant', 'user', 'cashierUser', 'posRegisterSession.posRegister', 'salesInvoice'])
            ->latest('created_at');

        $this->applySalesFilters($request, $query);

        // Compute Aggregates on the Filtered Query Base (exclude cancelled & failed orders from sales totals)
        $statsBaseQuery = (clone $query)
            ->where('order_status', '!=', 'cancelled')
            ->where('payment_status', '!=', 'failed');
        $totalSales = (float) (clone $statsBaseQuery)->sum('total_amount');
        $totalTransactions = (clone $statsBaseQuery)->count();
        $avgTicket = $totalTransactions > 0 ? $totalSales / $totalTransactions : 0.0;

        $posSales = (float) (clone $statsBaseQuery)->where('order_source', 'pos')->sum('total_amount');
        $onlineSales = (float) (clone $statsBaseQuery)->where('order_source', 'online')->sum('total_amount');
        $totalTax = (float) (clone $statsBaseQuery)->sum('tax_amount');
        $totalDiscount = (float) (clone $statsBaseQuery)->sum('discount_amount');

        $perPage = (int) $request->input('per_page', 20);
        $sales = $query->paginate($perPage);

        return response()->json([
            'sales' => $sales,
            'summary' => [
                'total_sales' => round($totalSales, 2),
                'total_transactions' => $totalTransactions,
                'average_invoice_value' => round($avgTicket, 2),
                'pos_sales' => round($posSales, 2),
                'online_sales' => round($onlineSales, 2),
                'total_tax_collected' => round($totalTax, 2),
                'total_discount_given' => round($totalDiscount, 2),
            ]
        ]);
    }

    /**
     * Get detailed invoice data for an order.
     */
    public function invoice(Request $request, int $id): JsonResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage', 'finance.reports_view');

        $order = Order::with([
            'items.product',
            'items.variant',
            'user',
            'cashierUser',
            'posRegisterSession.posRegister',
            'latestShipment',
            'salesInvoice.items',
        ])->findOrFail($id);

        $salesInvoiceService = app(SalesInvoiceService::class);
        if ($request->filled('invoice_id')) {
            $invoice = \App\Models\SalesInvoice::with('items')
                ->where('order_id', $order->id)
                ->findOrFail((int) $request->input('invoice_id'));
        } else {
            $invoice = $salesInvoiceService->getOrIssueForOrder($order, $request->user()?->id);
        }

        return response()->json($salesInvoiceService->buildInvoicePayload($order, $invoice));
    }

    /**
     * Stream CSV export of sales records.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->checkPermission($request, 'orders.view', 'orders.manage', 'finance.reports_view');

        $query = Order::with(['items', 'cashierUser', 'posRegisterSession.posRegister', 'salesInvoice'])->latest('created_at');

        $this->applySalesFilters($request, $query);

        $filename = 'sales_ledger_' . now()->format('Y_m_d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'Invoice #',
                'Order #',
                'Date',
                'Source Channel',
                'Customer Name',
                'Customer Email',
                'Customer Phone',
                'Cashier / Terminal',
                'Payment Method',
                'Payment Status',
                'Subtotal',
                'Discount',
                'Tax',
                'Shipping',
                'Total Amount',
                'FIFO COGS',
                'Gross Profit',
            ]);

            $query->chunk(100, function ($orders) use ($handle) {
                foreach ($orders as $o) {
                    fputcsv($handle, CsvSanitizer::sanitizeRow([
                        $o->salesInvoice?->invoice_number ?? '',
                        $o->order_number,
                        $o->created_at->format('Y-m-d H:i:s'),
                        strtoupper($o->order_source ?? 'online'),
                        $o->customer_name,
                        $o->customer_email,
                        $o->customer_phone,
                        $o->cashierUser?->name ?? 'Storefront Gateway',
                        strtoupper(str_replace('_', ' ', $o->payment_method ?? 'cash')),
                        strtoupper($o->payment_status ?? 'paid'),
                        $o->subtotal,
                        $o->discount_amount,
                        $o->tax_amount,
                        $o->shipping_amount,
                        $o->total_amount,
                        $o->cogs_amount ?? 0.00,
                        $o->gross_profit ?? 0.00,
                    ]));
                }
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Apply shared sales filter parameters to index and export queries.
     */
    private function applySalesFilters(Request $request, $query): void
    {
        if ($request->filled('source') && $request->input('source') !== 'all') {
            $query->where('order_source', $request->input('source'));
        }

        if ($request->filled('order_status') && $request->input('order_status') !== 'all') {
            $query->where('order_status', $request->input('order_status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhere('customer_email', 'like', "%{$search}%")
                  ->orWhere('customer_phone', 'like', "%{$search}%")
                  ->orWhere('payment_transaction_id', 'like', "%{$search}%")
                  ->orWhereHas('salesInvoices', function ($iq) use ($search) {
                      $iq->where('invoice_number', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('payment_status') && $request->input('payment_status') !== 'all') {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('payment_method') && $request->input('payment_method') !== 'all') {
            $query->where('payment_method', $request->input('payment_method'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }
    }
}
