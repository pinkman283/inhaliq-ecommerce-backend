<?php

namespace App\Observers;

use App\Models\OrderPayment;
use App\Services\AccountingService;
use Illuminate\Support\Facades\Log;

class OrderPaymentObserver
{
    private const INCOMING_COLLECTION_TYPES = [
        'collection',
        'partial_payment',
        'full_payment',
        'advance',
    ];

    /**
     * Handle the OrderPayment "saved" event (after create or update).
     * Only completed incoming payment collections trigger collection journal entries;
     * refunds ('type' === 'refund') and non-positive amounts are excluded.
     */
    public function saved(OrderPayment $payment): void
    {
        try {
            if (
                $payment->status === 'completed'
                && in_array($payment->type, self::INCOMING_COLLECTION_TYPES, true)
                && (float) $payment->amount > 0
            ) {
                AccountingService::postOrderPayment($payment);
            }
        } catch (\Throwable $e) {
            Log::error("[OrderPaymentObserver] Failed to post payment journal entry for #{$payment->payment_number}: {$e->getMessage()}", [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'amount' => $payment->amount,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }
}

