<?php

namespace App\Observers;

use App\Models\OrderPayment;
use App\Services\AccountingService;
use Illuminate\Support\Facades\Log;

class OrderPaymentObserver
{
    /**
     * Handle the OrderPayment "saved" event (after create or update).
     */
    public function saved(OrderPayment $payment): void
    {
        try {
            // Only completed payments generate General Ledger entries
            if ($payment->status === 'completed') {
                AccountingService::postOrderPayment($payment);
            }
        } catch (\Throwable $e) {
            Log::error("[OrderPaymentObserver] Failed to post payment journal entry for #{$payment->payment_number}: {$e->getMessage()}", [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'amount' => $payment->amount,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}

