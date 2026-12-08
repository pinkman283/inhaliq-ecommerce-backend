<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Atomic, transaction-safe sequence allocator for permanent document identifiers
 * (Order Numbers, Sales Invoice Numbers, Journal Entries, Returns, Settlements, Vouchers).
 *
 * Uses row-level pessimistic locking (`lockForUpdate`) scoped by document_type + scope_key
 * so concurrent requests across workers never generate colliding numbers.
 */
class DocumentSequenceService
{
    public static function nextOrderNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'order',
            prefixBase: 'ORD',
            table: 'orders',
            column: 'order_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextInvoiceNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'sales_invoice',
            prefixBase: 'INV',
            table: 'sales_invoices',
            column: 'invoice_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextAmendmentNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'order_amendment',
            prefixBase: 'AMD',
            table: 'order_amendments',
            column: 'amendment_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextJournalEntryNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'journal_entry',
            prefixBase: 'JE',
            table: 'journal_entries',
            column: 'entry_number',
            scopeKey: $ymd,
            padLength: 4
        );
    }

    public static function nextReturnNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'order_return',
            prefixBase: 'RET',
            table: 'order_returns',
            column: 'return_number',
            scopeKey: $ymd,
            padLength: 4
        );
    }

    public static function nextSettlementNumber(string $provider, ?CarbonInterface $date = null): string
    {
        $providerCode = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $provider) ?: 'CUR', 0, 3));
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'courier_settlement_' . strtolower($providerCode),
            prefixBase: 'SET-' . $providerCode,
            table: 'courier_settlements',
            column: 'settlement_number',
            scopeKey: $ymd,
            padLength: 3
        );
    }

    public static function nextBankReconciliationNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'bank_reconciliation',
            prefixBase: 'BREC',
            table: 'reconciliation_sessions',
            column: 'session_number',
            scopeKey: $ymd,
            padLength: 4
        );
    }

    public static function nextExpenseNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'expense',
            prefixBase: 'EXP',
            table: 'expenses',
            column: 'expense_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextVendorCode(?int $year = null): string
    {
        return self::allocate(
            documentType: 'vendor',
            prefixBase: 'VND',
            table: 'vendors',
            column: 'vendor_code',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextPurchaseOrderNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'purchase_order',
            prefixBase: 'PO',
            table: 'purchase_orders',
            column: 'po_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextGoodsReceiptNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'goods_receipt',
            prefixBase: 'GRN',
            table: 'goods_receipts',
            column: 'receipt_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextSupplierInvoiceNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'supplier_invoice',
            prefixBase: 'BILL',
            table: 'supplier_invoices',
            column: 'invoice_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextOrderPaymentNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'order_payment',
            prefixBase: 'PAY',
            table: 'order_payments',
            column: 'payment_number',
            scopeKey: $ymd,
            padLength: 6
        );
    }

    public static function nextCustomerPaymentNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'customer_payment',
            prefixBase: 'CPAY',
            table: 'customer_payments',
            column: 'payment_number',
            scopeKey: $ymd,
            padLength: 6
        );
    }

    public static function nextSupplierPaymentNumber(?CarbonInterface $date = null): string
    {
        $ymd = ($date ?? now())->format('Ymd');

        return self::allocate(
            documentType: 'supplier_payment',
            prefixBase: 'SPAY',
            table: 'supplier_payments',
            column: 'payment_number',
            scopeKey: $ymd,
            padLength: 6
        );
    }

    public static function nextSupplierAdvanceNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'supplier_advance',
            prefixBase: 'SADV',
            table: 'supplier_payments',
            column: 'payment_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextSupplierAllocationNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'supplier_payment_allocation',
            prefixBase: 'SPALLOC',
            table: 'supplier_payment_allocations',
            column: 'allocation_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextPurchaseReturnNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'purchase_return',
            prefixBase: 'PRET',
            table: 'purchase_returns',
            column: 'return_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextSupplierAdjustmentNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'supplier_adjustment',
            prefixBase: 'SADJ',
            table: 'supplier_adjustments',
            column: 'adjustment_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextAdjustmentNumber(?int $year = null): string
    {
        return self::allocate(
            documentType: 'refund_adjustment',
            prefixBase: 'ADJ',
            table: 'refund_adjustments',
            column: 'adjustment_number',
            scopeKey: (string) ($year ?? (int) now()->year),
            padLength: 6
        );
    }

    public static function nextStocktakeNumber(?\Carbon\CarbonInterface $date = null): string
    {
        $dateScope = ($date ?? now())->format('Ymd');
        return self::allocate(
            documentType: 'stocktake',
            prefixBase: 'STK',
            table: 'stocktakes',
            column: 'stocktake_number',
            scopeKey: $dateScope,
            padLength: 4
        );
    }

    private static function allocate(
        string $documentType,
        string $prefixBase,
        string $table,
        string $column,
        string $scopeKey,
        int $padLength = 6
    ): string {
        $prefix = rtrim($prefixBase, '-') . '-' . $scopeKey . '-';

        return DB::transaction(function () use ($documentType, $scopeKey, $prefix, $table, $column, $padLength) {
            $now = now();

            DB::table('document_sequences')->insertOrIgnore([
                'document_type' => $documentType,
                'scope_key' => $scopeKey,
                'prefix' => $prefix,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $seq = DB::table('document_sequences')
                ->where('document_type', $documentType)
                ->where('scope_key', $scopeKey)
                ->lockForUpdate()
                ->first();

            $next = (int) ($seq?->last_number ?? 0) + 1;

            // Index probe ensures safety even if legacy/seeded rows already exist for this prefix
            do {
                $candidate = $prefix . str_pad((string) $next, $padLength, '0', STR_PAD_LEFT);
                $collision = DB::table($table)->where($column, $candidate)->exists();
                if ($collision) {
                    $next++;
                }
            } while ($collision);

            DB::table('document_sequences')
                ->where('id', $seq->id)
                ->update([
                    'last_number' => $next,
                    'updated_at' => $now,
                ]);

            return $candidate;
        });
    }
}
