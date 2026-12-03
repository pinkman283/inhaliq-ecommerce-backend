<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\AccountingService;
use App\Services\InventoryCostingService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Facades\Log;

class OrderObserver
{
    /**
     * Handle the Order "created" event.
     */
    public function created(Order $order): void
    {
        try {
            // Walk-in POS Orders are fulfilled upon creation when items already exist (otherwise caller invokes fulfillment after inserting items)
            if ($order->order_source === 'pos' && $order->items()->exists()) {
                InventoryCostingService::fulfillOrderAndComputeCogs($order);
                AccountingService::postOrderSale($order);
            }
        } catch (\Throwable $e) {
            Log::error("[OrderObserver] Failed to process POS sale for order #{$order->order_number}: {$e->getMessage()}", [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Handle the Order "updated" event.
     */
    public function updated(Order $order): void
    {
        try {
            // 1. Order Status transitioned to 'delivered': Fulfill FIFO COGS and recognize Revenue
            if ($order->wasChanged('order_status') && $order->order_status === 'delivered') {
                InventoryCostingService::fulfillOrderAndComputeCogs($order);
                AccountingService::postOrderSale($order);
            }

            // 2. Order Status transitioned to 'cancelled': Reverse revenue and preserve cancelled invoice state
            if ($order->wasChanged('order_status') && $order->order_status === 'cancelled') {
                app(SalesInvoiceService::class)->cancelForOrder($order, 'Order status transitioned to cancelled');
                AccountingService::postOrderCancellation($order);
            }
        } catch (\Throwable $e) {
            Log::error("[OrderObserver] Error handling status change for order #{$order->order_number}: {$e->getMessage()}", [
                'order_id' => $order->id,
                'status' => $order->order_status,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }
}

