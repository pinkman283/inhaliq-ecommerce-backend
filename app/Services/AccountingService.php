<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\CourierSettlement;
use App\Models\PurchaseReturn;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AccountingService
{
    /**
     * Post a balanced journal entry with multiple debit/credit lines.
     *
     * @param array{
     *     entry_date: string|Carbon,
     *     narration: string,
     *     reference_type?: string|null,
     *     reference_id?: int|string|null,
     *     reference_number?: string|null,
     *     created_by_user_id?: int|null,
     *     posted_by_user_id?: int|null,
     *     idempotency_key?: string|null,
     *     source_module?: string|null,
     *     status?: string
     * } $header
     * @param array<int, array{
     *     account_code?: string,
     *     chart_of_account_id?: int,
     *     debit: float,
     *     credit: float,
     *     memo?: string|null
     * }> $lines
     */
    public static function postJournalEntry(array $header, array $lines): JournalEntry
    {
        // 1. Validate & normalize lines and fixed-point balance up front
        $totalDebit = 0.00;
        $totalCredit = 0.00;
        $rawLines = [];

        foreach ($lines as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);

            if ($debit <= 0 && $credit <= 0) {
                continue; // Skip zero-value lines
            }

            $totalDebit = round($totalDebit + $debit, 2);
            $totalCredit = round($totalCredit + $credit, 2);
            $rawLines[] = [
                'chart_of_account_id' => $line['chart_of_account_id'] ?? null,
                'account_code' => $line['account_code'] ?? null,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $line['memo'] ?? null,
            ];
        }

        if (empty($rawLines)) {
            throw new InvalidArgumentException("A journal entry must have at least one non-zero line.");
        }

        // Fixed-point exact equality check: Debits must strictly equal Credits
        $debitFormatted = sprintf('%.2f', $totalDebit);
        $creditFormatted = sprintf('%.2f', $totalCredit);

        if ($debitFormatted !== $creditFormatted) {
            throw new InvalidArgumentException(
                "Journal entry is out of balance! Total Debits (৳{$debitFormatted}) must strictly equal Total Credits (৳{$creditFormatted})."
            );
        }

        $idemKey = !empty($header['idempotency_key']) ? trim((string) $header['idempotency_key']) : null;

        // 2. Fast Idempotency Check + conflict verification
        if ($idemKey !== null) {
            $existing = JournalEntry::where('idempotency_key', $idemKey)->with('lines.account')->first();
            if ($existing) {
                self::assertIdempotentMatch($existing, $header, $totalDebit, $idemKey);
                return $existing;
            }
        }

        // 3. Period Lock Guard: verify entry_date falls within an open accounting period
        $entryDate = Carbon::parse($header['entry_date'] ?? now());
        $isFiscalYearCloseModule = ($header['source_module'] ?? null) === 'FISCAL_YEAR_CLOSE';
        if ($isFiscalYearCloseModule && in_array($header['reference_type'] ?? null, ['FiscalYearClose', 'Reversal'], true)) {
            $fyId = ($header['reference_type'] ?? null) === 'FiscalYearClose'
                ? (int) ($header['reference_id'] ?? 0)
                : (int) (JournalEntry::where('id', (int) ($header['reference_id'] ?? 0))->value('reference_id') ?? 0);
            $fy = \App\Models\FiscalYear::find($fyId);
            if ($fy) {
                PeriodLockGuard::assertYearEndPostingAllowed(
                    $entryDate,
                    $fy,
                    ($header['reference_type'] ?? null) === 'Reversal'
                );
            } else {
                PeriodLockGuard::assertOpen($entryDate, true);
            }
        } else {
            $allowClosingAdjustments = ($header['reference_type'] ?? null) === 'Manual'
                && !empty($header['allow_closing_adjustments']);
            PeriodLockGuard::assertOpen($entryDate, $allowClosingAdjustments);
        }

        try {
            return DB::transaction(function () use ($header, $rawLines, $entryDate, $idemKey, $totalDebit) {
                if ($idemKey !== null) {
                    $lockedExisting = JournalEntry::where('idempotency_key', $idemKey)
                        ->with('lines.account')
                        ->lockForUpdate()
                        ->first();
                    if ($lockedExisting) {
                        self::assertIdempotentMatch($lockedExisting, $header, $totalDebit, $idemKey);
                        return $lockedExisting;
                    }
                }

                $processedLines = [];
                $coaCache = [];

                foreach ($rawLines as $line) {
                    $coaId = $line['chart_of_account_id'] ?? null;
                    if (!$coaId && !empty($line['account_code'])) {
                        $code = trim((string) $line['account_code']);
                        if (!isset($coaCache[$code])) {
                            $coa = self::resolveChartOfAccount($code);
                            if (!$coa) {
                                $coa = ChartOfAccount::firstOrCreate(
                                    ['account_code' => $code],
                                    [
                                        'account_name' => "System Account {$code}",
                                        'account_type' => 'asset',
                                        'is_system' => true,
                                        'is_active' => true,
                                    ]
                                );
                            }
                            $coaCache[$code] = $coa->id;
                        }
                        $coaId = $coaCache[$code];
                    }

                    if (!$coaId) {
                        throw new InvalidArgumentException("Each journal entry line must specify a valid chart_of_account_id or account_code.");
                    }

                    $processedLines[] = [
                        'chart_of_account_id' => $coaId,
                        'debit' => $line['debit'],
                        'credit' => $line['credit'],
                        'memo' => $line['memo'],
                    ];
                }

                // Concurrency-safe entry number allocated via DocumentSequenceService
                $entryNumber = DocumentSequenceService::nextJournalEntryNumber($entryDate);

                $status = $header['status'] ?? 'posted';
                $postedBy = $status === 'posted'
                    ? ($header['posted_by_user_id'] ?? $header['created_by_user_id'] ?? (auth()->check() ? auth()->id() : null))
                    : null;

                $journalEntry = JournalEntry::create([
                    'entry_number' => $entryNumber,
                    'entry_date' => $entryDate->toDateString(),
                    'reference_type' => $header['reference_type'] ?? null,
                    'reference_id' => $header['reference_id'] ?? null,
                    'reference_number' => $header['reference_number'] ?? null,
                    'narration' => $header['narration'] ?? $header['description'] ?? 'General Journal Entry',
                    'status' => $status,
                    'created_by_user_id' => $header['created_by_user_id'] ?? null,
                    'posted_at' => $status === 'posted' ? now() : null,
                    'posted_by_user_id' => $postedBy,
                    'is_reversed' => false,
                    'reversal_entry_id' => null,
                    'idempotency_key' => $idemKey,
                    'source_module' => $header['source_module'] ?? null,
                ]);

                foreach ($processedLines as $pLine) {
                    $journalEntry->lines()->create($pLine);
                }

                // Update associated bank accounts only when posted
                if ($status === 'posted') {
                    self::syncBankBalances();
                }

                return $journalEntry->load('lines.account');
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if ($idemKey !== null) {
                $existing = JournalEntry::where('idempotency_key', $idemKey)->with('lines.account')->first();
                if ($existing) {
                    self::assertIdempotentMatch($existing, $header, $totalDebit, $idemKey);
                    return $existing;
                }
            }
            throw $e;
        }
    }

    private static function assertIdempotentMatch(JournalEntry $existing, array $header, float $incomingDebit, string $idemKey): void
    {
        $existingDebit = round((float) $existing->lines->sum('debit'), 2);
        $incomingRefType = $header['reference_type'] ?? null;
        $incomingRefId = isset($header['reference_id']) ? (int) $header['reference_id'] : null;

        $refMismatch = ($incomingRefType !== null && $existing->reference_type !== null && $existing->reference_type !== $incomingRefType)
            || ($incomingRefId !== null && $existing->reference_id !== null && (int) $existing->reference_id !== $incomingRefId);
        $amountMismatch = abs($existingDebit - round($incomingDebit, 2)) > 0.01;

        if ($refMismatch || $amountMismatch) {
            throw new InvalidArgumentException(
                "Idempotency key '{$idemKey}' is already bound to a different journal operation ({$existing->entry_number})."
            );
        }
    }

    /**
     * Immutably reverse a posted journal entry with contra lines and audit linking.
     */
    public static function reverseJournalEntry(
        JournalEntry $entry,
        string $reason,
        ?int $userId = null,
        ?string $reversalDate = null,
        bool $allowFiscalCloseReopen = false
    ): JournalEntry {
        return DB::transaction(function () use ($entry, $reason, $userId, $reversalDate, $allowFiscalCloseReopen) {
            $locked = JournalEntry::where('id', $entry->id)->lockForUpdate()->with('lines.account')->firstOrFail();

            if ($locked->is_reversed) {
                throw new InvalidArgumentException("Journal entry {$locked->entry_number} has already been reversed.");
            }

            if ($locked->status !== 'posted') {
                throw new InvalidArgumentException("Only posted journal entries can be reversed.");
            }

            if ($locked->lines->isEmpty()) {
                throw new InvalidArgumentException("Cannot reverse an empty journal entry.");
            }

            $revDateStr = $reversalDate
                ? Carbon::parse($reversalDate)->toDateString()
                : now()->toDateString();

            if (!($allowFiscalCloseReopen && $locked->reference_type === 'FiscalYearClose')) {
                PeriodLockGuard::assertOpen($revDateStr);
            }

            // Build contra lines (Debits become Credits, Credits become Debits)
            $contraLines = [];
            foreach ($locked->lines as $line) {
                $contraLines[] = [
                    'chart_of_account_id' => $line->chart_of_account_id,
                    'debit' => (float) $line->credit,
                    'credit' => (float) $line->debit,
                    'memo' => "Reversal: " . ($line->memo ?: "Line {$line->id} of {$locked->entry_number}"),
                ];
            }

            $header = [
                'entry_date' => $revDateStr,
                'reference_type' => 'Reversal',
                'reference_id' => $locked->id,
                'reference_number' => 'REV-' . $locked->entry_number,
                'narration' => "Reversal of entry {$locked->entry_number}: {$reason}",
                'created_by_user_id' => $userId ?: (auth()->check() ? auth()->id() : null),
                'posted_by_user_id' => $userId ?: (auth()->check() ? auth()->id() : null),
                'idempotency_key' => "REV-JE-{$locked->id}",
                'source_module' => $locked->source_module ?: 'GL_REVERSAL',
                'status' => 'posted',
            ];

            $reversalEntry = self::postJournalEntry($header, $contraLines);

            // Link original and reversal
            $locked->update([
                'is_reversed' => true,
                'reversal_entry_id' => $reversalEntry->id,
            ]);

            $reversalEntry->update([
                'reversal_entry_id' => $locked->id,
            ]);

            return $reversalEntry;
        });
    }

    /**
     * Safely reverse an eligible posted Manual journal entry from the General Ledger UI.
     * Subledger-backed entries MUST be reversed from their source document, never here.
     */
    public static function reverseManualJournalEntry(
        JournalEntry $entry,
        string $reason,
        int $userId,
        ?string $reversalDate = null
    ): JournalEntry {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("Please enter a reason for reversing this journal entry.");
        }

        return DB::transaction(function () use ($entry, $cleanReason, $userId, $reversalDate) {
            $locked = JournalEntry::where('id', $entry->id)->lockForUpdate()->with('lines.account')->firstOrFail();

            if ($locked->status !== 'posted') {
                throw new InvalidArgumentException("Only posted journal entries can be reversed.");
            }

            if ($locked->is_reversed) {
                throw new InvalidArgumentException("Journal entry {$locked->entry_number} has already been reversed.");
            }

            $isManual = $locked->reference_type === 'Manual'
                && !in_array($locked->source_module, ['FISCAL_YEAR_CLOSE', 'ORDER', 'ORDER_PAYMENT', 'ORDER_RETURN', 'REFUND_ADJUSTMENT', 'P2P', 'EXPENSE', 'COURIER_SETTLEMENT', 'BANK_TRANSFER'], true);

            if (!$isManual) {
                $docLabel = $locked->reference_type ?: ($locked->source_module ?: 'subledger');
                throw new InvalidArgumentException(
                    "Entry {$locked->entry_number} is linked to a {$docLabel} record. Please reverse or cancel it from that document instead."
                );
            }

            $revDateStr = $reversalDate
                ? Carbon::parse($reversalDate)->toDateString()
                : now()->toDateString();

            PeriodLockGuard::assertOpen($revDateStr);

            $reversal = self::reverseJournalEntry($locked, $cleanReason, $userId, $revDateStr);

            $actor = User::find($userId);
            \App\Models\AuditLog::log(
                $actor,
                'journal_entry.manual_reversed',
                'JournalEntry',
                $locked->id,
                "Reversed manual journal entry {$locked->entry_number} via {$reversal->entry_number} on {$revDateStr}. Reason: {$cleanReason}",
                ['is_reversed' => false],
                ['is_reversed' => true, 'reversal_entry_id' => $reversal->id, 'reversal_date' => $revDateStr]
            );

            return $reversal->fresh(['lines.account', 'createdByUser', 'reversalEntry']);
        });
    }

    /**
     * Post journal entry for an Order sale.
     * Accrual Accounting:
     * Debits: Cash/Bank (if paid) OR Accounts Receivable (if unpaid) + Sales Discounts
     * Credits: Sales Revenue + Shipping Income + Sales Tax Payable
     * + COGS & Inventory entry if cogs_amount > 0.
     */
    public static function postOrderSale(Order $order, array $paymentBreakdown = []): ?JournalEntry
    {
        // Don't post cancelled orders
        if ($order->order_status === 'cancelled') {
            return null;
        }

        // Avoid duplicate entry
        $existing = JournalEntry::where('reference_type', 'Order')
            ->where('reference_id', $order->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $orderDate = $order->created_at ?: now();
        $isPaid = $order->payment_status === 'paid';
        $isPos = $order->order_source === 'pos';
        $isDelivered = $order->order_status === 'delivered';

        // Under IFRS 15, for online orders, revenue and inventory relief are recognized upon delivery!
        // Unconfirmed or pending online orders do not recognize revenue before fulfillment.
        if (!$isPos && !$isDelivered) {
            return null;
        }

        $totalAmount = round((float) $order->total_amount, 2);
        $subtotal = round((float) $order->subtotal, 2);
        $shipping = round((float) $order->shipping_amount, 2);
        $tax = round((float) $order->tax_amount, 2);
        $discount = round((float) $order->discount_amount, 2);
        $manualDiscount = round((float) ($order->manual_discount_amount ?? 0), 2);
        $promoDiscount = max(0.00, round($discount - $manualDiscount, 2));
        $additionalChargesTotal = round((float) ($order->additional_charges_total ?? 0), 2);
        $storeCredit = round((float) ($order->store_credit_amount ?? 0), 2);

        $shippingDiscount = 0.00;
        if (!empty($order->promotion_discount_details) && is_array($order->promotion_discount_details)) {
            foreach ($order->promotion_discount_details as $pdd) {
                if (($pdd['discount_type'] ?? '') === 'free_shipping') {
                    $shippingDiscount += (float) ($pdd['discount_amount'] ?? 0.00);
                }
            }
        }
        $shippingDiscount = round($shippingDiscount, 2);
        $totalDiscountAmount = round($discount + $shippingDiscount, 2);
        $grossShipping = round($shipping + $shippingDiscount, 2);

        // Determine clearing / funding account code(s)
        $orderMethod = strtolower(trim((string) ($order->payment_method ?? 'cash_on_delivery')));
        $isCodOrder = in_array($orderMethod, ['cash_on_delivery', 'cod'], true);
        $unpaidReceivableAccount = $isCodOrder ? '1120' : '1100';
        $paymentAccountCode = $unpaidReceivableAccount;
        $posDebitSplits = [];

        $mapPosMethodToAccount = function (string $m): string {
            $m = strtolower(trim($m));
            if (in_array($m, ['bkash', 'nagad', 'rocket', 'upay', 'mfs', 'mobile_money'], true)) {
                return '1030'; // Digital Wallets / MFS
            }
            if (in_array($m, ['credit_card', 'debit_card', 'card', 'bank', 'bank_transfer', 'pos_terminal'], true)) {
                return '1020'; // Main Bank Account
            }
            if (in_array($m, ['cash_on_delivery', 'cod'], true)) {
                return '1120'; // Courier COD Clearing
            }
            return '1010'; // Cash on Hand (POS cash drawer)
        };

        if ($isPos) {
            if (empty($paymentBreakdown) && strtolower((string) ($order->payment_method ?? '')) === 'split') {
                $paymentBreakdown = $order->payments()
                    ->where('status', 'completed')
                    ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
                    ->get()
                    ->map(fn ($p) => ['method' => $p->payment_method, 'amount' => (float) $p->amount])
                    ->all();
            }

            if (!empty($paymentBreakdown)) {
                foreach ($paymentBreakdown as $leg) {
                    $legAmt = round((float) ($leg['amount'] ?? 0), 2);
                    if ($legAmt <= 0) {
                        continue;
                    }
                    $acct = $mapPosMethodToAccount((string) ($leg['method'] ?? 'cash'));
                    $posDebitSplits[$acct] = round(($posDebitSplits[$acct] ?? 0.00) + $legAmt, 2);
                }
            } else {
                $paymentAccountCode = $mapPosMethodToAccount((string) ($order->payment_method ?? 'cash'));
            }
        } elseif ($isPaid) {
            // For delivered prepaid orders, relieve the unearned Customer Advances liability
            $paymentAccountCode = '2020'; // Customer Advances & Store Credit
        }

        $revenueAccountCode = $isPos ? '4020' : '4010'; // POS Sales vs Online Sales

        $onlineDebitSplits = [];
        if (!$isPos && $totalAmount > 0) {
            $preDeliveryAdvance = self::getNetPreDeliveryOrderAdvanceBalance($order);
            if ($preDeliveryAdvance > 0.001) {
                $advanceApplied = min($totalAmount, $preDeliveryAdvance);
                $remainder = round(max(0.00, $totalAmount - $advanceApplied), 2);
                if ($advanceApplied > 0) {
                    $onlineDebitSplits[] = [
                        'account_code' => '2020',
                        'amount' => $advanceApplied,
                        'memo' => "Settle customer advance for Order #{$order->order_number}",
                    ];
                }
                if ($remainder > 0) {
                    $onlineDebitSplits[] = [
                        'account_code' => $unpaidReceivableAccount,
                        'amount' => $remainder,
                        'memo' => "Order #{$order->order_number} remaining settlement/receivable",
                    ];
                }
            }
        }

        $lines = [];

        // 1. Debit Cash/Bank/MFS, 2020 Advance, or Clearing/AR for amount paid/owed
        if ($totalAmount > 0) {
            if (!empty($posDebitSplits)) {
                foreach ($posDebitSplits as $acctCode => $splitAmt) {
                    if ($splitAmt > 0) {
                        $lines[] = [
                            'account_code' => $acctCode,
                            'debit' => $splitAmt,
                            'credit' => 0.00,
                            'memo' => "Order #{$order->order_number} split tender ({$acctCode})",
                        ];
                    }
                }
            } elseif (!empty($onlineDebitSplits)) {
                foreach ($onlineDebitSplits as $split) {
                    $lines[] = [
                        'account_code' => $split['account_code'],
                        'debit' => $split['amount'],
                        'credit' => 0.00,
                        'memo' => $split['memo'],
                    ];
                }
            } else {
                $lines[] = [
                    'account_code' => $paymentAccountCode,
                    'debit' => $totalAmount,
                    'credit' => 0.00,
                    'memo' => "Order #{$order->order_number} settlement/receivable",
                ];
            }
        }

        // 2. Debit Store Credit Liability (Account 2020: Customer Advances & Store Credit)
        if ($storeCredit > 0) {
            $lines[] = [
                'account_code' => '2020',
                'debit' => $storeCredit,
                'credit' => 0.00,
                'memo' => "Store credit redemption on Order #{$order->order_number}",
            ];
        }

        // 3. Debit Discount (Account 4090: Sales Discounts & Promotions)
        // Separates promotional discounts vs manual price/order discounts cleanly on distinct memo lines
        $promoWithShipping = round($promoDiscount + $shippingDiscount, 2);
        if ($promoWithShipping > 0) {
            $lines[] = [
                'account_code' => '4090', // Sales Discounts & Promotions
                'debit' => $promoWithShipping,
                'credit' => 0.00,
                'memo' => "Promotional discount on Order #{$order->order_number}" . ($shippingDiscount > 0 ? " (includes ৳{$shippingDiscount} free shipping)" : ""),
            ];
        }
        if ($manualDiscount > 0) {
            $lines[] = [
                'account_code' => '4090', // Sales Discounts & Promotions
                'debit' => $manualDiscount,
                'credit' => 0.00,
                'memo' => "Manual item/order discount on Order #{$order->order_number}",
            ];
        }

        // 4. Credit Revenue (Subtotal)
        if ($subtotal > 0) {
            $lines[] = [
                'account_code' => $revenueAccountCode,
                'debit' => 0.00,
                'credit' => $subtotal,
                'memo' => "Product revenue for Order #{$order->order_number}",
            ];
        }

        // 4b. Credit Additional Order Charges / Surcharges mapped by COA category (4010/4020, 4030, 4035, or historical 4040)
        if ($additionalChargesTotal > 0) {
            $chargesByAccount = [];
            $chargesList = is_array($order->additional_charges) ? $order->additional_charges : [];
            foreach ($chargesList as $chg) {
                $amt = round((float) ($chg['amount'] ?? 0), 2);
                if ($amt <= 0) {
                    continue;
                }
                $cat = strtolower(trim((string) ($chg['charge_type'] ?? 'other_income')));
                $acct = (string) ($chg['account_code'] ?? '');
                if ($cat === 'service_addon') {
                    $acct = $isPos ? '4020' : '4010';
                } elseif ($cat === 'shipping_surcharge') {
                    $acct = '4030';
                } elseif ($cat === 'other_income') {
                    $acct = '4035';
                } elseif (!in_array($acct, ['4010', '4020', '4030', '4035', '4040'], true)) {
                    $acct = '4035';
                }
                $chargesByAccount[$acct] = round(($chargesByAccount[$acct] ?? 0.00) + $amt, 2);
            }

            if (empty($chargesByAccount)) {
                $chargesByAccount['4035'] = $additionalChargesTotal;
            }

            foreach ($chargesByAccount as $acctCode => $chgAmt) {
                if ($chgAmt <= 0) {
                    continue;
                }
                $acctStr = (string) $acctCode;
                $memoLabel = match ($acctStr) {
                    '4030' => "Additional shipping/delivery surcharge for Order #{$order->order_number}",
                    '4010', '4020' => "Additional service/product add-on charge for Order #{$order->order_number}",
                    '4035' => "Additional handling/surcharge income for Order #{$order->order_number}",
                    default => "Additional non-operating order charge for Order #{$order->order_number}",
                };
                $lines[] = [
                    'account_code' => $acctStr,
                    'debit' => 0.00,
                    'credit' => $chgAmt,
                    'memo' => $memoLabel,
                ];
            }
        }

        // 5. Credit Shipping Income (Gross shipping revenue before free shipping promo)
        if ($grossShipping > 0) {
            $lines[] = [
                'account_code' => '4030', // Shipping & Delivery Income
                'debit' => 0.00,
                'credit' => $grossShipping,
                'memo' => "Shipping income for Order #{$order->order_number}" . ($shippingDiscount > 0 ? " (gross before free shipping promo)" : ""),
            ];
        }

        // 5. Credit Tax Payable (if any)
        if ($tax > 0) {
            $lines[] = [
                'account_code' => '2030', // Sales Tax / VAT Payable
                'debit' => 0.00,
                'credit' => $tax,
                'memo' => "Sales tax collected on Order #{$order->order_number}",
            ];
        }

        // 6. COGS & Inventory Relief (if cogs_amount exists)
        $cogs = round((float) ($order->cogs_amount ?? 0), 2);
        if ($cogs > 0) {
            $cogsAccountCode = $isPos ? '5020' : '5010';
            $lines[] = [
                'account_code' => $cogsAccountCode,
                'debit' => $cogs,
                'credit' => 0.00,
                'memo' => "Cost of Goods Sold for Order #{$order->order_number}",
            ];
            $lines[] = [
                'account_code' => '1200', // Merchandise Inventory
                'debit' => 0.00,
                'credit' => $cogs,
                'memo' => "Inventory relief for Order #{$order->order_number}",
            ];
        }

        $header = [
            'entry_date' => $orderDate,
            'reference_type' => 'Order',
            'reference_id' => $order->id,
            'reference_number' => $order->order_number,
            'narration' => "Sale recognized for Order #{$order->order_number} ({$order->customer_name})",
            'created_by_user_id' => $order->cashier_user_id ?: $order->user_id,
            'idempotency_key' => "ORD-SALE-{$order->id}",
            'source_module' => 'SALES_ORDER',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post journal entry for an operational Expense.
     * Debit OPEX account, Credit Cash/Bank.
     */
    public static function postExpense(Expense $expense): ?JournalEntry
    {
        if (in_array($expense->status, ['draft', 'cancelled'], true)) {
            return null;
        }

        $existing = JournalEntry::where('idempotency_key', "EXP-{$expense->id}")
            ->orWhere(function ($q) use ($expense) {
                $q->where('reference_type', 'Expense')->where('reference_id', $expense->id);
            })
            ->first();

        if ($existing) {
            return $existing;
        }

        $amount = round((float) $expense->amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $expense->loadMissing(['category.chartOfAccount', 'bankAccount.chartOfAccount']);

        // 1. Resolve Debit OPEX COA: explicit category COA first, then verified code/keyword fallback
        $debitLine = [
            'debit' => $amount,
            'credit' => 0.00,
            'memo' => "Expense: {$expense->title}",
        ];
        $explicitExpenseCoa = $expense->category?->chartOfAccount;
        if ($explicitExpenseCoa) {
            if ($explicitExpenseCoa->account_type !== 'expense') {
                throw new InvalidArgumentException(
                    "Expense category '{$expense->category->name}' must be mapped to an Expense COA account (got '{$explicitExpenseCoa->account_type}')."
                );
            }
            $debitLine['chart_of_account_id'] = $explicitExpenseCoa->id;
        } else {
            $debitLine['account_code'] = self::resolveFallbackExpenseCoaCode($expense);
        }

        // 2. Resolve Credit Cash/Bank COA: explicit BankAccount COA first, then payment_method fallback
        $creditLine = [
            'debit' => 0.00,
            'credit' => $amount,
            'memo' => "Payment for Expense #{$expense->expense_number}",
        ];
        $bankAccount = $expense->bankAccount;
        if ($bankAccount) {
            if ($bankAccount->chart_of_account_id) {
                $creditLine['chart_of_account_id'] = (int) $bankAccount->chart_of_account_id;
            } else {
                $acctType = strtolower((string) $bankAccount->account_type);
                $creditLine['account_code'] = $acctType === 'cash' ? '1010' : ($acctType === 'mfs' ? '1030' : '1020');
            }
        } else {
            $method = strtolower((string) ($expense->payment_method ?? ''));
            if ($method === 'cash') {
                $creditLine['account_code'] = '1010';
            } elseif (in_array($method, ['bkash', 'nagad', 'mfs', 'mobile_money'], true)) {
                $creditLine['account_code'] = '1030';
            } else {
                $creditLine['account_code'] = '1020';
            }
        }

        $lines = [$debitLine, $creditLine];

        $header = [
            'entry_date' => $expense->expense_date ?: $expense->created_at ?: now(),
            'reference_type' => 'Expense',
            'reference_id' => $expense->id,
            'reference_number' => $expense->expense_number,
            'narration' => "Operating Expense: {$expense->title}" . ($expense->payee_name ? " ({$expense->payee_name})" : ''),
            'created_by_user_id' => $expense->created_by_user_id,
            'idempotency_key' => "EXP-{$expense->id}",
            'source_module' => 'EXPENSE',
            'status' => 'posted',
        ];

        $entry = self::postJournalEntry($header, $lines);

        if ((int) ($expense->journal_entry_id ?? 0) !== (int) $entry->id) {
            $expense->updateQuietly(['journal_entry_id' => $entry->id]);
        }

        return $entry;
    }

    /**
     * Legacy fallback when an expense category does not yet have an explicit chart_of_account_id.
     */
    private static function resolveFallbackExpenseCoaCode(Expense $expense): string
    {
        $code = strtoupper(trim((string) ($expense->category?->code ?? '')));
        $codeMap = [
            'RNT' => '6010',
            'SAL' => '6020',
            'MKT' => '6030',
            'PKG' => '6040',
            'UTL' => '6050',
            'SFT' => '6060',
            'BNK' => '6070',
            'MNT' => '6090',
            'OFC' => '6090',
        ];
        if (isset($codeMap[$code])) {
            return $codeMap[$code];
        }

        $catName = strtolower((string) ($expense->category?->name ?? $expense->title ?? ''));
        if (str_contains($catName, 'rent') || str_contains($catName, 'facility') || str_contains($catName, 'lease')) {
            return '6010';
        }
        if (str_contains($catName, 'salar') || str_contains($catName, 'wage') || str_contains($catName, 'payroll') || str_contains($catName, 'bonus')) {
            return '6020';
        }
        if (str_contains($catName, 'market') || str_contains($catName, 'advert') || str_contains($catName, 'promo')) {
            return '6030';
        }
        if (str_contains($catName, 'courier') || str_contains($catName, 'deliver') || str_contains($catName, 'ship') || str_contains($catName, 'freight') || str_contains($catName, 'packag')) {
            return '6040';
        }
        if (str_contains($catName, 'utilit') || str_contains($catName, 'electric') || str_contains($catName, 'power') || str_contains($catName, 'internet') || str_contains($catName, 'connect')) {
            return '6050';
        }
        if (str_contains($catName, 'soft') || str_contains($catName, 'cloud') || str_contains($catName, 'host') || str_contains($catName, 'saas') || str_contains($catName, 'subscrip')) {
            return '6060';
        }
        if (str_contains($catName, 'fee') || str_contains($catName, 'gateway') || str_contains($catName, 'stripe') || str_contains($catName, 'bank')) {
            return '6070';
        }

        return '6090';
    }

    /**
     * Post journal entry for Goods Receipt from Supplier.
     * Debit Merchandise Inventory (1200), Credit Goods Received Not Invoiced / GRNI (2015).
     */
    public static function postGoodsReceipt(GoodsReceipt $receipt): ?JournalEntry
    {
        if ($receipt->status === 'reversed') {
            return null;
        }

        $existing = JournalEntry::where('idempotency_key', "GRN-{$receipt->id}")
            ->orWhere(function ($q) use ($receipt) {
                $q->where('reference_type', 'GoodsReceipt')->where('reference_id', $receipt->id);
            })
            ->first();

        if ($existing) {
            return $existing;
        }

        $receiptTotal = 0.00;
        foreach ($receipt->items as $item) {
            $receiptTotal += round((float) ($item->quantity_received * $item->unit_cost), 2);
        }

        if ($receiptTotal <= 0) {
            return null;
        }

        $lines = [
            [
                'account_code' => '1200', // Merchandise Inventory
                'debit' => $receiptTotal,
                'credit' => 0.00,
                'memo' => "Inventory received via GRN #{$receipt->receipt_number}",
            ],
            [
                'account_code' => '2015', // Goods Received Not Invoiced (GRNI)
                'debit' => 0.00,
                'credit' => $receiptTotal,
                'memo' => "GRNI accrued for {$receipt->vendor?->name} (PO #{$receipt->purchaseOrder?->po_number})",
            ],
        ];

        $header = [
            'entry_date' => $receipt->received_date ?: $receipt->created_at ?: now(),
            'reference_type' => 'GoodsReceipt',
            'reference_id' => $receipt->id,
            'reference_number' => $receipt->receipt_number,
            'narration' => "Procurement Inventory Received from {$receipt->vendor?->name} (PO #{$receipt->purchaseOrder?->po_number})",
            'created_by_user_id' => $receipt->received_by_user_id,
            'idempotency_key' => "GRN-{$receipt->id}",
            'source_module' => 'PROCUREMENT',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post journal entry for Supplier Invoice (Vendor Bill) clearing GRNI (2015) into AP (2010),
     * recognizing approved freight-in (5045) and purchase price variances (5040).
     */
    public static function postSupplierInvoice(SupplierInvoice $bill): JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', "BILL-{$bill->id}")
            ->orWhere(function ($q) use ($bill) {
                $q->where('reference_type', 'SupplierInvoice')->where('reference_id', $bill->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $bill->loadMissing(['items.expenseAccount', 'vendor', 'purchaseOrder']);

        $totalPayable = round((float) $bill->total_amount, 2);
        if ($totalPayable <= 0) {
            throw new InvalidArgumentException("SupplierInvoice {$bill->invoice_number} total amount must be greater than zero.");
        }

        $lines = [];
        $freightAndOther = round((float) $bill->shipping_amount + (float) $bill->other_charges, 2);
        $vendorName = $bill->vendor?->company_name ?: $bill->vendor?->name ?: "Vendor #{$bill->vendor_id}";

        if ($bill->bill_type === 'grn_matched') {
            $matchedGrni = round((float) $bill->matched_grni_amount, 2);
            $variance = round((float) $bill->variance_amount, 2);

            if ($matchedGrni > 0) {
                $lines[] = [
                    'account_code' => '2015',
                    'debit' => $matchedGrni,
                    'credit' => 0.00,
                    'memo' => "Clear GRNI on {$bill->invoice_number} (Vendor Ref: {$bill->vendor_invoice_number})",
                ];
            }

            if ($freightAndOther > 0) {
                $lines[] = [
                    'account_code' => '5045',
                    'debit' => $freightAndOther,
                    'credit' => 0.00,
                    'memo' => "Inbound freight & landed charges on {$bill->invoice_number}",
                ];
            }

            if ($variance > 0) {
                $lines[] = [
                    'account_code' => '5040',
                    'debit' => $variance,
                    'credit' => 0.00,
                    'memo' => "Unfavorable purchase price variance on {$bill->invoice_number}",
                ];
            } elseif ($variance < 0) {
                $lines[] = [
                    'account_code' => '5040',
                    'debit' => 0.00,
                    'credit' => abs($variance),
                    'memo' => "Favorable purchase price variance on {$bill->invoice_number}",
                ];
            }
        } elseif ($bill->bill_type === 'freight_only') {
            $lines[] = [
                'account_code' => '5045',
                'debit' => $totalPayable,
                'credit' => 0.00,
                'memo' => "Supplier freight invoice {$bill->invoice_number} ({$bill->vendor_invoice_number})",
            ];
        } else {
            // direct_service: expense account per line (defaults to 6090) + optional header freight/other
            $groupedExpenses = [];
            foreach ($bill->items as $item) {
                $code = $item->expenseAccount?->account_code ?: '6090';
                $groupedExpenses[$code] = round(($groupedExpenses[$code] ?? 0.00) + (float) $item->line_total, 2);
            }
            foreach ($groupedExpenses as $code => $amt) {
                if ($amt > 0) {
                    $lines[] = [
                        'account_code' => $code,
                        'debit' => $amt,
                        'credit' => 0.00,
                        'memo' => "Direct vendor service charge on {$bill->invoice_number}",
                    ];
                }
            }
            if ($freightAndOther > 0) {
                $lines[] = [
                    'account_code' => '5045',
                    'debit' => $freightAndOther,
                    'credit' => 0.00,
                    'memo' => "Shipping/other charges on {$bill->invoice_number}",
                ];
            }
        }

        $lines[] = [
            'account_code' => '2010',
            'debit' => 0.00,
            'credit' => $totalPayable,
            'memo' => "Payable recognized to {$vendorName} for {$bill->invoice_number} ({$bill->vendor_invoice_number})",
        ];

        $header = [
            'entry_date' => $bill->invoice_date ?: now(),
            'reference_type' => 'SupplierInvoice',
            'reference_id' => $bill->id,
            'reference_number' => $bill->invoice_number,
            'narration' => "Supplier Invoice {$bill->invoice_number} ({$bill->vendor_invoice_number}) from {$vendorName}",
            'created_by_user_id' => $bill->created_by_user_id,
            'posted_by_user_id' => $bill->posted_by_user_id,
            'idempotency_key' => "BILL-{$bill->id}",
            'source_module' => 'PROCUREMENT_BILL',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post operational OrderPayment to the General Ledger.
     * Aligns with IFRS 15:
     * - If order is not yet delivered (prepayment): Debit Cash/Bank/MFS, Credit Customer Advances (2020)
     * - If order is delivered / POS: Debit Cash/Bank/MFS, Credit Courier COD Clearing (1120) or Accounts Receivable (1100)
     */
    public static function postOrderPayment(\App\Models\OrderPayment $payment): ?JournalEntry
    {
        if ($payment->status !== 'completed') {
            return null;
        }

        // Refunds and non-collection rows never post as incoming payment collections
        if (!in_array($payment->type, ['collection', 'partial_payment', 'full_payment', 'advance'], true)) {
            return null;
        }

        // Payments mirrored from CustomerPayment vouchers are posted authoritatively via postCustomerPayment()
        if (str_contains((string) ($payment->notes ?? ''), '[Voucher: CPAY-')) {
            return null;
        }

        $amount = round((float) $payment->amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $order = $payment->order;
        $method = strtolower($payment->payment_method ?? '');

        // Determine Debit Account (Asset: where the money entered)
        $debitCode = '1020'; // Main Bank Account default
        if (in_array($method, ['cash', 'pos_cash'])) {
            $debitCode = '1010'; // Cash on Hand
        } elseif (in_array($method, ['bkash', 'nagad', 'rocket', 'upay', 'mfs'])) {
            $debitCode = '1030'; // Digital Wallets / MFS
        } elseif (in_array($method, ['sslcommerz', 'online', 'card', 'gateway'])) {
            $debitCode = '1140'; // Payment Gateway Receivables
        }

        // Determine Credit Account (Liability/Clearing: match what Order Sale JE actually debited)
        $isDelivered = $order && $order->order_status === 'delivered';
        $isPos = $order && $order->order_source === 'pos';
        $saleDebitCode = $order ? self::resolveOrderSaleDebitAccount($order) : null;

        if ($saleDebitCode !== null && in_array($saleDebitCode, ['2020', '1120', '1100'], true)) {
            $creditCode = $saleDebitCode;
        } elseif (!$isDelivered && !$isPos) {
            // Unearned customer advance prior to fulfillment
            $creditCode = '2020'; // Customer Advances & Store Credit
        } elseif ($order && $order->payment_status === 'paid') {
            // Order marked paid prior to/concurrent with delivery Sale JE (Sale JE debits 2020 when $isPaid)
            $creditCode = '2020';
        } else {
            // Delivered unpaid order: clear Courier COD clearing or Accounts Receivable
            $creditCode = ($method === 'cash_on_delivery' || $payment->provider === 'courier') ? '1120' : '1100';
        }

        $lines = [
            [
                'account_code' => $debitCode,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Payment collection for Order #{$order?->order_number} via {$payment->payment_method}",
            ],
            [
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Payment offset on Order #{$order?->order_number}",
            ],
        ];

        $header = [
            'entry_date' => $payment->collected_at ?: $payment->created_at ?: now(),
            'reference_type' => 'OrderPayment',
            'reference_id' => $payment->id,
            'reference_number' => $payment->payment_number,
            'narration' => "Payment collection recorded: {$payment->payment_number} (৳{$amount}) for Order #{$order?->order_number}",
            'idempotency_key' => "OPAY-{$payment->id}",
            'source_module' => 'ORDER_PAYMENT',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post Customer Payment (A/R Collection).
     * Debit Cash/Bank, Credit Accounts Receivable (1100).
     */
    public static function postCustomerPayment(CustomerPayment $payment): JournalEntry
    {
        $existing = JournalEntry::where('reference_type', 'CustomerPayment')
            ->where('reference_id', $payment->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $amount = round((float) $payment->amount, 2);
        $bankAccount = $payment->bankAccount;

        $debitCoaId = $bankAccount?->chart_of_account_id;
        $debitCode = null;
        if (!$debitCoaId) {
            $method = strtolower($payment->payment_method ?? '');
            $debitCode = in_array($method, ['cash']) ? '1010' : (in_array($method, ['bkash', 'nagad', 'mfs']) ? '1030' : '1020');
        }

        $creditCode = '1100';
        $order = $payment->order;
        if ($order) {
            $saleDebitCode = self::resolveOrderSaleDebitAccount($order);
            if ($saleDebitCode !== null && in_array($saleDebitCode, ['2020', '1120', '1100'], true)) {
                $creditCode = $saleDebitCode;
            } elseif ($order->order_status !== 'delivered' && $order->order_source !== 'pos') {
                $creditCode = '2020';
            } elseif ($order->payment_status === 'paid') {
                $creditCode = '2020';
            }
        }

        $lines = [
            [
                'chart_of_account_id' => $debitCoaId,
                'account_code' => $debitCode,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Customer payment received for Order #{$payment->order?->order_number}",
            ],
            [
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => $creditCode === '2020'
                    ? "Customer advance received for Order #{$payment->order?->order_number}"
                    : "Clear receivable/clearing for Order #{$payment->order?->order_number}",
            ],
        ];

        $header = [
            'entry_date' => $payment->payment_date ?: now(),
            'reference_type' => 'CustomerPayment',
            'reference_id' => $payment->id,
            'reference_number' => $payment->payment_number,
            'narration' => "Customer payment received: {$payment->payment_number} for Order #{$payment->order?->order_number}",
            'idempotency_key' => "CPAY-{$payment->id}",
            'source_module' => 'CUSTOMER_PAYMENT',
            'created_by_user_id' => $payment->created_by_user_id,
            'status' => 'posted',
        ];

        $entry = self::postJournalEntry($header, $lines);

        // Synchronize order and invoice payment status using authoritative normalized ledger
        $order = $payment->order;
        if ($order) {
            $order->recalculatePaymentStatus();
        }

        return $entry;
    }

    /**
     * Post Supplier Payment (A/P Settlement or 1150 Supplier Advance).
     * - bill_settlement: Debit Accounts Payable (2010), Credit Cash/Bank.
     * - advance: Debit Supplier Advances / Prepayments (1150), Credit Cash/Bank.
     */
    public static function postSupplierPayment(SupplierPayment $payment): JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', "SPAY-{$payment->id}")
            ->orWhere(function ($q) use ($payment) {
                $q->where('reference_type', 'SupplierPayment')->where('reference_id', $payment->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $payment->loadMissing(['vendor', 'bankAccount']);

        $amount = round((float) $payment->amount, 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException("SupplierPayment {$payment->payment_number} amount must be greater than zero.");
        }

        $bankAccount = $payment->bankAccount;
        $creditCoaId = $bankAccount?->chart_of_account_id;
        $creditCode = null;
        if (!$creditCoaId) {
            $method = strtolower($payment->payment_method ?? '');
            $creditCode = in_array($method, ['cash', 'pos_cash'], true)
                ? '1010'
                : (in_array($method, ['bkash', 'nagad', 'rocket', 'upay', 'mfs'], true) ? '1030' : '1020');
        }

        $isAdvance = $payment->payment_type === 'advance';
        $debitCode = $isAdvance ? '1150' : '2010';
        $vendorName = $payment->vendor?->company_name ?: $payment->vendor?->name ?: "Vendor #{$payment->vendor_id}";

        $lines = [
            [
                'account_code' => $debitCode,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => $isAdvance
                    ? "Supplier advance prepayment {$payment->payment_number} to {$vendorName}"
                    : "Settle accounts payable to {$vendorName} ({$payment->payment_number})",
            ],
            [
                'chart_of_account_id' => $creditCoaId,
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => $isAdvance
                    ? "Advance disbursement {$payment->payment_number} to {$vendorName}"
                    : "Payment voucher {$payment->payment_number} to {$vendorName}",
            ],
        ];

        $header = [
            'entry_date' => $payment->payment_date ?: now(),
            'reference_type' => 'SupplierPayment',
            'reference_id' => $payment->id,
            'reference_number' => $payment->payment_number,
            'narration' => $isAdvance
                ? "Supplier advance {$payment->payment_number} paid to {$vendorName}"
                : "Supplier payment voucher {$payment->payment_number} to {$vendorName}",
            'idempotency_key' => "SPAY-{$payment->id}",
            'source_module' => $isAdvance ? 'SUPPLIER_ADVANCE' : 'SUPPLIER_PAYMENT',
            'created_by_user_id' => $payment->created_by_user_id,
            'posted_by_user_id' => $payment->posted_by_user_id ?: $payment->created_by_user_id,
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post Advance Application to Supplier Invoice.
     * Debit Accounts Payable (2010), Credit Supplier Advances / Prepayments (1150).
     */
    public static function postSupplierPaymentAllocation(SupplierPaymentAllocation $allocation): JournalEntry
    {
        if ($allocation->allocation_type !== 'advance_settlement') {
            throw new InvalidArgumentException("Only advance_settlement allocations generate standalone settlement journal entries.");
        }

        $existing = JournalEntry::where('idempotency_key', "SPALLOC-{$allocation->id}")
            ->orWhere(function ($q) use ($allocation) {
                $q->where('reference_type', 'SupplierPaymentAllocation')->where('reference_id', $allocation->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $allocation->loadMissing(['payment', 'supplierInvoice', 'vendor']);

        $amount = round((float) $allocation->amount, 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException("Allocation {$allocation->allocation_number} amount must be greater than zero.");
        }

        $vendorName = $allocation->vendor?->company_name ?: $allocation->vendor?->name ?: "Vendor #{$allocation->vendor_id}";
        $advRef = $allocation->payment?->payment_number ?: "#{$allocation->supplier_payment_id}";
        $billRef = $allocation->supplierInvoice?->invoice_number ?: "#{$allocation->supplier_invoice_id}";

        $lines = [
            [
                'account_code' => '2010',
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Apply advance {$advRef} to bill {$billRef} ({$vendorName})",
            ],
            [
                'account_code' => '1150',
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Clear supplier advance {$advRef} against {$billRef}",
            ],
        ];

        $header = [
            'entry_date' => $allocation->allocation_date ?: now(),
            'reference_type' => 'SupplierPaymentAllocation',
            'reference_id' => $allocation->id,
            'reference_number' => $allocation->allocation_number,
            'narration' => "Apply supplier advance {$advRef} (৳{$amount}) to {$billRef} for {$vendorName}",
            'idempotency_key' => "SPALLOC-{$allocation->id}",
            'source_module' => 'SUPPLIER_ADVANCE_APPLICATION',
            'created_by_user_id' => $allocation->created_by_user_id,
            'posted_by_user_id' => $allocation->created_by_user_id,
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post Purchase Return (PRET):
     * - Credits 1200 Merchandise Inventory at exact FIFO layer cost removed.
     * - Debits 2015 GRNI (pre-bill) OR 2010 AP (unpaid bill) OR 1155 Vendor Receivables (paid/excess return).
     * - Posts any FIFO fallback/price delta to 5040 Purchase Price & Procurement Variance.
     */
    public static function postPurchaseReturn(PurchaseReturn $return): JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', "PRET-{$return->id}")
            ->orWhere(function ($q) use ($return) {
                $q->where('reference_type', 'PurchaseReturn')->where('reference_id', $return->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $return->loadMissing(['vendor', 'supplierInvoice', 'goodsReceipt']);

        $invCost = round((float) $return->total_inventory_cost, 2);
        $vendorCredit = round((float) $return->total_vendor_credit, 2);
        if ($invCost <= 0 || $vendorCredit <= 0) {
            throw new InvalidArgumentException("PurchaseReturn {$return->return_number} costs must be greater than zero.");
        }

        $vendorName = $return->vendor?->company_name ?: $return->vendor?->name ?: "Vendor #{$return->vendor_id}";
        $lines = [];

        if ($return->settlement_target === 'grni_reduction') {
            $lines[] = [
                'account_code' => '2015',
                'debit' => $vendorCredit,
                'credit' => 0.00,
                'memo' => "Clear unbilled GRNI on return {$return->return_number} ({$return->goodsReceipt?->receipt_number})",
            ];
        } else {
            $apAmt = round((float) $return->credited_ap_amount, 2);
            $claimAmt = round((float) $return->unsettled_claim_amount, 2);

            if ($apAmt > 0) {
                $lines[] = [
                    'account_code' => '2010',
                    'debit' => $apAmt,
                    'credit' => 0.00,
                    'memo' => "Reduce AP on {$return->supplierInvoice?->invoice_number} via return {$return->return_number}",
                ];
            }
            if ($claimAmt > 0) {
                $lines[] = [
                    'account_code' => '1155',
                    'debit' => $claimAmt,
                    'credit' => 0.00,
                    'memo' => "Vendor receivable claim raised on return {$return->return_number} ({$vendorName})",
                ];
            }
        }

        $variance = round($invCost - $vendorCredit, 2);
        if ($variance > 0) {
            $lines[] = [
                'account_code' => '5040',
                'debit' => $variance,
                'credit' => 0.00,
                'memo' => "Return FIFO cost variance on {$return->return_number}",
            ];
        } elseif ($variance < 0) {
            $lines[] = [
                'account_code' => '5040',
                'debit' => 0.00,
                'credit' => abs($variance),
                'memo' => "Favorable return credit variance on {$return->return_number}",
            ];
        }

        $lines[] = [
            'account_code' => '1200',
            'debit' => 0.00,
            'credit' => $invCost,
            'memo' => "Dispatch returned inventory ({$return->return_number}) to {$vendorName}",
        ];

        $header = [
            'entry_date' => $return->return_date ?: now(),
            'reference_type' => 'PurchaseReturn',
            'reference_id' => $return->id,
            'reference_number' => $return->return_number,
            'narration' => "Purchase Return {$return->return_number} ({$return->reason_category}) to {$vendorName}",
            'idempotency_key' => "PRET-{$return->id}",
            'source_module' => 'PURCHASE_RETURN',
            'created_by_user_id' => $return->created_by_user_id,
            'posted_by_user_id' => $return->dispatched_by_user_id ?: $return->created_by_user_id,
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post Supplier Adjustment (SADJ):
     * - debit_note: Dr 2010 AP and/or 1155 Claim / Cr Variance or Expense (5040/5030/5045)
     * - credit_note: Dr Variance or Freight (5045/5040/Expense) / Cr 2010 AP
     * - refund_receipt: Dr Bank/Cash / Cr 1150 Advance (advance_refund) or 1155 Claim
     * - claim_offset: Dr 2010 AP / Cr 1155 Claim
     */
    public static function postSupplierAdjustment(SupplierAdjustment $adj): JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', "SADJ-{$adj->id}")
            ->orWhere(function ($q) use ($adj) {
                $q->where('reference_type', 'SupplierAdjustment')->where('reference_id', $adj->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $adj->loadMissing(['vendor', 'bankAccount', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment']);

        $amount = round((float) $adj->amount, 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException("SupplierAdjustment {$adj->adjustment_number} amount must be greater than zero.");
        }

        $vendorName = $adj->vendor?->company_name ?: $adj->vendor?->name ?: "Vendor #{$adj->vendor_id}";
        $lines = [];

        if ($adj->adjustment_type === 'debit_note') {
            $apAmt = round((float) $adj->credited_ap_amount, 2);
            $claimAmt = round((float) $adj->unsettled_claim_amount, 2);
            $creditCode = $adj->settlement_account_code ?: '5040';

            if ($apAmt > 0) {
                $lines[] = [
                    'account_code' => '2010',
                    'debit' => $apAmt,
                    'credit' => 0.00,
                    'memo' => "Debit note {$adj->adjustment_number} reducing AP on {$adj->supplierInvoice?->invoice_number}",
                ];
            }
            if ($claimAmt > 0) {
                $lines[] = [
                    'account_code' => '1155',
                    'debit' => $claimAmt,
                    'credit' => 0.00,
                    'memo' => "Debit note {$adj->adjustment_number} receivable claim from {$vendorName}",
                ];
            }
            $lines[] = [
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Supplier {$adj->category} credit ({$adj->adjustment_number}): {$adj->reason}",
            ];
        } elseif ($adj->adjustment_type === 'credit_note') {
            $debitCode = $adj->settlement_account_code
                ?: ($adj->category === 'freight_surcharge' ? '5045' : '5040');

            $lines[] = [
                'account_code' => $debitCode,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Supplier surcharge/correction ({$adj->adjustment_number}): {$adj->reason}",
            ];
            $lines[] = [
                'account_code' => '2010',
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Increase AP on {$adj->supplierInvoice?->invoice_number} via {$adj->adjustment_number}",
            ];
        } elseif ($adj->adjustment_type === 'refund_receipt') {
            $bankCoaId = $adj->bankAccount?->chart_of_account_id;
            $debitCode = null;
            if (!$bankCoaId) {
                $method = strtolower($adj->payment_method ?? '');
                $debitCode = in_array($method, ['cash', 'pos_cash'], true)
                    ? '1010'
                    : (in_array($method, ['bkash', 'nagad', 'rocket', 'upay', 'mfs'], true) ? '1030' : '1020');
            }

            $creditCode = $adj->category === 'advance_refund' ? '1150' : '1155';
            $creditMemo = $adj->category === 'advance_refund'
                ? "Refund of unused advance {$adj->relatedSupplierPayment?->payment_number}"
                : "Cash refund clearing vendor debit claim ({$adj->adjustment_number})";

            $lines[] = [
                'chart_of_account_id' => $bankCoaId,
                'account_code' => $debitCode,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Vendor refund received ({$adj->adjustment_number}) from {$vendorName}",
            ];
            $lines[] = [
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => $creditMemo,
            ];
        } else {
            // claim_offset: apply open 1155 claim against an unpaid SupplierInvoice
            $lines[] = [
                'account_code' => '2010',
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Offset vendor debit claim against {$adj->supplierInvoice?->invoice_number} ({$adj->adjustment_number})",
            ];
            $lines[] = [
                'account_code' => '1155',
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Settle vendor claim via {$adj->adjustment_number} on {$adj->supplierInvoice?->invoice_number}",
            ];
        }

        $header = [
            'entry_date' => $adj->adjustment_date ?: now(),
            'reference_type' => 'SupplierAdjustment',
            'reference_id' => $adj->id,
            'reference_number' => $adj->adjustment_number,
            'narration' => "Supplier Adjustment {$adj->adjustment_number} ({$adj->adjustment_type}/{$adj->category}) for {$vendorName}",
            'idempotency_key' => "SADJ-{$adj->id}",
            'source_module' => 'SUPPLIER_ADJUSTMENT',
            'created_by_user_id' => $adj->created_by_user_id,
            'posted_by_user_id' => $adj->posted_by_user_id ?: $adj->created_by_user_id,
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post internal bank/cash fund transfer.
     * Debit destination account, Credit source account.
     */
    public static function postFundTransfer(
        BankAccount $fromAccount,
        BankAccount $toAccount,
        float $amount,
        string $referenceNumber = '',
        string $notes = '',
        ?User $actor = null,
        ?string $idempotencyKey = null
    ): JournalEntry {
        if ($fromAccount->id === $toAccount->id) {
            throw new InvalidArgumentException("Source and destination accounts must be different.");
        }

        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException("Transfer amount must be greater than zero.");
        }

        $lines = [
            [
                'chart_of_account_id' => $toAccount->chart_of_account_id,
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Fund transfer from {$fromAccount->account_name} to {$toAccount->account_name}",
            ],
            [
                'chart_of_account_id' => $fromAccount->chart_of_account_id,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Fund transfer to {$toAccount->account_name}",
            ],
        ];

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'Transfer',
            'reference_number' => $referenceNumber ?: ('TRF-' . time()),
            'narration' => "Internal transfer: {$amount} from [{$fromAccount->account_name}] to [{$toAccount->account_name}]. {$notes}",
            'idempotency_key' => $idempotencyKey,
            'source_module' => 'BANK_TRANSFER',
            'created_by_user_id' => $actor?->id,
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post courier booking expense entry (Account 6040: Courier & Logistics Expense)
     */
    public static function postCourierBooking(\App\Models\Shipment $shipment): ?JournalEntry
    {
        $fee = round((float) $shipment->courier_charge, 2);
        if ($fee <= 0) {
            return null;
        }

        // Prevent duplicate entry
        $existing = JournalEntry::where('idempotency_key', "SHIP-{$shipment->id}")
            ->orWhere(function ($q) use ($shipment) {
                $q->where('reference_type', 'Shipment')->where('reference_id', $shipment->id);
            })
            ->first();

        if ($existing) {
            return $existing;
        }

        $lines = [
            [
                'account_code' => '6040', // Courier & Logistics Expense
                'debit' => $fee,
                'credit' => 0.00,
                'memo' => "{$shipment->provider} delivery fee for Consignment #{$shipment->consignment_id}",
            ],
            [
                'account_code' => '2040', // Accrued Operational Liabilities (payable to courier)
                'debit' => 0.00,
                'credit' => $fee,
                'memo' => "Accrued payable to {$shipment->provider}",
            ],
        ];

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'Shipment',
            'reference_id' => $shipment->id,
            'reference_number' => 'SHP-' . $shipment->id,
            'narration' => "Logistics expense for Order #{$shipment->order?->order_number} via {$shipment->provider} (CID: {$shipment->consignment_id})",
            'idempotency_key' => "SHIP-{$shipment->id}",
            'source_module' => 'COURIER_BOOKING',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post courier remittance settlement (Bank deposit minus courier deductions).
     * Records OrderPayment without firing OrderPaymentObserver so this entry remains single-posted.
     */
    public static function postCourierRemittance(
        \App\Models\Shipment $shipment,
        float $netRemitted,
        float $courierFeeDeducted = 0.00
    ): ?JournalEntry {
        $existing = JournalEntry::where('idempotency_key', "CRMT-{$shipment->id}")
            ->orWhere(function ($q) use ($shipment) {
                $q->where('reference_type', 'CourierRemittance')->where('reference_id', $shipment->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $totalCollected = round($netRemitted + $courierFeeDeducted, 2);
        if ($totalCollected <= 0) {
            return null;
        }

        $clearingCode = $shipment->order ? self::resolveOrderClearingAccount($shipment->order) : '1120';

        $lines = [];

        // 1. Debit Main Bank Account for net cash deposited
        if ($netRemitted > 0) {
            $lines[] = [
                'account_code' => '1020', // Main Business Bank Account
                'debit' => round($netRemitted, 2),
                'credit' => 0.00,
                'memo' => "Net remittance from {$shipment->provider} for CID #{$shipment->consignment_id}",
            ];
        }

        // 2. Debit Courier Expense for fees deducted
        if ($courierFeeDeducted > 0) {
            $lines[] = [
                'account_code' => '6040', // Courier & Logistics Expense
                'debit' => round($courierFeeDeducted, 2),
                'credit' => 0.00,
                'memo' => "{$shipment->provider} service fee deducted on settlement",
            ];
        }

        // 3. Credit Courier COD Clearing (1120) or A/R (1100)
        $lines[] = [
            'account_code' => $clearingCode,
            'debit' => 0.00,
            'credit' => $totalCollected,
            'memo' => "COD settlement for Order #{$shipment->order?->order_number}",
        ];

        if ($shipment->order && $shipment->order->paid_amount < $totalCollected) {
            $order = $shipment->order;
            $delta = round($totalCollected - $order->paid_amount, 2);
            if ($delta > 0) {
                \App\Models\OrderPayment::withoutEvents(function () use ($order, $shipment, $delta) {
                    $order->payments()->create([
                        'payment_number' => \App\Models\OrderPayment::generatePaymentNumber(),
                        'payment_method' => 'cash_on_delivery',
                        'provider' => $shipment->provider ?: 'courier',
                        'transaction_id' => (string) ($shipment->consignment_id ?: $shipment->tracking_code),
                        'amount' => $delta,
                        'currency' => 'BDT',
                        'status' => 'completed',
                        'type' => 'collection',
                        'collected_at' => now(),
                        'notes' => "Courier remittance reconciled for consignment #{$shipment->consignment_id}",
                    ]);
                });
                $order->recalculatePaymentStatus();
            }
        }

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'CourierRemittance',
            'reference_id' => $shipment->id,
            'reference_number' => 'RMT-' . $shipment->id,
            'narration' => "Courier remittance reconciled: Order #{$shipment->order?->order_number} via {$shipment->provider}",
            'idempotency_key' => "CRMT-{$shipment->id}",
            'source_module' => 'COURIER_REMITTANCE',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post journal entry for an Order Return / Refund.
     * Debits: Account 4095 (Sales Returns & Refunds)
     * Credits: Cash/Bank/MFS/Store Credit (liability 2020) or Accounts Receivable (1100)
     */
    public static function postOrderReturn(OrderReturn $return, array $options = []): ?JournalEntry
    {
        // Avoid duplicate entry
        $existing = JournalEntry::where('idempotency_key', "ORET-{$return->id}")
            ->orWhere(function ($q) use ($return) {
                $q->where('reference_type', 'OrderReturn')->where('reference_id', $return->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $order = $return->order;
        $return->loadMissing('items.orderItem');
        $refundAmount = round((float) $return->refund_amount, 2);
        $collectedByCourier = round((float) ($return->amount_collected_courier ?? 0), 2);
        $lines = [];

        if ($refundAmount > 0) {
            // Case 1: Cash/credit refund paid to customer (Customer Return of paid order)
            $vatReversal = $order ? self::resolveReversibleVatAmount($order, $refundAmount, [
                'category' => 'return_refund',
                'order_return' => $return,
            ]) : 0.00;
            $contraRevenue = round(max(0.00, $refundAmount - $vatReversal), 2);

            if ($contraRevenue > 0) {
                $lines[] = [
                    'account_code' => '4095', // Sales Returns & Refunds (Contra-revenue)
                    'debit' => $contraRevenue,
                    'credit' => 0.00,
                    'memo' => "Sales return & refund for Return #{$return->return_number} (Order #{$order?->order_number})",
                ];
            }

            if ($vatReversal > 0) {
                $lines[] = [
                    'account_code' => '2030', // Sales Tax / VAT Payable reversal
                    'debit' => $vatReversal,
                    'credit' => 0.00,
                    'memo' => "Proportional VAT/Tax reversal on Return #{$return->return_number} (Order #{$order?->order_number})",
                ];
            }

            $creditAccountCode = $order ? self::resolveOrderClearingAccount($order) : '1120';
            $refundMethod = strtolower($return->refund_method ?? 'none');

            if ($refundMethod === 'store_credit') {
                $creditAccountCode = '2020'; // Customer Advances & Store Credit liability
            } elseif ($refundMethod === 'cash') {
                $creditAccountCode = '1010'; // Cash on Hand
            } elseif (in_array($refundMethod, ['bkash', 'nagad', 'rocket', 'mfs'])) {
                $creditAccountCode = '1030'; // Digital Wallets / MFS
            } elseif (in_array($refundMethod, ['bank', 'bank_transfer', 'card'])) {
                $creditAccountCode = '1020'; // Main Bank Account
            }

            $lines[] = [
                'account_code' => $creditAccountCode,
                'debit' => 0.00,
                'credit' => $refundAmount,
                'memo' => "Refund payout via {$refundMethod} for Return #{$return->return_number}",
            ];
        } else {
            // Case 2: Uncollected COD Return / RTO (Customer paid 0 or only delivery fee)
            // Reverse product revenue, shipping, proportional VAT (if posted on Sale), and clear clearing/receivable balance
            $productSubtotal = round((float) ($return->product_subtotal_snapshot ?: ($order?->subtotal ?? 0)), 2);
            $shippingCharge = round((float) ($return->shipping_charge_snapshot ?: ($order?->shipping_amount ?? 0)), 2);
            $orderTotal = round((float) ($return->order_total_snapshot ?: ($order?->total_amount ?? ($productSubtotal + $shippingCharge))), 2);

            $arToClear = max(0.00, round($orderTotal - $collectedByCourier, 2));
            $vatReversal = ($order && $arToClear > 0) ? self::resolveReversibleVatAmount($order, $arToClear, [
                'category' => 'return_refund',
                'order_return' => $return,
            ]) : 0.00;
            $afterVat = max(0.00, round($arToClear - $vatReversal, 2));

            $shippingChargeReverse = ($collectedByCourier <= 0 && $shippingCharge > 0) ? min($shippingCharge, $afterVat) : 0.00;
            $revenueToReverse = round($afterVat - $shippingChargeReverse, 2);

            if ($revenueToReverse > 0) {
                $lines[] = [
                    'account_code' => '4095', // Sales Returns & Allowances (Contra-revenue)
                    'debit' => $revenueToReverse,
                    'credit' => 0.00,
                    'memo' => "Reversal of unearned product revenue on RTO #{$return->return_number}",
                ];
            }

            if ($shippingChargeReverse > 0) {
                $lines[] = [
                    'account_code' => '4030', // Shipping & Delivery Income
                    'debit' => $shippingChargeReverse,
                    'credit' => 0.00,
                    'memo' => "Reversal of uncollected delivery fee on RTO #{$return->return_number}",
                ];
            }

            if ($vatReversal > 0) {
                $lines[] = [
                    'account_code' => '2030', // Sales Tax / VAT Payable reversal
                    'debit' => $vatReversal,
                    'credit' => 0.00,
                    'memo' => "Reversal of output VAT/Tax on RTO #{$return->return_number}",
                ];
            }

            if ($arToClear > 0) {
                $clearingCode = $order ? self::resolveOrderClearingAccount($order) : '1120';
                $lines[] = [
                    'account_code' => $clearingCode,
                    'debit' => 0.00,
                    'credit' => $arToClear,
                    'memo' => "Clear uncollectible balance for refused parcel on RTO #{$return->return_number}",
                ];
            }
        }

        if (empty($lines)) {
            return null;
        }

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderReturn',
            'reference_id' => $return->id,
            'reference_number' => $return->return_number,
            'narration' => "Return & RTO settlement journal for Return #{$return->return_number} (Order #{$order?->order_number})",
            'idempotency_key' => "ORET-{$return->id}",
            'source_module' => 'ORDER_RETURN',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post reversing journal entry for an Order Cancellation / Void.
     * Atomically nets against any prior active OrderReturn / OrderReturnQC / OrderRefund JEs
     * so partial-return revenue, tax, clearing, and COGS amounts are never double-reversed.
     */
    public static function postOrderCancellation(Order $order): ?JournalEntry
    {
        return DB::transaction(function () use ($order) {
            Order::where('id', $order->id)->lockForUpdate()->first();

            $existing = JournalEntry::where('idempotency_key', "OCANC-{$order->id}")
                ->orWhere(function ($q) use ($order) {
                    $q->where('reference_type', 'OrderCancellation')->where('reference_id', $order->id);
                })
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing->load('lines.account');
            }

            $originalSale = JournalEntry::with('lines.account')
                ->where('reference_type', 'Order')
                ->where('reference_id', $order->id)
                ->where('is_reversed', false)
                ->lockForUpdate()
                ->first();

            if (!$originalSale) {
                $actorId = auth()->check() ? auth()->id() : null;
                $activePreDeliveryAdjustments = \App\Models\RefundAdjustment::where('order_id', $order->id)
                    ->where('status', 'issued')
                    ->with(['journalEntry.lines.account', 'orderPayment'])
                    ->lockForUpdate()
                    ->get();

                $lastReversalJe = null;
                $reclassByAccount = [];
                $receivableCreditReduced = 0.00;

                foreach ($activePreDeliveryAdjustments as $adj) {
                    $adjJe = $adj->journalEntry;
                    if (!$adjJe || $adjJe->is_reversed || $adjJe->status !== 'posted') {
                        continue;
                    }

                    if ($adj->settlement_channel === 'receivable_credit') {
                        $revReason = "Order #{$order->order_number} cancelled prior to delivery";
                        $revJe = self::reverseJournalEntry($adjJe, $revReason, $actorId);
                        $adj->update([
                            'status' => 'reversed',
                            'reversal_journal_entry_id' => $revJe->id,
                            'reversed_by_user_id' => $actorId,
                            'reversed_at' => now(),
                            'reversal_reason' => $revReason,
                        ]);
                        $receivableCreditReduced = round($receivableCreditReduced + (float) $adj->adjustment_amount, 2);
                        $lastReversalJe = $revJe;
                    } else {
                        // Monetary or store_credit pre-delivery adjustments represent actual payouts or wallet credits
                        // that must stay valid; reclassify their pre-delivery 4095/4030/2030 debits against Customer Advances (2020).
                        foreach ($adjJe->lines as $adjLine) {
                            $code = $adjLine->account?->account_code;
                            $deb = round((float) $adjLine->debit, 2);
                            if ($deb > 0 && in_array($code, ['4095', '4030', '2030'], true)) {
                                $reclassByAccount[$code] = round(($reclassByAccount[$code] ?? 0.00) + $deb, 2);
                            }
                        }
                    }
                }

                if ($receivableCreditReduced > 0) {
                    $freshOrder = Order::where('id', $order->id)->lockForUpdate()->first();
                    if ($freshOrder) {
                        $newNonCash = max(0.00, round((float) ($freshOrder->non_cash_credited_amount ?? 0.00) - $receivableCreditReduced, 2));
                        $freshOrder->update(['non_cash_credited_amount' => $newNonCash]);
                        $freshOrder->recalculatePaymentStatus();
                        app(\App\Services\SalesInvoiceService::class)->syncPaymentStatusSnapshot($freshOrder);
                    }
                }

                $totalReclass = round(array_sum($reclassByAccount), 2);
                if ($totalReclass <= 0) {
                    return $lastReversalJe?->load('lines.account');
                }

                $reclassLines = [
                    [
                        'account_code' => '2020',
                        'debit' => $totalReclass,
                        'credit' => 0.00,
                        'memo' => "Reclassify pre-delivery refund adjustment(s) against Customer Advances on cancellation of Order #{$order->order_number}",
                    ],
                ];
                foreach ($reclassByAccount as $code => $amt) {
                    if ($amt > 0) {
                        $reclassLines[] = [
                            'account_code' => $code,
                            'debit' => 0.00,
                            'credit' => $amt,
                            'memo' => "Close pre-delivery contra/tax adjustment on cancellation of Order #{$order->order_number}",
                        ];
                    }
                }

                return self::postJournalEntry([
                    'entry_date' => now()->toDateString(),
                    'reference_type' => 'OrderCancellation',
                    'reference_id' => $order->id,
                    'reference_number' => 'REV-' . $order->order_number,
                    'narration' => "Pre-delivery adjustment settlement on cancellation of Order #{$order->order_number}",
                    'idempotency_key' => "OCANC-{$order->id}",
                    'source_module' => 'ORDER_CANCELLATION',
                    'created_by_user_id' => $actorId,
                    'status' => 'posted',
                ], $reclassLines);
            }

            // Collect prior active return/refund/QC/adjustment entries so cancellation only reverses the remaining un-reversed portion
            $returnIds = OrderReturn::where('order_id', $order->id)->pluck('id')->all();
            $adjustmentIds = \App\Models\RefundAdjustment::where('order_id', $order->id)
                ->where('status', 'issued')
                ->pluck('id')
                ->all();
            $linkedAdjJeIds = \App\Models\RefundAdjustment::where('order_id', $order->id)
                ->where('status', 'issued')
                ->whereNotNull('journal_entry_id')
                ->pluck('journal_entry_id')
                ->all();
            $priorAdjustments = JournalEntry::with('lines.account')
                ->where('status', 'posted')
                ->where('is_reversed', false)
                ->where(function ($q) use ($order, $returnIds, $adjustmentIds, $linkedAdjJeIds) {
                    $q->where(function ($sub) use ($order, $returnIds) {
                        $sub->where('reference_type', 'OrderRefund')
                            ->whereIn('reference_id', !empty($returnIds) ? array_merge([$order->id], $returnIds) : [$order->id]);
                    });
                    if (!empty($returnIds)) {
                        $q->orWhere(function ($sub) use ($returnIds) {
                            $sub->whereIn('reference_type', ['OrderReturn', 'OrderReturnQC'])
                                ->whereIn('reference_id', $returnIds);
                        });
                    }
                    if (!empty($adjustmentIds)) {
                        $q->orWhere(function ($sub) use ($adjustmentIds) {
                            $sub->where('reference_type', 'RefundAdjustment')
                                ->whereIn('reference_id', $adjustmentIds);
                        });
                    }
                    if (!empty($linkedAdjJeIds)) {
                        $q->orWhereIn('id', $linkedAdjJeIds);
                    }
                })
                ->lockForUpdate()
                ->get();

            $lines = [];

            if ($priorAdjustments->isEmpty()) {
                foreach ($originalSale->lines as $line) {
                    $debit = round((float) $line->credit, 2);
                    $credit = round((float) $line->debit, 2);
                    if ($debit <= 0 && $credit <= 0) {
                        continue;
                    }

                    $lines[] = [
                        'account_code' => $line->account?->account_code,
                        'chart_of_account_id' => $line->chart_of_account_id,
                        'debit' => $debit,
                        'credit' => $credit,
                        'memo' => "Reversal: " . $line->memo,
                    ];
                }
            } else {
                // Tally amounts already reversed by prior returns/refunds/QC adjustments
                $alreadyRevContra = 0.00;
                $alreadyRevShipping = 0.00;
                $alreadyRevVat = 0.00;
                $alreadyRelievedCogs = 0.00;

                foreach ($priorAdjustments as $adj) {
                    foreach ($adj->lines as $adjLine) {
                        $code = $adjLine->account?->account_code;
                        if ($code === '4095' && (float) $adjLine->debit > 0) {
                            $alreadyRevContra = round($alreadyRevContra + (float) $adjLine->debit, 2);
                        } elseif ($code === '4030' && (float) $adjLine->debit > 0) {
                            $alreadyRevShipping = round($alreadyRevShipping + (float) $adjLine->debit, 2);
                        } elseif ($code === '2030' && (float) $adjLine->debit > 0) {
                            $alreadyRevVat = round($alreadyRevVat + (float) $adjLine->debit, 2);
                        } elseif (in_array($code, ['5010', '5020'], true) && (float) $adjLine->credit > 0) {
                            $alreadyRelievedCogs = round($alreadyRelievedCogs + (float) $adjLine->credit, 2);
                        }
                    }
                }

                // Compute un-reversed commercial credits from Sale JE (Revenue 4010/4020, Operating Surcharges 4035, Legacy Extra 4040, Shipping 4030, Tax 2030)
                $origRevCredits = 0.00;
                $origHandlingCredits = 0.00;
                $origExtraCredits = 0.00;
                $origShipCredits = 0.00;
                $origVatCredits = 0.00;
                $origDiscountDebits = 0.00;
                $origCogsDebits = 0.00;
                $revAccountCode = '4010';
                $cogsAccountCode = '5010';
                $settlementDebits = [];

                foreach ($originalSale->lines as $line) {
                    $code = $line->account?->account_code;
                    $deb = round((float) $line->debit, 2);
                    $cred = round((float) $line->credit, 2);

                    if (in_array($code, ['4010', '4020'], true) && $cred > 0) {
                        $origRevCredits = round($origRevCredits + $cred, 2);
                        $revAccountCode = $code;
                    } elseif ($code === '4035' && $cred > 0) {
                        $origHandlingCredits = round($origHandlingCredits + $cred, 2);
                    } elseif ($code === '4040' && $cred > 0) {
                        $origExtraCredits = round($origExtraCredits + $cred, 2);
                    } elseif ($code === '4030' && $cred > 0) {
                        $origShipCredits = round($origShipCredits + $cred, 2);
                    } elseif ($code === '2030' && $cred > 0) {
                        $origVatCredits = round($origVatCredits + $cred, 2);
                    } elseif ($code === '4090' && $deb > 0) {
                        $origDiscountDebits = round($origDiscountDebits + $deb, 2);
                    } elseif (in_array($code, ['5010', '5020'], true) && $deb > 0) {
                        $origCogsDebits = round($origCogsDebits + $deb, 2);
                        $cogsAccountCode = $code;
                    } elseif ($deb > 0 && in_array($code, ['1010', '1020', '1030', '1100', '1120', '2020'], true)) {
                        $settlementDebits[] = ['code' => $code, 'chart_of_account_id' => $line->chart_of_account_id, 'amount' => $deb];
                    }
                }

                // Subtract prior return/refund contra-revenue (4095) against revenue (net of discount), then 4035, then 4030, then legacy 4040
                $netRevCap = max(0.00, round($origRevCredits - $origDiscountDebits, 2));
                $contraUsed = min($alreadyRevContra, $netRevCap);
                $remRev = max(0.00, round($origRevCredits - $contraUsed, 2));
                $overflowAfterRev = max(0.00, round($alreadyRevContra - $contraUsed, 2));

                $handlingUsed = min($overflowAfterRev, $origHandlingCredits);
                $remHandling = max(0.00, round($origHandlingCredits - $handlingUsed, 2));
                $overflowAfterHandling = max(0.00, round($overflowAfterRev - $handlingUsed, 2));

                $shipCap = max(0.00, round($origShipCredits - $alreadyRevShipping, 2));
                $shipContraUsed = min($overflowAfterHandling, $shipCap);
                $remShip = max(0.00, round($shipCap - $shipContraUsed, 2));
                $overflowAfterShip = max(0.00, round($overflowAfterHandling - $shipContraUsed, 2));

                $remExtra = max(0.00, round($origExtraCredits - $overflowAfterShip, 2));
                $remVat = max(0.00, round($origVatCredits - $alreadyRevVat, 2));

                // Scale discount reversal proportionally if any revenue remains, else zero if fully returned
                $origGrossCommercial = round($origRevCredits + $origHandlingCredits + $origExtraCredits + $origShipCredits + $origVatCredits, 2);
                $remGrossCommercial = round($remRev + $remHandling + $remExtra + $remShip + $remVat, 2);
                $remDiscount = ($origGrossCommercial > 0 && $remGrossCommercial > 0 && $origDiscountDebits > 0)
                    ? min($origDiscountDebits, round($origDiscountDebits * ($remGrossCommercial / $origGrossCommercial), 2))
                    : 0.00;

                $netSettlementCreditNeeded = max(0.00, round($remGrossCommercial - $remDiscount, 2));

                if ($remRev > 0) {
                    $lines[] = ['account_code' => $revAccountCode, 'debit' => $remRev, 'credit' => 0.00, 'memo' => "Net revenue reversal on cancellation of Order #{$order->order_number}"];
                }
                if ($remHandling > 0) {
                    $lines[] = ['account_code' => '4035', 'debit' => $remHandling, 'credit' => 0.00, 'memo' => "Additional handling/surcharge reversal on cancellation of Order #{$order->order_number}"];
                }
                if ($remExtra > 0) {
                    $lines[] = ['account_code' => '4040', 'debit' => $remExtra, 'credit' => 0.00, 'memo' => "Additional charges reversal on cancellation of Order #{$order->order_number}"];
                }
                if ($remShip > 0) {
                    $lines[] = ['account_code' => '4030', 'debit' => $remShip, 'credit' => 0.00, 'memo' => "Net shipping reversal on cancellation of Order #{$order->order_number}"];
                }
                if ($remVat > 0) {
                    $lines[] = ['account_code' => '2030', 'debit' => $remVat, 'credit' => 0.00, 'memo' => "Net tax reversal on cancellation of Order #{$order->order_number}"];
                }
                if ($remDiscount > 0) {
                    $lines[] = ['account_code' => '4090', 'debit' => 0.00, 'credit' => $remDiscount, 'memo' => "Net discount reversal on cancellation of Order #{$order->order_number}"];
                }

                // Allocate net settlement credit across the original Sale JE settlement lines (1120/1100/2020/Cash)
                $remainingToCredit = $netSettlementCreditNeeded;
                foreach ($settlementDebits as $sLine) {
                    if ($remainingToCredit <= 0) {
                        break;
                    }
                    $take = min($remainingToCredit, $sLine['amount']);
                    if ($take > 0) {
                        $lines[] = [
                            'account_code' => $sLine['code'],
                            'chart_of_account_id' => $sLine['chart_of_account_id'],
                            'debit' => 0.00,
                            'credit' => $take,
                            'memo' => "Net clearing/advance reversal on cancellation of Order #{$order->order_number}",
                        ];
                        $remainingToCredit = round($remainingToCredit - $take, 2);
                    }
                }
                if ($remainingToCredit > 0) {
                    $lines[] = [
                        'account_code' => self::resolveOrderClearingAccount($order),
                        'debit' => 0.00,
                        'credit' => $remainingToCredit,
                        'memo' => "Residual clearing reversal on cancellation of Order #{$order->order_number}",
                    ];
                }

                // Reconcile net un-relieved COGS
                $remCogs = max(0.00, round($origCogsDebits - $alreadyRelievedCogs, 2));
                if ($remCogs > 0) {
                    $lines[] = ['account_code' => '1200', 'debit' => $remCogs, 'credit' => 0.00, 'memo' => "Net inventory cost recovery on cancellation of Order #{$order->order_number}"];
                    $lines[] = ['account_code' => $cogsAccountCode, 'debit' => 0.00, 'credit' => $remCogs, 'memo' => "Net COGS reversal on cancellation of Order #{$order->order_number}"];
                }
            }

            if (empty($lines)) {
                // Already 100% reversed by prior return/refund entries
                $originalSale->update(['is_reversed' => true]);
                return null;
            }

            $header = [
                'entry_date' => now()->toDateString(),
                'reference_type' => 'OrderCancellation',
                'reference_id' => $order->id,
                'reference_number' => 'REV-' . $order->order_number,
                'narration' => "Complete cancellation and reversing entry for Order #{$order->order_number}",
                'idempotency_key' => "OCANC-{$order->id}",
                'source_module' => 'ORDER_CANCELLATION',
                'status' => 'posted',
            ];

            $cancelEntry = self::postJournalEntry($header, $lines);

            $originalSale->update([
                'is_reversed' => true,
                'reversal_entry_id' => $cancelEntry->id,
            ]);

            $cancelEntry->update([
                'reversal_entry_id' => $originalSale->id,
            ]);

            return $cancelEntry;
        });
    }

    /**
     * Post inventory cost reversal / write-off upon QC completion.
     * If restocked sellable: Debit 1200 (Merchandise Inventory), Credit 5010 (COGS - Online)
     * If damaged/loss: Debit 5030 (Inventory Shrinkage & Loss), Credit 5010 (COGS - Online)
     */
    public static function postInventoryReturnQc(OrderReturn $return, float $restockedCost, float $lossCost = 0.00): ?JournalEntry
    {
        $restockedCost = round($restockedCost, 2);
        $lossCost = round($lossCost, 2);

        if ($restockedCost <= 0 && $lossCost <= 0) {
            return null;
        }

        // Avoid duplicate entry
        $existing = JournalEntry::where('idempotency_key', "ORET-QC-{$return->id}")
            ->orWhere(function ($q) use ($return) {
                $q->where('reference_type', 'OrderReturnQC')->where('reference_id', $return->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $lines = [];

        // Restocked Sellable Goods: Put back into Merchandise Inventory and relieve COGS
        if ($restockedCost > 0) {
            $lines[] = [
                'account_code' => '1200', // Merchandise Inventory
                'debit' => $restockedCost,
                'credit' => 0.00,
                'memo' => "Restock returned sellable goods for Return #{$return->return_number}",
            ];
            $lines[] = [
                'account_code' => '5010', // COGS - Online
                'debit' => 0.00,
                'credit' => $restockedCost,
                'memo' => "COGS relief for restocked items from Return #{$return->return_number}",
            ];
        }

        // Damaged / Write-off Goods: Reclassify from COGS to Shrinkage/Damage Loss
        if ($lossCost > 0) {
            $lines[] = [
                'account_code' => '5030', // Inventory Shrinkage & Loss
                'debit' => $lossCost,
                'credit' => 0.00,
                'memo' => "Transit damage / write-off loss on Return #{$return->return_number}",
            ];
            $lines[] = [
                'account_code' => '5010', // COGS - Online
                'debit' => 0.00,
                'credit' => $lossCost,
                'memo' => "Reclassify transit loss out of ordinary COGS for Return #{$return->return_number}",
            ];
        }

        if (empty($lines)) {
            return null;
        }

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderReturnQC',
            'reference_id' => $return->id,
            'reference_number' => "QC-{$return->return_number}",
            'narration' => "Inventory QC restock & write-off valuation for Return #{$return->return_number}",
            'idempotency_key' => "ORET-QC-{$return->id}",
            'source_module' => 'ORDER_RETURN_QC',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post journal entry for a direct Order Refund from Admin.
     * Accrual Accounting:
     * Debits: Account 4095 (Sales Returns & Refunds) + proportional Account 2030 (VAT Payable if originally posted)
     * Credits: Cash/Bank/MFS/Store Credit (Account 1010, 1020, 1030, or 2020)
     * Optional Inventory Restock:
     * Debits: Account 1200 (Merchandise Inventory)
     * Credits: Account 5010/5020 (COGS)
     */
    public static function postOrderDirectRefund(
        Order $order,
        float $refundAmount,
        string $refundMethod = 'cash',
        float $restockedCost = 0.00,
        ?User $actor = null,
        ?string $reason = null,
        ?\App\Models\OrderPayment $refundPayment = null,
        ?string $idempotencyKey = null
    ): ?JournalEntry {
        $refundAmount = round($refundAmount, 2);
        if ($refundAmount <= 0) {
            return null;
        }

        $resolvedIdemKey = $idempotencyKey ?? ($refundPayment ? "OREF-PAY-{$refundPayment->id}" : null);

        $vatReversal = self::resolveReversibleVatAmount($order, $refundAmount, [
            'category' => 'direct_refund',
        ]);
        $contraRevenue = round(max(0.00, $refundAmount - $vatReversal), 2);

        $lines = [];

        // 1. Debit Sales Returns & Refunds (Contra-Revenue) and proportional VAT 2030
        if ($contraRevenue > 0) {
            $lines[] = [
                'account_code' => '4095', // Sales Returns & Refunds
                'debit' => $contraRevenue,
                'credit' => 0.00,
                'memo' => "Direct refund on Order #{$order->order_number}: " . ($reason ?: 'Customer refund'),
            ];
        }

        if ($vatReversal > 0) {
            $lines[] = [
                'account_code' => '2030', // Sales Tax / VAT Payable
                'debit' => $vatReversal,
                'credit' => 0.00,
                'memo' => "Proportional VAT/Tax reversal for Order #{$order->order_number}",
            ];
        }

        // 2. Credit the funding account
        $method = strtolower($refundMethod);
        $creditAccountCode = '1010'; // Cash on Hand default
        if ($method === 'store_credit') {
            $creditAccountCode = '2020'; // Customer Advances & Store Credit
        } elseif (in_array($method, ['bkash', 'nagad', 'rocket', 'mfs'])) {
            $creditAccountCode = '1030'; // Digital Wallets
        } elseif (in_array($method, ['bank', 'bank_transfer', 'card'])) {
            $creditAccountCode = '1020'; // Bank Account
        }

        $lines[] = [
            'account_code' => $creditAccountCode,
            'debit' => 0.00,
            'credit' => $refundAmount,
            'memo' => "Refund payout via {$method} for Order #{$order->order_number}",
        ];

        // 3. If restocked cost > 0, restore inventory & reverse COGS
        $restockedCost = round($restockedCost, 2);
        if ($restockedCost > 0) {
            $cogsCode = ($order->order_source === 'pos') ? '5020' : '5010';
            $lines[] = [
                'account_code' => '1200', // Merchandise Inventory
                'debit' => $restockedCost,
                'credit' => 0.00,
                'memo' => "Restocked inventory cost for refunded Order #{$order->order_number}",
            ];
            $lines[] = [
                'account_code' => $cogsCode, // COGS
                'debit' => 0.00,
                'credit' => $restockedCost,
                'memo' => "COGS relief for refunded Order #{$order->order_number}",
            ];
        }

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderRefund',
            'reference_id' => $order->id,
            'reference_number' => $refundPayment?->payment_number ?: ("REF-{$order->order_number}-" . time()),
            'narration' => "Direct refund of ৳{$refundAmount} for Order #{$order->order_number}" . ($reason ? " ({$reason})" : ""),
            'created_by_user_id' => $actor?->id,
            'idempotency_key' => $resolvedIdemKey,
            'source_module' => 'ORDER_REFUND',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post double-entry JournalEntry for an issued internal RefundAdjustment (ADJ-YYYY-NNNNNN).
     * Never acts as a duplicate ledger: enforces RADJ-{id} idempotency and single posting per adjustment.
     */
    public static function postRefundAdjustment(
        \App\Models\RefundAdjustment $adjustment,
        float $restockedCost = 0.00,
        ?User $actor = null,
        array $jeMeta = []
    ): ?JournalEntry {
        $amount = round((float) $adjustment->adjustment_amount, 2);
        $restoredCredit = round((float) ($jeMeta['restored_order_credit'] ?? 0.00), 2);
        if ($amount <= 0 && $restoredCredit <= 0) {
            return null;
        }

        // Fast idempotency check if this exact RefundAdjustment already has an active JE
        if ($adjustment->journal_entry_id) {
            $ownActiveJe = JournalEntry::with('lines.account')
                ->where('id', $adjustment->journal_entry_id)
                ->where('is_reversed', false)
                ->lockForUpdate()
                ->first();
            if ($ownActiveJe) {
                return $ownActiveJe;
            }
        }

        $refType = $jeMeta['reference_type'] ?? 'RefundAdjustment';
        $refId = $jeMeta['reference_id'] ?? $adjustment->id;
        $refNum = $jeMeta['reference_number'] ?? $adjustment->adjustment_number;
        $idemKey = $jeMeta['idempotency_key'] ?? "RADJ-{$adjustment->id}";

        // First look up any active (non-reversed) JE matching the adjustment's own key or legacy reference
        $activeExisting = JournalEntry::with('lines.account')
            ->where('is_reversed', false)
            ->where(function ($q) use ($idemKey, $refType, $refId, $adjustment) {
                $q->where('idempotency_key', "RADJ-{$adjustment->id}")
                    ->orWhere('idempotency_key', $idemKey)
                    ->orWhere('idempotency_key', "{$idemKey}-ADJ-{$adjustment->id}");
                if ($refType !== 'OrderRefund') {
                    $q->orWhere(function ($sub) use ($refType, $refId) {
                        $sub->where('reference_type', $refType)
                            ->where('reference_id', $refId);
                    });
                }
            })
            ->lockForUpdate()
            ->first();

        if ($activeExisting) {
            $ownedByOtherAdjustment = \App\Models\RefundAdjustment::where('journal_entry_id', $activeExisting->id)
                ->where('id', '!=', $adjustment->id)
                ->exists();
            if (!$ownedByOtherAdjustment) {
                return $activeExisting;
            }
        }

        // Ensure historical/reversed idempotency keys (e.g., ORET-{id} from a reversed return refund)
        // are never reused so a new valid adjustment can issue a fresh active JE cleanly.
        $keyOccupied = JournalEntry::where('idempotency_key', $idemKey)->exists();
        if ($keyOccupied) {
            $idemKey = "{$idemKey}-ADJ-{$adjustment->id}";
        }

        $order = $adjustment->order;
        $adjustment->loadMissing(['items.orderItem', 'orderReturn.items.orderItem']);
        $lines = [];

        $hasActiveSaleJe = $order && JournalEntry::where('reference_type', 'Order')
            ->where('reference_id', $order->id)
            ->where('status', 'posted')
            ->where('is_reversed', false)
            ->exists();
        $effectiveRestoredCredit = ($restoredCredit > 0 && $hasActiveSaleJe) ? $restoredCredit : 0.00;
        $totalContraTarget = round($amount + $effectiveRestoredCredit, 2);

        $vatReversal = $order ? self::resolveReversibleVatAmount($order, $totalContraTarget, [
            'category' => (string) $adjustment->category,
            'adjustment_id' => $adjustment->id,
            'adjustment_items' => $adjustment->items,
            'order_return' => $adjustment->orderReturn,
        ]) : 0.00;
        $afterVat = round(max(0.00, $totalContraTarget - $vatReversal), 2);

        if ($adjustment->category === 'shipping_adjustment' && $order && (float) $order->shipping_amount > 0) {
            $priorShippingDebited = (float) JournalEntryLine::whereHas('journalEntry', function ($q) use ($order) {
                $q->where('status', 'posted')
                    ->where('is_reversed', false)
                    ->whereIn('id', function ($sub) use ($order) {
                        $sub->select('journal_entry_id')
                            ->from('refund_adjustments')
                            ->where('order_id', $order->id)
                            ->where('status', 'issued')
                            ->whereNotNull('journal_entry_id');
                    });
            })
                ->whereHas('account', fn ($q) => $q->where('account_code', '4030'))
                ->sum('debit');

            $remainingShipping = max(0.00, round((float) $order->shipping_amount - $priorShippingDebited, 2));
            $shippingDebit = min($afterVat, $remainingShipping);
            $contraRemainder = round(max(0.00, $afterVat - $shippingDebit), 2);

            if ($shippingDebit > 0) {
                $lines[] = [
                    'account_code' => '4030',
                    'debit' => $shippingDebit,
                    'credit' => 0.00,
                    'memo' => "Shipping adjustment ({$adjustment->adjustment_number}) on Order #{$order->order_number}: {$adjustment->reason}",
                ];
            }
            if ($contraRemainder > 0) {
                $lines[] = [
                    'account_code' => '4095',
                    'debit' => $contraRemainder,
                    'credit' => 0.00,
                    'memo' => "Allowance remainder ({$adjustment->adjustment_number}) on Order #{$order->order_number}",
                ];
            }
        } elseif ($afterVat > 0) {
            $lines[] = [
                'account_code' => '4095',
                'debit' => $afterVat,
                'credit' => 0.00,
                'memo' => ucfirst(str_replace('_', ' ', (string) $adjustment->category)) . " ({$adjustment->adjustment_number}) on Order #{$order?->order_number}: {$adjustment->reason}",
            ];
        }

        if ($vatReversal > 0) {
            $lines[] = [
                'account_code' => '2030',
                'debit' => $vatReversal,
                'credit' => 0.00,
                'memo' => "Proportional VAT/Tax adjustment on {$adjustment->adjustment_number}",
            ];
        }

        $channel = strtolower((string) $adjustment->settlement_channel);
        $creditAccountCode = match (true) {
            $channel === 'receivable_credit' => $order ? self::resolveOrderClearingAccount($order) : '1100',
            $channel === 'store_credit' => '2020',
            $channel === 'cash' => '1010',
            in_array($channel, ['bkash', 'nagad', 'rocket', 'mfs'], true) => '1030',
            in_array($channel, ['bank_transfer', 'bank', 'card'], true) => '1020',
            default => '1010',
        };

        if ($amount > 0) {
            $lines[] = [
                'account_code' => $creditAccountCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Settlement ({$channel}) for {$adjustment->adjustment_number} (Order #{$order?->order_number})",
            ];
        }

        if ($effectiveRestoredCredit > 0) {
            $lines[] = [
                'account_code' => '2020',
                'debit' => 0.00,
                'credit' => $effectiveRestoredCredit,
                'memo' => "Order store credit restored on full refund ({$adjustment->adjustment_number}, Order #{$order?->order_number})",
            ];
        }

        $restockedCost = round($restockedCost, 2);
        if ($restockedCost > 0 && $order) {
            $cogsCode = ($order->order_source === 'pos') ? '5020' : '5010';
            $lines[] = [
                'account_code' => '1200',
                'debit' => $restockedCost,
                'credit' => 0.00,
                'memo' => "Restocked inventory cost for {$adjustment->adjustment_number} (Order #{$order->order_number})",
            ];
            $lines[] = [
                'account_code' => $cogsCode,
                'debit' => 0.00,
                'credit' => $restockedCost,
                'memo' => "COGS relief for {$adjustment->adjustment_number} (Order #{$order->order_number})",
            ];
        }

        $header = [
            'entry_date' => now()->toDateString(),
            'reference_type' => $refType,
            'reference_id' => $refId,
            'reference_number' => $refNum,
            'narration' => "{$adjustment->adjustment_number} (" . str_replace('_', ' ', (string) $adjustment->category) . ") of ৳{$amount} via {$channel} on Order #{$order?->order_number}",
            'created_by_user_id' => $actor?->id ?? $adjustment->issued_by_user_id,
            'idempotency_key' => $idemKey,
            'source_module' => $refType === 'OrderRefund' ? 'ORDER_REFUND' : ($refType === 'OrderReturn' ? 'ORDER_RETURN' : 'REFUND_ADJUSTMENT'),
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Resolve the primary settlement/clearing debit account posted by an order's active Sale JE
     * (e.g. 2020 Customer Advances, 1120 Courier COD Clearing, or 1100 Accounts Receivable).
     */
    public static function resolveOrderSaleDebitAccount(Order $order): ?string
    {
        $saleEntry = JournalEntry::with('lines.account')
            ->where('reference_type', 'Order')
            ->where('reference_id', $order->id)
            ->where('status', 'posted')
            ->where('is_reversed', false)
            ->first();

        if ($saleEntry) {
            foreach ($saleEntry->lines as $line) {
                $code = $line->account?->account_code;
                if ((float) $line->debit > 0 && in_array($code, ['1120', '1100'], true)) {
                    return $code;
                }
            }
            foreach ($saleEntry->lines as $line) {
                $code = $line->account?->account_code;
                if ((float) $line->debit > 0 && in_array($code, ['2020', '1010', '1020', '1030'], true)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /**
     * Resolve whether an order's receivable/clearing balance sits on 1120 (Courier COD Clearing)
     * or 1100 (Accounts Receivable), matching its active Order Sale JE when present.
     */
    public static function resolveOrderClearingAccount(Order $order): string
    {
        $saleDebitCode = self::resolveOrderSaleDebitAccount($order);
        if ($saleDebitCode !== null && in_array($saleDebitCode, ['1120', '1100'], true)) {
            return $saleDebitCode;
        }

        $method = strtolower((string) ($order->payment_method ?? ''));
        return in_array($method, ['cash_on_delivery', 'cod'], true) ? '1120' : '1100';
    }

    /**
     * Compute reversible output VAT (Account 2030) based on the actual taxable amounts being refunded/reversed,
     * handling mixed taxable/non-taxable items, discounts, taxable/non-taxable additional charges, shipping waivers,
     * sequential partial refunds, and full returns/cancellations without ever exceeding originally posted VAT.
     */
    public static function resolveReversibleVatAmount(Order $order, float $adjustmentAmount, array $context = []): float
    {
        $orderTax = round((float) ($order->tax_amount ?? 0), 2);
        $orderTotal = round((float) ($order->total_amount ?? 0), 2);
        $adjustmentAmount = round($adjustmentAmount, 2);

        if ($orderTax <= 0 || $orderTotal <= 0 || $adjustmentAmount <= 0) {
            return 0.00;
        }

        $saleEntry = JournalEntry::with('lines.account')
            ->where('reference_type', 'Order')
            ->where('reference_id', $order->id)
            ->where('status', 'posted')
            ->where('is_reversed', false)
            ->first();

        if (!$saleEntry) {
            return 0.00;
        }

        $vatCoaId = ChartOfAccount::where('account_code', '2030')->value('id');
        if (!$vatCoaId) {
            return 0.00;
        }

        $originalVatPosted = round((float) $saleEntry->lines
            ->where('chart_of_account_id', $vatCoaId)
            ->sum('credit'), 2);

        if ($originalVatPosted <= 0) {
            return 0.00;
        }

        $returnIds = OrderReturn::where('order_id', $order->id)->pluck('id')->all();
        $adjustmentIds = \App\Models\RefundAdjustment::where('order_id', $order->id)
            ->where('status', 'issued')
            ->pluck('id')
            ->all();
        $linkedAdjJeIds = \App\Models\RefundAdjustment::where('order_id', $order->id)
            ->where('status', 'issued')
            ->whereNotNull('journal_entry_id')
            ->pluck('journal_entry_id')
            ->all();

        $alreadyReversedVat = (float) JournalEntryLine::where('chart_of_account_id', $vatCoaId)
            ->whereHas('journalEntry', function ($q) use ($order, $returnIds, $adjustmentIds, $linkedAdjJeIds) {
                $q->where('status', 'posted')
                    ->where('is_reversed', false)
                    ->where(function ($refQ) use ($order, $returnIds, $adjustmentIds, $linkedAdjJeIds) {
                        $refQ->where(function ($sub) use ($order) {
                            $sub->whereIn('reference_type', ['OrderRefund', 'OrderCancellation'])
                                ->where('reference_id', $order->id);
                        });
                        if (!empty($returnIds)) {
                            $refQ->orWhere(function ($sub) use ($returnIds) {
                                $sub->whereIn('reference_type', ['OrderReturn', 'OrderRefund'])
                                    ->whereIn('reference_id', $returnIds);
                            });
                        }
                        if (!empty($adjustmentIds)) {
                            $refQ->orWhere(function ($sub) use ($adjustmentIds) {
                                $sub->where('reference_type', 'RefundAdjustment')
                                    ->whereIn('reference_id', $adjustmentIds);
                            });
                        }
                        if (!empty($linkedAdjJeIds)) {
                            $refQ->orWhereIn('id', $linkedAdjJeIds);
                        }
                    });
            })
            ->sum('debit');

        $remainingVat = max(0.00, round($originalVatPosted - $alreadyReversedVat, 2));
        if ($remainingVat <= 0) {
            return 0.00;
        }

        $category = strtolower(trim((string) ($context['category'] ?? '')));
        $effectiveTargetAmount = $adjustmentAmount;

        // Shipping (Account 4030) carries 0% VAT; only any overflow exceeding un-reversed shipping reverses VAT.
        if ($category === 'shipping_adjustment') {
            $shippingTotal = round((float) ($order->shipping_amount ?? 0), 2);
            $priorShippingDebited = 0.00;
            if (!empty($linkedAdjJeIds)) {
                $priorShippingDebited = (float) JournalEntryLine::whereIn('journal_entry_id', $linkedAdjJeIds)
                    ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted')->where('is_reversed', false))
                    ->whereHas('account', fn ($q) => $q->where('account_code', '4030'))
                    ->sum('debit');
            }
            $remainingShipping = max(0.00, round($shippingTotal - $priorShippingDebited, 2));
            $effectiveTargetAmount = max(0.00, round($adjustmentAmount - $remainingShipping, 2));
            if ($effectiveTargetAmount <= 0.00) {
                return 0.00;
            }
        }

        // Build exact taxable vs non-taxable structure across items and additional charges
        $order->loadMissing('items');
        $sumItemTaxes = 0.00;
        $sumItemPreTax = 0.00;
        foreach ($order->items as $oi) {
            $preTax = max(0.00, round((float) $oi->total_price - (float) $oi->discount_amount, 2));
            $itemTax = round((float) ($oi->tax_amount ?? 0.00), 2);
            $sumItemTaxes = round($sumItemTaxes + $itemTax, 2);
            $sumItemPreTax = round($sumItemPreTax + $preTax, 2);
        }

        $chargesList = is_array($order->additional_charges) ? $order->additional_charges : [];
        $taxableChargesNet = 0.00;
        $nonTaxableChargesGross = 0.00;
        foreach ($chargesList as $chg) {
            $amt = round((float) ($chg['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            if (!empty($chg['is_taxable'])) {
                $taxableChargesNet = round($taxableChargesNet + $amt, 2);
            } else {
                $nonTaxableChargesGross = round($nonTaxableChargesGross + $amt, 2);
            }
        }
        if (empty($chargesList) && (float) ($order->additional_charges_total ?? 0) > 0) {
            $nonTaxableChargesGross = round((float) $order->additional_charges_total, 2);
        }

        $isLegacyUnitemized = ($sumItemTaxes <= 0.001 && $taxableChargesNet <= 0.001);
        $vatResidual = max(0.00, round($originalVatPosted - $sumItemTaxes, 2));
        $chargesVat = $taxableChargesNet > 0 ? $vatResidual : 0.00;

        $itemTaxMap = [];
        $taxableItemsGross = 0.00;
        $nonTaxableItemsGross = 0.00;
        $taxableItemIds = [];

        foreach ($order->items as $oi) {
            $preTax = max(0.00, round((float) $oi->total_price - (float) $oi->discount_amount, 2));
            $itemTax = round((float) ($oi->tax_amount ?? 0.00), 2);
            $qty = max(1, (int) $oi->quantity);

            if ($isLegacyUnitemized) {
                $lineVat = $sumItemPreTax > 0 ? round($originalVatPosted * ($preTax / $sumItemPreTax), 2) : 0.00;
                $isTaxable = $lineVat > 0.00;
            } else {
                $isTaxable = $itemTax > 0.00;
                $lineVat = $itemTax;
            }

            if ($isTaxable) {
                $taxableItemIds[] = $oi->id;
            } else {
                $nonTaxableItemsGross = round($nonTaxableItemsGross + $preTax, 2);
            }

            $itemTaxMap[$oi->id] = [
                'qty' => $qty,
                'pre_tax' => $preTax,
                'vat' => $lineVat,
                'gross' => round($preTax + $lineVat, 2),
                'is_taxable' => $isTaxable,
            ];
        }

        // Reconcile any minor penny rounding residual on taxable items when there are no taxable charges
        if (!empty($taxableItemIds)) {
            $allocatedItemsVat = array_sum(array_map(fn ($id) => $itemTaxMap[$id]['vat'], $taxableItemIds));
            $targetItemsVat = $isLegacyUnitemized ? $originalVatPosted : ($taxableChargesNet <= 0 ? $originalVatPosted : $sumItemTaxes);
            $pennyDiff = round($targetItemsVat - $allocatedItemsVat, 2);
            if (abs($pennyDiff) > 0.001 && abs($pennyDiff) <= 0.10) {
                $lastId = end($taxableItemIds);
                $itemTaxMap[$lastId]['vat'] = max(0.00, round($itemTaxMap[$lastId]['vat'] + $pennyDiff, 2));
                $itemTaxMap[$lastId]['gross'] = round($itemTaxMap[$lastId]['pre_tax'] + $itemTaxMap[$lastId]['vat'], 2);
            }
            foreach ($taxableItemIds as $id) {
                $taxableItemsGross = round($taxableItemsGross + $itemTaxMap[$id]['gross'], 2);
            }
        } elseif ($sumItemPreTax <= 0.001 && $taxableChargesNet <= 0.001) {
            // Item-less synthetic order fallback
            $fallbackNet = max(0.00, round((float) $order->subtotal - (float) $order->discount_amount, 2));
            $taxableItemsGross = round($fallbackNet + $originalVatPosted, 2);
        }

        $taxablePoolGross = round($taxableItemsGross + ($taxableChargesNet > 0 ? ($taxableChargesNet + $chargesVat) : 0.00), 2);
        $merchAndChargesPool = round($taxablePoolGross + $nonTaxableItemsGross + $nonTaxableChargesGross, 2);

        // 1. Item-specified RefundAdjustment lines
        $adjItems = $context['adjustment_items'] ?? collect();
        if ($adjItems instanceof \Illuminate\Support\Collection ? $adjItems->isNotEmpty() : !empty($adjItems)) {
            $targetGross = 0.00;
            $targetVat = 0.00;
            $matchedAnyItem = false;

            foreach ($adjItems as $adjItem) {
                $oiId = $adjItem->order_item_id ?? ($adjItem['order_item_id'] ?? null);
                $meta = $oiId ? ($itemTaxMap[$oiId] ?? null) : null;
                if (!$meta) {
                    continue;
                }
                $matchedAnyItem = true;
                $rowAmt = round((float) ($adjItem->amount ?? ($adjItem['amount'] ?? 0)), 2);
                $rowQty = (int) ($adjItem->quantity ?? ($adjItem['quantity'] ?? 0));
                $rowGross = $rowAmt > 0
                    ? $rowAmt
                    : ($rowQty > 0 ? round($meta['gross'] * min(1.0, $rowQty / $meta['qty']), 2) : $meta['gross']);
                $rowVat = (!$meta['is_taxable'] || $meta['gross'] <= 0)
                    ? 0.00
                    : round($meta['vat'] * min(1.0, $rowGross / $meta['gross']), 2);

                $targetGross = round($targetGross + $rowGross, 2);
                $targetVat = round($targetVat + $rowVat, 2);
            }

            if ($matchedAnyItem && $targetGross > 0) {
                if ($targetVat <= 0.00) {
                    return 0.00;
                }
                $vat = round($targetVat * min(1.0, $effectiveTargetAmount / $targetGross), 2);
                return min($remainingVat, max(0.00, $vat));
            }
        }

        // 2. OrderReturn item-level tax pool calculation
        $orderReturn = $context['order_return'] ?? null;
        if ($orderReturn && $orderReturn->items && $orderReturn->items->isNotEmpty()) {
            $retGrossPool = 0.00;
            $retVatPool = 0.00;
            $matchedReturnItem = false;

            foreach ($orderReturn->items as $retItem) {
                $meta = $retItem->order_item_id ? ($itemTaxMap[$retItem->order_item_id] ?? null) : null;
                if (!$meta) {
                    continue;
                }
                $matchedReturnItem = true;
                $qtyRatio = min(1.0, max(0.0, (float) $retItem->quantity_returned / $meta['qty']));
                $retGrossPool = round($retGrossPool + ($meta['gross'] * $qtyRatio), 2);
                if ($meta['is_taxable']) {
                    $retVatPool = round($retVatPool + ($meta['vat'] * $qtyRatio), 2);
                }
            }

            if ($matchedReturnItem && $retGrossPool > 0) {
                // Full-order RTO clears all remaining VAT (including taxable charges)
                if (
                    $orderReturn->return_type === 'rto'
                    && $merchAndChargesPool > 0
                    && $effectiveTargetAmount >= ($merchAndChargesPool - 0.01)
                ) {
                    return $remainingVat;
                }
                if ($retVatPool <= 0.00) {
                    return 0.00;
                }
                $vat = round($retVatPool * min(1.0, $effectiveTargetAmount / $retGrossPool), 2);
                return min($remainingVat, max(0.00, $vat));
            }
        }

        // 3. Full refundable settlement drain (only when non-shipping refund reaches full order value)
        $alreadyRefunded = round((float) ($order->amount_refunded ?? 0), 2);
        if (
            ($category !== 'shipping_adjustment' && $alreadyRefunded >= ($orderTotal - 0.01))
            || $effectiveTargetAmount >= ($orderTotal - 0.01)
        ) {
            return $remainingVat;
        }

        // 4. Order-level partial refund across merchandise + charges gross pool (excluding 0% shipping)
        $denominator = $merchAndChargesPool > 0 ? $merchAndChargesPool : $orderTotal;
        $vat = round($originalVatPosted * min(1.0, $effectiveTargetAmount / $denominator), 2);
        return min($remainingVat, max(0.00, $vat));
    }

    /**
     * Post courier settlement batch reconciliation (Authoritative Pathway).
     * Debits:
     *   - Bank Account (1020 or linked) for actual payout received
     *   - Accrued Operational Liabilities (2040) for previously accrued courier fees, then
     *     Courier & Logistics Expense (6040) for remaining delivery & return fee deductions
     *   - Variance Expense (6090) if underpaid
     * Credits:
     *   - Courier COD Clearing / In-Transit Cash (1120) [or 1100 for historical A/R orders] for total COD collected
     *   - Misc Variance Credit (6090) if overpaid
     */
    public static function postCourierSettlementBatch(CourierSettlement $settlement, ?int $bankAccountId = null): ?JournalEntry
    {
        $existing = JournalEntry::where('idempotency_key', "CSET-{$settlement->id}")
            ->orWhere(function ($q) use ($settlement) {
                $q->where('reference_type', 'CourierSettlement')->where('reference_id', $settlement->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $totalCollected = round((float) $settlement->total_cod_collected, 2);
        $deliveryFees = round((float) $settlement->delivery_fees, 2);
        $returnFees = round((float) $settlement->return_fees, 2);
        $otherDeductions = round((float) $settlement->other_deductions, 2);
        $actualPayout = round((float) $settlement->actual_payout, 2);
        $variance = round((float) $settlement->variance, 2);

        $totalDeductions = round($deliveryFees + $returnFees + $otherDeductions, 2);

        // Determine destination bank account code
        $bankAccountCode = '1020'; // Default Main Bank Account
        if ($bankAccountId) {
            $bank = BankAccount::find($bankAccountId);
            if ($bank && $bank->chartOfAccount) {
                $bankAccountCode = $bank->chartOfAccount->account_code;
            }
        }

        $lines = [];

        // 1. Debit Bank Account for net actual cash received
        if ($actualPayout > 0) {
            $lines[] = [
                'account_code' => $bankAccountCode,
                'debit' => $actualPayout,
                'credit' => 0.00,
                'memo' => "Net courier remittance deposit for batch #{$settlement->settlement_number} ({$settlement->provider})",
            ];
        }

        // 2. Clear accrued courier liability (2040) if booking entry already accrued fees, otherwise expense to 6040
        $settlement->loadMissing('items.order');
        if ($totalDeductions > 0) {
            $shipmentIds = $settlement->items->pluck('shipment_id')->filter()->unique()->values()->all();
            $accruedToClear = 0.00;
            if (!empty($shipmentIds)) {
                $accrualCoaId = ChartOfAccount::where('account_code', '2040')->value('id');
                if ($accrualCoaId) {
                    $accruedSum = (float) JournalEntryLine::where('chart_of_account_id', $accrualCoaId)
                        ->whereHas('journalEntry', function ($q) use ($shipmentIds) {
                            $q->where('reference_type', 'Shipment')
                                ->whereIn('reference_id', $shipmentIds)
                                ->where('status', 'posted')
                                ->where('is_reversed', false);
                        })
                        ->sum('credit');
                    $accruedToClear = min($totalDeductions, round($accruedSum, 2));
                }
            }

            if ($accruedToClear > 0) {
                $lines[] = [
                    'account_code' => '2040', // Accrued Operational Liabilities
                    'debit' => $accruedToClear,
                    'credit' => 0.00,
                    'memo' => "Clear accrued courier payable on batch #{$settlement->settlement_number}",
                ];
            }

            $remainingFeeExpense = round($totalDeductions - $accruedToClear, 2);
            if ($remainingFeeExpense > 0) {
                $lines[] = [
                    'account_code' => '6040', // Courier & Logistics Expense
                    'debit' => $remainingFeeExpense,
                    'credit' => 0.00,
                    'memo' => "Logistics & return deductions for {$settlement->provider} batch #{$settlement->settlement_number}",
                ];
            }
        }

        // 3. Credit Courier COD Clearing (1120) [or 1100 only where originating Order JE debited 1100]
        if ($totalCollected > 0) {
            $clearingSplits = ['1120' => 0.00, '1100' => 0.00];
            $allocatedFromItems = 0.00;

            foreach ($settlement->items as $item) {
                $itemCod = round((float) $item->cod_collected, 2);
                if ($itemCod <= 0) {
                    continue;
                }
                $code = $item->order ? self::resolveOrderClearingAccount($item->order) : '1120';
                $clearingSplits[$code] = round(($clearingSplits[$code] ?? 0.00) + $itemCod, 2);
                $allocatedFromItems = round($allocatedFromItems + $itemCod, 2);
            }

            // Include any batch-level residual or header-only settlement under default 1120 clearing
            $unallocated = round($totalCollected - $allocatedFromItems, 2);
            if ($unallocated > 0.001) {
                $clearingSplits['1120'] = round($clearingSplits['1120'] + $unallocated, 2);
            } elseif ($unallocated < -0.001 && $clearingSplits['1120'] >= abs($unallocated)) {
                $clearingSplits['1120'] = round($clearingSplits['1120'] + $unallocated, 2);
            }

            foreach ($clearingSplits as $code => $creditAmt) {
                if ($creditAmt > 0) {
                    $lines[] = [
                        'account_code' => $code,
                        'debit' => 0.00,
                        'credit' => $creditAmt,
                        'memo' => $code === '1120'
                            ? "Clear Courier COD Clearing (1120) on batch #{$settlement->settlement_number}"
                            : "Clear Accounts Receivable (1100) on batch #{$settlement->settlement_number}",
                    ];
                }
            }
        }

        // 4. Handle Variance
        if ($variance > 0.01) {
            $lines[] = [
                'account_code' => '6090', // General & Misc Expenses (Settlement Variance)
                'debit' => $variance,
                'credit' => 0.00,
                'memo' => "Settlement shortfall/discrepancy on batch #{$settlement->settlement_number}",
            ];
        } elseif ($variance < -0.01) {
            $lines[] = [
                'account_code' => '6090',
                'debit' => 0.00,
                'credit' => abs($variance),
                'memo' => "Settlement overpayment credit on batch #{$settlement->settlement_number}",
            ];
        }

        if (empty($lines)) {
            return null;
        }

        $header = [
            'entry_date' => $settlement->settlement_date ? Carbon::parse($settlement->settlement_date)->toDateString() : now()->toDateString(),
            'reference_type' => 'CourierSettlement',
            'reference_id' => $settlement->id,
            'reference_number' => $settlement->settlement_number,
            'narration' => "Reconciled courier COD remittance batch #{$settlement->settlement_number} from {$settlement->provider}",
            'idempotency_key' => "CSET-{$settlement->id}",
            'source_module' => 'COURIER_SETTLEMENT',
            'status' => 'posted',
        ];

        return self::postJournalEntry($header, $lines);
    }

    /**
     * Post a controlled Bank Reconciliation adjustment (bank fee, interest earned, or bank-side discrepancy)
     * directly from an unmatched Bank Statement item.
     */
    public static function postBankReconciliationAdjustment(
        BankAccount $bankAccount,
        \App\Models\ReconciliationItem $statementItem,
        string $adjustmentType,
        float $amount,
        string $entryDate,
        ?int $offsetCoaId = null,
        string $memo = '',
        ?int $actorId = null
    ): JournalEntry {
        $amt = round($amount, 2);
        if ($amt <= 0) {
            throw new InvalidArgumentException("Adjustment amount must be greater than zero.");
        }

        if (!$bankAccount->chart_of_account_id) {
            throw new InvalidArgumentException("Bank account '{$bankAccount->account_name}' is not linked to a Chart of Account.");
        }

        $direction = $statementItem->direction; // 'debit' = Money In, 'credit' = Money Out
        $isMoneyOut = $direction === 'credit';
        $isMoneyIn = $direction === 'debit';

        if ($adjustmentType === 'other_adjustment') {
            $adjustmentType = $isMoneyOut ? 'other_expense' : 'other_income';
        }

        $lines = [];
        $cleanMemo = trim($memo) ?: ($statementItem->description ?: 'Bank reconciliation adjustment');

        if ($adjustmentType === 'bank_fee') {
            if (!$isMoneyOut) {
                throw new InvalidArgumentException("Bank fees can only be recorded for Money Out (withdrawal) statement lines.");
            }
            $feeCoa = $offsetCoaId
                ? ChartOfAccount::findOrFail($offsetCoaId)
                : self::resolveChartOfAccount('6070');
            if ($feeCoa->account_type !== 'expense' || !$feeCoa->is_active) {
                throw new InvalidArgumentException("Selected fee account must be an active Expense account.");
            }
            $lines = [
                ['chart_of_account_id' => $feeCoa->id, 'debit' => $amt, 'credit' => 0.00, 'memo' => "Bank fee: {$cleanMemo}"],
                ['chart_of_account_id' => $bankAccount->chart_of_account_id, 'debit' => 0.00, 'credit' => $amt, 'memo' => "Bank statement charge ({$bankAccount->account_name})"],
            ];
        } elseif ($adjustmentType === 'interest_income') {
            if (!$isMoneyIn) {
                throw new InvalidArgumentException("Interest earned can only be recorded for Money In (deposit) statement lines.");
            }
            $intCoa = $offsetCoaId
                ? ChartOfAccount::findOrFail($offsetCoaId)
                : self::resolveChartOfAccount('4040');
            if ($intCoa->account_type !== 'revenue' || !$intCoa->is_active) {
                throw new InvalidArgumentException("Selected interest account must be an active Revenue/Income account.");
            }
            $lines = [
                ['chart_of_account_id' => $bankAccount->chart_of_account_id, 'debit' => $amt, 'credit' => 0.00, 'memo' => "Bank interest received ({$bankAccount->account_name})"],
                ['chart_of_account_id' => $intCoa->id, 'debit' => 0.00, 'credit' => $amt, 'memo' => "Bank interest: {$cleanMemo}"],
            ];
        } elseif ($adjustmentType === 'other_expense') {
            if (!$isMoneyOut) {
                throw new InvalidArgumentException("Bank deduction adjustments apply only to Money Out statement lines.");
            }
            $expCoa = $offsetCoaId
                ? ChartOfAccount::findOrFail($offsetCoaId)
                : self::resolveChartOfAccount('6090');
            if (!in_array($expCoa->account_type, ['expense', 'cogs'], true) || !$expCoa->is_active) {
                throw new InvalidArgumentException("Offset account must be an active Expense or COGS account.");
            }
            $lines = [
                ['chart_of_account_id' => $expCoa->id, 'debit' => $amt, 'credit' => 0.00, 'memo' => "Bank adjustment: {$cleanMemo}"],
                ['chart_of_account_id' => $bankAccount->chart_of_account_id, 'debit' => 0.00, 'credit' => $amt, 'memo' => "Bank adjustment ({$bankAccount->account_name})"],
            ];
        } elseif ($adjustmentType === 'other_income') {
            if (!$isMoneyIn) {
                throw new InvalidArgumentException("Bank deposit adjustments apply only to Money In statement lines.");
            }
            $incCoa = $offsetCoaId
                ? ChartOfAccount::findOrFail($offsetCoaId)
                : self::resolveChartOfAccount('4040');
            if ($incCoa->account_type !== 'revenue' || !$incCoa->is_active) {
                throw new InvalidArgumentException("Offset account must be an active Revenue/Income account.");
            }
            $lines = [
                ['chart_of_account_id' => $bankAccount->chart_of_account_id, 'debit' => $amt, 'credit' => 0.00, 'memo' => "Bank adjustment ({$bankAccount->account_name})"],
                ['chart_of_account_id' => $incCoa->id, 'debit' => 0.00, 'credit' => $amt, 'memo' => "Bank adjustment: {$cleanMemo}"],
            ];
        } else {
            throw new InvalidArgumentException("Unsupported bank adjustment type '{$adjustmentType}'.");
        }

        $priorCount = JournalEntry::where('reference_type', 'ReconciliationItem')
            ->where('reference_id', $statementItem->id)
            ->count();
        $cycle = $priorCount + 1;
        $sessionNum = $statementItem->session?->session_number ?? ('REC-' . $statementItem->reconciliation_session_id);

        return self::postJournalEntry([
            'entry_date' => $entryDate,
            'reference_type' => 'ReconciliationItem',
            'reference_id' => $statementItem->id,
            'reference_number' => $statementItem->reference_number ?: $sessionNum,
            'narration' => "Bank Reconciliation ({$sessionNum}) - " . str_replace('_', ' ', $adjustmentType) . ": {$cleanMemo}",
            'created_by_user_id' => $actorId,
            'posted_by_user_id' => $actorId,
            'idempotency_key' => "BREC-ADJ-{$statementItem->id}-C{$cycle}",
            'source_module' => 'BANK_RECONCILIATION',
            'status' => 'posted',
        ], $lines);
    }

    /**
     * Post double-entry GL recognition for an inventory adjustment or POS backorder replenishment
     * so physical stock/FIFO layer mutations stay synchronized with GL 1200 & 5030.
     */
    public static function postInventoryAdjustmentMovement(
        \App\Models\InventoryMovement $movement,
        ?int $offsetCoaId = null,
        ?string $entryDate = null,
        ?int $actorId = null
    ): ?JournalEntry {
        $amount = round((float) $movement->total_cost, 2);
        if ($amount <= 0 || (int) $movement->quantity === 0) {
            return null;
        }

        if ($movement->journal_entry_id) {
            $existing = JournalEntry::find($movement->journal_entry_id);
            if ($existing) {
                return $existing->load('lines.account');
            }
        }

        $idemKey = "INVMOV-{$movement->id}";
        $existingByKey = JournalEntry::where('idempotency_key', $idemKey)->first();
        if ($existingByKey) {
            $movement->update(['journal_entry_id' => $existingByKey->id]);
            return $existingByKey->load('lines.account');
        }

        $invCoa = self::resolveChartOfAccount('1200');
        $offsetCoa = $offsetCoaId
            ? ChartOfAccount::findOrFail($offsetCoaId)
            : self::resolveChartOfAccount('5030');

        if (!$offsetCoa->is_active || (!in_array($offsetCoa->account_type, ['cogs', 'expense'], true) && $offsetCoa->account_code !== '3000')) {
            throw new InvalidArgumentException(
                "Inventory adjustment offset account must be an active COGS/Expense account or 3000 Opening Balance Equity (got '{$offsetCoa->account_code}')."
            );
        }

        $isIncrease = (int) $movement->quantity > 0;
        $productLabel = $movement->product?->sku ?: "Product #{$movement->product_id}";
        $memo = trim((string) ($movement->notes ?: "Inventory adjustment ({$productLabel})"));

        $lines = $isIncrease
            ? [
                ['chart_of_account_id' => $invCoa->id, 'debit' => $amount, 'credit' => 0.00, 'memo' => "Stock increase ({$productLabel}): {$memo}"],
                ['chart_of_account_id' => $offsetCoa->id, 'debit' => 0.00, 'credit' => $amount, 'memo' => "Inventory gain/adjustment offset: {$memo}"],
            ]
            : [
                ['chart_of_account_id' => $offsetCoa->id, 'debit' => $amount, 'credit' => 0.00, 'memo' => "Inventory shrinkage/write-off ({$productLabel}): {$memo}"],
                ['chart_of_account_id' => $invCoa->id, 'debit' => 0.00, 'credit' => $amount, 'memo' => "Inventory relief ({$productLabel}): {$memo}"],
            ];

        $postDate = $entryDate ? Carbon::parse($entryDate)->toDateString() : now()->toDateString();
        $sourceModule = $movement->reference_type === 'PosAutoReplenish' ? 'POS_REPLENISH' : 'INVENTORY_ADJUSTMENT';

        $je = self::postJournalEntry([
            'entry_date' => $postDate,
            'reference_type' => 'InventoryMovement',
            'reference_id' => $movement->id,
            'reference_number' => $movement->reference_id ?: "MOV-{$movement->id}",
            'narration' => "Inventory Adjustment ({$productLabel}, {$movement->quantity} units): {$memo}",
            'created_by_user_id' => $actorId ?: $movement->user_id,
            'posted_by_user_id' => $actorId ?: $movement->user_id,
            'idempotency_key' => $idemKey,
            'source_module' => $sourceModule,
            'status' => 'posted',
        ], $lines);

        $movement->update(['journal_entry_id' => $je->id]);

        return $je;
    }

    /**
     * Post compound General Ledger Journal Entry for an approved Stocktake.
     * Debits/Credits 1200 Merchandise Inventory against verified variance COA (default 5030).
     */
    public static function postStocktake(
        \App\Models\Stocktake $stocktake,
        float $gainValue,
        float $lossValue,
        string $postingDate,
        ?int $varianceCoaId = null,
        ?int $actorId = null
    ): ?JournalEntry {
        $gain = round(max(0.00, $gainValue), 2);
        $loss = round(max(0.00, $lossValue), 2);

        if ($gain <= 0 && $loss <= 0) {
            return null;
        }

        $idemKey = "STK-POST-{$stocktake->id}";
        $existing = JournalEntry::where('idempotency_key', $idemKey)
            ->orWhere(function ($q) use ($stocktake) {
                $q->where('reference_type', 'Stocktake')->where('reference_id', $stocktake->id);
            })
            ->first();

        if ($existing) {
            return $existing->load('lines.account');
        }

        $invCoa = self::resolveChartOfAccount('1200');
        $varCoa = $varianceCoaId
            ? ChartOfAccount::findOrFail($varianceCoaId)
            : self::resolveChartOfAccount('5030');

        if (!$varCoa->is_active || !in_array($varCoa->account_type, ['cogs', 'expense'], true)) {
            throw new InvalidArgumentException("Stocktake variance account must be an active COGS or Expense account.");
        }

        $lines = [];
        if ($gain > 0) {
            $lines[] = [
                'chart_of_account_id' => $invCoa->id,
                'debit' => $gain,
                'credit' => 0.00,
                'memo' => "Stocktake {$stocktake->stocktake_number} physical count overage/gain",
            ];
            $lines[] = [
                'chart_of_account_id' => $varCoa->id,
                'debit' => 0.00,
                'credit' => $gain,
                'memo' => "Stocktake {$stocktake->stocktake_number} overage variance credit",
            ];
        }
        if ($loss > 0) {
            $lines[] = [
                'chart_of_account_id' => $varCoa->id,
                'debit' => $loss,
                'credit' => 0.00,
                'memo' => "Stocktake {$stocktake->stocktake_number} shrinkage/loss expense",
            ];
            $lines[] = [
                'chart_of_account_id' => $invCoa->id,
                'debit' => 0.00,
                'credit' => $loss,
                'memo' => "Stocktake {$stocktake->stocktake_number} physical count shortage relief",
            ];
        }

        return self::postJournalEntry([
            'entry_date' => Carbon::parse($postingDate)->toDateString(),
            'reference_type' => 'Stocktake',
            'reference_id' => $stocktake->id,
            'reference_number' => $stocktake->stocktake_number,
            'narration' => "Stocktake {$stocktake->stocktake_number} ({$stocktake->title}) posted",
            'created_by_user_id' => $actorId,
            'posted_by_user_id' => $actorId,
            'idempotency_key' => $idemKey,
            'source_module' => 'STOCKTAKE',
            'status' => 'posted',
        ], $lines);
    }

    /**
     * Recalculate and synchronize all BankAccount current_balances from opening_balance
     * plus posted debit/credit lines on their linked ChartOfAccount.
     */
    public static function syncBankBalances(): void
    {
        $accounts = BankAccount::whereNotNull('chart_of_account_id')->get();
        foreach ($accounts as $bank) {
            $lines = JournalEntryLine::where('chart_of_account_id', $bank->chart_of_account_id)
                ->whereHas('journalEntry', function ($q) {
                    $q->where('status', 'posted');
                })
                ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
                ->first();

            $debit = (float) ($lines->total_debit ?? 0);
            $credit = (float) ($lines->total_credit ?? 0);

            // For Asset accounts (Cash & Bank), Balance = Opening + Debit - Credit
            $computedBalance = round((float) $bank->opening_balance + ($debit - $credit), 2);
            $bank->update(['current_balance' => $computedBalance]);
        }
    }

    /**
     * Resolve ChartOfAccount by account code with resilient auto-healing.
     */
    public static function resolveChartOfAccount(string $code): ?ChartOfAccount
    {
        $cleanCode = trim($code);
        $coa = ChartOfAccount::where('account_code', $cleanCode)->first();
        if ($coa) {
            return $coa;
        }

        // 1. Direct fallback definition map for core system accounts
        $coreSystemAccounts = [
            '1010' => ['account_name' => 'Cash on Hand', 'account_type' => 'asset', 'is_system' => true],
            '1020' => ['account_name' => 'Main Business Bank Account', 'account_type' => 'asset', 'is_system' => true],
            '1030' => ['account_name' => 'Digital Wallets & MFS', 'account_type' => 'asset', 'is_system' => true],
            '1100' => ['account_name' => 'Accounts Receivable (A/R)', 'account_type' => 'asset', 'is_system' => true],
            '1120' => ['account_name' => 'Courier COD Clearing / In-Transit Cash', 'account_type' => 'asset', 'is_system' => true],
            '1130' => ['account_name' => 'Input VAT Receivable', 'account_type' => 'asset', 'is_system' => true],
            '1140' => ['account_name' => 'Payment Gateway Receivables', 'account_type' => 'asset', 'is_system' => true],
            '1150' => ['account_name' => 'Supplier Advances / Prepayments', 'account_type' => 'asset', 'is_system' => true],
            '1155' => ['account_name' => 'Vendor Receivables & Debit Claims', 'account_type' => 'asset', 'is_system' => true],
            '1200' => ['account_name' => 'Merchandise Inventory', 'account_type' => 'asset', 'is_system' => true],
            '1500' => ['account_name' => 'Equipment & Fixed Assets', 'account_type' => 'asset', 'is_system' => false],
            '2010' => ['account_name' => 'Accounts Payable (A/P)', 'account_type' => 'liability', 'is_system' => true],
            '2015' => ['account_name' => 'Goods Received Not Invoiced (GRNI)', 'account_type' => 'liability', 'is_system' => true],
            '2020' => ['account_name' => 'Customer Advances & Store Credit', 'account_type' => 'liability', 'is_system' => true],
            '2030' => ['account_name' => 'Sales Tax / VAT Payable', 'account_type' => 'liability', 'is_system' => true],
            '2040' => ['account_name' => 'Accrued Operational Liabilities', 'account_type' => 'liability', 'is_system' => true],
            '3000' => ['account_name' => 'Opening Balance Equity', 'account_type' => 'equity', 'is_system' => true],
            '3010' => ['account_name' => "Owner's Capital", 'account_type' => 'equity', 'is_system' => true],
            '3020' => ['account_name' => 'Retained Earnings', 'account_type' => 'equity', 'is_system' => true],
            '3030' => ['account_name' => "Owner's Drawings", 'account_type' => 'equity', 'is_system' => true],
            '4010' => ['account_name' => 'Online Sales Revenue', 'account_type' => 'revenue', 'is_system' => true],
            '4020' => ['account_name' => 'POS & In-Store Sales Revenue', 'account_type' => 'revenue', 'is_system' => true],
            '4030' => ['account_name' => 'Shipping & Delivery Income', 'account_type' => 'revenue', 'is_system' => true],
            '4035' => ['account_name' => 'Order Handling & Surcharge Income', 'account_type' => 'revenue', 'is_system' => true],
            '4040' => ['account_name' => 'Other Income & Bank Interest', 'account_type' => 'revenue', 'is_system' => true],
            '4090' => ['account_name' => 'Sales Discounts & Promotions', 'account_type' => 'revenue', 'is_system' => true],
            '4095' => ['account_name' => 'Sales Returns & Refunds', 'account_type' => 'revenue', 'is_system' => true],
            '5010' => ['account_name' => 'Cost of Goods Sold - Online', 'account_type' => 'cogs', 'is_system' => true],
            '5020' => ['account_name' => 'Cost of Goods Sold - POS', 'account_type' => 'cogs', 'is_system' => true],
            '5030' => ['account_name' => 'Inventory Shrinkage & Loss', 'account_type' => 'cogs', 'is_system' => false],
            '5040' => ['account_name' => 'Purchase Price & Procurement Variance', 'account_type' => 'cogs', 'is_system' => true],
            '5045' => ['account_name' => 'Freight-In & Procurement Landed Cost', 'account_type' => 'cogs', 'is_system' => true],
            '6010' => ['account_name' => 'Rent & Facility Expense', 'account_type' => 'expense', 'is_system' => false],
            '6020' => ['account_name' => 'Salaries & Staff Compensation', 'account_type' => 'expense', 'is_system' => false],
            '6030' => ['account_name' => 'Marketing & Advertising', 'account_type' => 'expense', 'is_system' => false],
            '6040' => ['account_name' => 'Courier & Logistics Expense', 'account_type' => 'expense', 'is_system' => false],
            '6050' => ['account_name' => 'Utilities, Electric & Internet', 'account_type' => 'expense', 'is_system' => false],
            '6060' => ['account_name' => 'Software & Technology Services', 'account_type' => 'expense', 'is_system' => false],
            '6070' => ['account_name' => 'Payment Gateway & Banking Fees', 'account_type' => 'expense', 'is_system' => false],
            '6080' => ['account_name' => 'Cash Over / Short', 'account_type' => 'expense', 'is_system' => false],
            '6090' => ['account_name' => 'General & Miscellaneous Expenses', 'account_type' => 'expense', 'is_system' => false],
        ];

        if (isset($coreSystemAccounts[$cleanCode])) {
            $data = $coreSystemAccounts[$cleanCode];
            try {
                return ChartOfAccount::updateOrCreate(
                    ['account_code' => $cleanCode],
                    [
                        'account_name' => $data['account_name'],
                        'account_type' => $data['account_type'],
                        'is_system' => $data['is_system'] ?? true,
                        'is_active' => true,
                    ]
                );
            } catch (\Throwable $e) {
                // Continue to seeder
            }
        }

        // 2. Attempt running the seeder to populate system accounts
        try {
            if (class_exists(\Database\Seeders\ChartOfAccountsSeeder::class)) {
                (new \Database\Seeders\ChartOfAccountsSeeder())->run();
                $coa = ChartOfAccount::where('account_code', $cleanCode)->first();
                if ($coa) {
                    return $coa;
                }
            }
        } catch (\Throwable $e) {
            // Silently continue to fallback dictionary
        }

        // 3. Fallback: dynamically create account so GL never fails
        return ChartOfAccount::firstOrCreate(
            ['account_code' => $cleanCode],
            [
                'account_name' => "System Account {$cleanCode}",
                'account_type' => 'asset',
                'is_system' => true,
                'is_active' => true,
            ]
        );
    }

    /**
     * Compute net unearned advance sitting in GL 2020 specifically from pre-delivery payments on `$order`
     * (excluding checkout store_credit_amount which has its own line in postOrderSale), minus any settled
     * amendment overpayments (`provider = 'amendment_overpayment'`).
     */
    public static function getNetPreDeliveryOrderAdvanceBalance(Order $order): float
    {
        $advCoaId = ChartOfAccount::where('account_code', '2020')->value('id');
        if (!$advCoaId) {
            return 0.00;
        }

        $opayIds = $order->payments()
            ->where('status', 'completed')
            ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
            ->pluck('id')
            ->all();

        $cpayIds = $order->customerPayments()->pluck('id')->all();

        if (empty($opayIds) && empty($cpayIds)) {
            return 0.00;
        }

        $grossAdvanceCredited = (float) JournalEntryLine::where('chart_of_account_id', $advCoaId)
            ->whereHas('journalEntry', function ($q) use ($opayIds, $cpayIds) {
                $q->where('status', 'posted')
                    ->where('is_reversed', false)
                    ->where(function ($sub) use ($opayIds, $cpayIds) {
                        if (!empty($opayIds)) {
                            $sub->orWhere(fn ($s) => $s->where('reference_type', 'OrderPayment')->whereIn('reference_id', $opayIds));
                        }
                        if (!empty($cpayIds)) {
                            $sub->orWhere(fn ($s) => $s->where('reference_type', 'CustomerPayment')->whereIn('reference_id', $cpayIds));
                        }
                    });
            })
            ->selectRaw('COALESCE(SUM(credit - debit), 0) as net')
            ->value('net');

        $amendmentSettled = (float) $order->amendment_overpayment_settled_amount;

        return max(0.00, round($grossAdvanceCredited - $amendmentSettled, 2));
    }

    /**
     * Post balanced GL entry when a pre-delivery downward OrderAmendment creates an overpayment
     * that is settled via monetary refund (`cash_refund`) or wallet conversion (`store_credit`).
     *
     * Note: Sale revenue (4010/2030/4095) is NOT touched pre-delivery because revenue has not been recognized yet.
     */
    public static function postAmendmentOverpaymentSettlement(
        OrderAmendment $amendment,
        Order $order,
        OrderPayment $refundPayment,
        string $handlingMode,
        float $amount,
        string $channel = 'cash',
        ?User $actor = null
    ): ?JournalEntry {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $idemKey = "AMD-OVP-{$amendment->id}";
        $existing = JournalEntry::where('idempotency_key', $idemKey)->with('lines.account')->first();
        if ($existing) {
            return $existing;
        }

        $lines = [];
        if ($handlingMode === 'store_credit') {
            $lines[] = [
                'account_code' => '2020',
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Release unearned order advance on {$amendment->amendment_number} (Order #{$order->order_number})",
            ];
            $lines[] = [
                'account_code' => '2020',
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Transfer amendment overpayment to Store Credit wallet ({$amendment->amendment_number}, {$refundPayment->payment_number})",
            ];
        } else {
            $ch = strtolower(trim($channel));
            $creditCode = '1010';
            if (in_array($ch, ['bkash', 'nagad', 'rocket', 'upay', 'mfs'], true)) {
                $creditCode = '1030';
            } elseif (in_array($ch, ['bank', 'bank_transfer', 'card', 'sslcommerz'], true)) {
                $creditCode = '1020';
            }

            $lines[] = [
                'account_code' => '2020',
                'debit' => $amount,
                'credit' => 0.00,
                'memo' => "Refund unearned pre-delivery advance on {$amendment->amendment_number} (Order #{$order->order_number})",
            ];
            $lines[] = [
                'account_code' => $creditCode,
                'debit' => 0.00,
                'credit' => $amount,
                'memo' => "Overpayment payout via {$ch} ({$refundPayment->payment_number}) for {$amendment->amendment_number}",
            ];
        }

        return self::postJournalEntry([
            'entry_date' => now()->toDateString(),
            'reference_type' => 'OrderAmendment',
            'reference_id' => $amendment->id,
            'reference_number' => $amendment->amendment_number,
            'narration' => "Pre-delivery amendment overpayment settlement ({$handlingMode}, ৳{$amount}) for {$amendment->amendment_number} on Order #{$order->order_number}",
            'created_by_user_id' => $actor?->id,
            'idempotency_key' => $idemKey,
            'source_module' => 'ORDER_AMENDMENT',
            'status' => 'posted',
        ], $lines);
    }
}

