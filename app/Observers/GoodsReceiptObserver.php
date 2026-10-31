<?php

namespace App\Observers;

use App\Models\GoodsReceipt;
use App\Services\AccountingService;
use Illuminate\Support\Facades\Log;

class GoodsReceiptObserver
{
    /**
     * Handle the GoodsReceipt "saved" event.
     */
    public function saved(GoodsReceipt $receipt): void
    {
        try {
            if ($receipt->status === 'received' || $receipt->status === 'approved') {
                AccountingService::postGoodsReceipt($receipt);
            }
        } catch (\Throwable $e) {
            Log::error("[GoodsReceiptObserver] Failed to post goods receipt journal for GRN #{$receipt->receipt_number}: {$e->getMessage()}", [
                'receipt_id' => $receipt->id,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}

