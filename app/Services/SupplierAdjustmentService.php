<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Setting;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SupplierAdjustmentService
{
    public const DEBIT_NOTE_CATEGORIES = [
        'short_shipment',
        'damaged_claim',
        'rejected_goods_claim',
        'price_allowance',
        'post_receipt_discount',
        'invoice_correction_down',
    ];

    public const CREDIT_NOTE_CATEGORIES = [
        'invoice_correction_up',
        'freight_surcharge',
    ];

    public const REFUND_CATEGORIES = [
        'return_settlement',
        'advance_refund',
        'claim_settlement',
    ];

    public function create(array $data, ?User $actor = null): SupplierAdjustment
    {
        return DB::transaction(function () use ($data, $actor) {
            $vendor = Vendor::where('id', (int) $data['vendor_id'])->lockForUpdate()->firstOrFail();
            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Vendor '{$vendor->company_name}' is inactive.");
            }

            $type = (string) $data['adjustment_type'];
            $category = (string) $data['category'];
            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                throw new InvalidArgumentException("Adjustment amount must be greater than zero.");
            }

            $this->assertValidTypeCategoryCombination($type, $category);

            $poId = !empty($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null;
            if ($poId !== null) {
                $po = PurchaseOrder::where('id', $poId)->lockForUpdate()->firstOrFail();
                if ((int) $po->vendor_id !== (int) $vendor->id) {
                    throw new InvalidArgumentException("Purchase Order #{$po->po_number} does not belong to vendor '{$vendor->company_name}'.");
                }
            }

            $billId = !empty($data['supplier_invoice_id']) ? (int) $data['supplier_invoice_id'] : null;
            if ($billId !== null) {
                $bill = SupplierInvoice::where('id', $billId)->lockForUpdate()->firstOrFail();
                if ((int) $bill->vendor_id !== (int) $vendor->id) {
                    throw new InvalidArgumentException("Supplier Invoice {$bill->invoice_number} belongs to a different vendor.");
                }
                if (!in_array($bill->status, ['posted', 'partially_paid', 'paid'], true)) {
                    throw new InvalidArgumentException("Supplier Invoice {$bill->invoice_number} is '{$bill->status}' and cannot receive financial adjustments.");
                }
            } elseif (in_array($type, ['credit_note', 'claim_offset'], true)) {
                throw new InvalidArgumentException("Adjustment type '{$type}' must reference a posted Supplier Invoice.");
            }

            $returnId = !empty($data['purchase_return_id']) ? (int) $data['purchase_return_id'] : null;
            $relatedPaymentId = !empty($data['related_supplier_payment_id']) ? (int) $data['related_supplier_payment_id'] : null;
            $relatedAdjId = !empty($data['related_adjustment_id']) ? (int) $data['related_adjustment_id'] : null;
            $bankAccountId = !empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;

            if ($bankAccountId !== null) {
                $bank = BankAccount::where('id', $bankAccountId)->lockForUpdate()->firstOrFail();
                if (!$bank->is_active) {
                    throw new InvalidArgumentException("Selected bank/cash account '{$bank->account_name}' is inactive.");
                }
            }

            if ($type === 'refund_receipt' && $category === 'advance_refund' && $relatedPaymentId === null) {
                throw new InvalidArgumentException("Advance refunds require selecting the source Supplier Advance (SADV) voucher.");
            }
            if (($type === 'claim_offset' || ($type === 'refund_receipt' && $category !== 'advance_refund'))
                && $returnId === null && $relatedAdjId === null
            ) {
                throw new InvalidArgumentException("Claim settlements require selecting an open Purchase Return (PRET) or Debit Note (SADJ) claim.");
            }

            $settlementCode = null;
            if (!empty($data['settlement_account_code'])) {
                $code = trim((string) $data['settlement_account_code']);
                $coa = ChartOfAccount::where('account_code', $code)->where('is_active', true)->first();
                if (!$coa || !in_array($coa->account_type, ['cogs', 'expense', 'asset'], true)) {
                    throw new InvalidArgumentException("Invalid settlement COA '{$code}' for adjustment.");
                }
                $settlementCode = $coa->account_code;
            }

            $adjDate = Carbon::parse($data['adjustment_date']);
            $threshold = (float) Setting::get('p2p_adjustment_approval_threshold', 0.0);
            $requiresApproval = (bool) ($data['requires_approval'] ?? false)
                || ($threshold > 0 && $amount >= $threshold);
            $submitForApproval = (bool) ($data['submit_for_approval'] ?? false);
            $autoPost = array_key_exists('auto_post', $data) ? (bool) $data['auto_post'] : true;

            $initialStatus = ($requiresApproval || $submitForApproval) ? 'pending_approval' : 'draft';
            $refNumber = !empty($data['reference_number']) ? trim((string) $data['reference_number']) : null;
            $activeRefKey = SupplierAdjustment::normalizeReferenceKey($vendor->id, $refNumber);

            $adj = SupplierAdjustment::create([
                'adjustment_number' => DocumentSequenceService::nextSupplierAdjustmentNumber((int) $adjDate->year),
                'vendor_id' => $vendor->id,
                'purchase_order_id' => $poId,
                'supplier_invoice_id' => $billId,
                'purchase_return_id' => $returnId,
                'related_supplier_payment_id' => $relatedPaymentId,
                'related_adjustment_id' => $relatedAdjId,
                'adjustment_type' => $type,
                'category' => $category,
                'status' => $initialStatus,
                'adjustment_date' => $adjDate->toDateString(),
                'amount' => $amount,
                'credited_ap_amount' => 0.00,
                'unsettled_claim_amount' => 0.00,
                'settlement_account_code' => $settlementCode,
                'bank_account_id' => $bankAccountId,
                'payment_method' => $data['payment_method'] ?? null,
                'reference_number' => $refNumber,
                'active_reference_key' => $activeRefKey,
                'reason' => trim((string) $data['reason']),
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $actor?->id,
            ]);

            AuditLog::log(
                $actor,
                'supplier_adjustment.created',
                'SupplierAdjustment',
                $adj->id,
                "Created supplier adjustment {$adj->adjustment_number} ({$type}/{$category}, ৳{$amount}) for {$vendor->company_name} in status '{$adj->status}'.",
                null,
                $adj->toArray()
            );

            if ($autoPost && !$requiresApproval && !$submitForApproval) {
                return $this->post($adj, $actor);
            }

            return $adj->fresh(['vendor', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment', 'relatedAdjustment', 'bankAccount']);
        });
    }

    public function submitForApproval(SupplierAdjustment $adj, ?User $actor = null): SupplierAdjustment
    {
        return DB::transaction(function () use ($adj, $actor) {
            $locked = SupplierAdjustment::where('id', $adj->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException("Only draft supplier adjustments can be submitted for approval.");
            }
            $locked->update(['status' => 'pending_approval']);

            AuditLog::log($actor, 'supplier_adjustment.submitted', 'SupplierAdjustment', $locked->id, "Submitted {$locked->adjustment_number} for approval.");
            return $locked->fresh(['vendor', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment']);
        });
    }

    public function approve(SupplierAdjustment $adj, ?User $actor = null, bool $autoPost = true): SupplierAdjustment
    {
        return DB::transaction(function () use ($adj, $actor, $autoPost) {
            $locked = SupplierAdjustment::where('id', $adj->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_approval') {
                throw new InvalidArgumentException("Only pending-approval adjustments can be approved (current status: '{$locked->status}').");
            }
            if ($actor && $locked->created_by_user_id && (int) $actor->id === (int) $locked->created_by_user_id && !$actor->hasRole('super_admin')) {
                throw new InvalidArgumentException("Segregation of duties violation: the adjustment creator cannot self-approve {$locked->adjustment_number}.");
            }

            $locked->update([
                'status' => 'draft',
                'approved_by_user_id' => $actor?->id,
                'approved_at' => now(),
            ]);

            AuditLog::log($actor, 'supplier_adjustment.approved', 'SupplierAdjustment', $locked->id, "Approved {$locked->adjustment_number}.");

            if ($autoPost) {
                return $this->post($locked, $actor);
            }

            return $locked->fresh(['vendor', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment', 'relatedAdjustment']);
        });
    }

    public function post(SupplierAdjustment $adj, ?User $actor = null): SupplierAdjustment
    {
        return DB::transaction(function () use ($adj, $actor) {
            // Deterministic Lock Hierarchy:
            // Vendor -> SupplierInvoice -> SupplierPayment -> PurchaseReturn -> RelatedAdjustment -> Self
            $vendor = Vendor::where('id', $adj->vendor_id)->lockForUpdate()->firstOrFail();

            $lockedBill = $adj->supplier_invoice_id
                ? SupplierInvoice::where('id', $adj->supplier_invoice_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedAdvance = $adj->related_supplier_payment_id
                ? SupplierPayment::where('id', $adj->related_supplier_payment_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedReturn = $adj->purchase_return_id
                ? PurchaseReturn::where('id', $adj->purchase_return_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedRelatedAdj = $adj->related_adjustment_id
                ? SupplierAdjustment::where('id', $adj->related_adjustment_id)->lockForUpdate()->firstOrFail()
                : null;

            $locked = SupplierAdjustment::where('id', $adj->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'posted' && $locked->journal_entry_id !== null) {
                return $locked->fresh(['vendor', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment', 'relatedAdjustment', 'journalEntry.lines.account']);
            }

            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException("Adjustment {$locked->adjustment_number} cannot be posted from status '{$locked->status}'.");
            }

            PeriodLockGuard::assertOpen(Carbon::parse($locked->adjustment_date));

            $amount = round((float) $locked->amount, 2);
            $creditedApAmount = 0.00;
            $unsettledClaimAmount = 0.00;

            if ($locked->adjustment_type === 'debit_note') {
                if ($lockedBill) {
                    if (!in_array($lockedBill->status, ['posted', 'partially_paid', 'paid'], true)) {
                        throw new InvalidArgumentException("Supplier Invoice {$lockedBill->invoice_number} is '{$lockedBill->status}' and cannot receive debit notes.");
                    }
                    $due = $lockedBill->due_amount;
                    $creditedApAmount = min($amount, $due);
                    $unsettledClaimAmount = round($amount - $creditedApAmount, 2);

                    if ($creditedApAmount > 0) {
                        $lockedBill->update([
                            'credited_amount' => round((float) $lockedBill->credited_amount + $creditedApAmount, 2),
                        ]);
                        $this->recalculateInvoiceTotals($lockedBill);
                    }
                } else {
                    $unsettledClaimAmount = $amount;
                }
            } elseif ($locked->adjustment_type === 'credit_note') {
                if (!$lockedBill || !in_array($lockedBill->status, ['posted', 'partially_paid', 'paid'], true)) {
                    throw new InvalidArgumentException("Credit note {$locked->adjustment_number} requires a posted/paid Supplier Invoice.");
                }
                $lockedBill->update([
                    'debit_adjustment_amount' => round((float) $lockedBill->debit_adjustment_amount + $amount, 2),
                ]);
                $this->recalculateInvoiceTotals($lockedBill);
            } elseif ($locked->adjustment_type === 'refund_receipt') {
                if ($locked->bank_account_id) {
                    $bank = BankAccount::where('id', $locked->bank_account_id)->lockForUpdate()->firstOrFail();
                    if (!$bank->is_active) {
                        throw new InvalidArgumentException("Bank account '{$bank->account_name}' is inactive.");
                    }
                }

                if ($locked->category === 'advance_refund') {
                    if (!$lockedAdvance || $lockedAdvance->payment_type !== 'advance' || $lockedAdvance->status !== 'posted') {
                        throw new InvalidArgumentException("Advance refund requires a posted Supplier Advance (SADV).");
                    }
                    if ((int) $lockedAdvance->vendor_id !== (int) $vendor->id) {
                        throw new InvalidArgumentException("Selected advance belongs to a different vendor.");
                    }
                    $avail = $lockedAdvance->unapplied_amount;
                    if ($amount > $avail + 0.0001) {
                        throw new InvalidArgumentException(
                            "Refund amount (৳{$amount}) exceeds remaining unapplied advance balance (৳{$avail}) on {$lockedAdvance->payment_number}."
                        );
                    }
                    $lockedAdvance->update([
                        'refunded_amount' => round((float) $lockedAdvance->refunded_amount + $amount, 2),
                    ]);
                } else {
                    $this->consumeOpenClaim($lockedReturn, $lockedRelatedAdj, $vendor->id, $amount);
                }
            } else {
                // claim_offset against an unpaid SupplierInvoice
                if (!$lockedBill || !in_array($lockedBill->status, ['posted', 'partially_paid'], true)) {
                    throw new InvalidArgumentException("Claim offset requires an unpaid/partially-paid posted Supplier Invoice.");
                }
                $billDue = $lockedBill->due_amount;
                if ($amount > $billDue + 0.0001) {
                    throw new InvalidArgumentException("Claim offset amount (৳{$amount}) exceeds open bill due balance (৳{$billDue}) on {$lockedBill->invoice_number}.");
                }
                $this->consumeOpenClaim($lockedReturn, $lockedRelatedAdj, $vendor->id, $amount);
                $lockedBill->update([
                    'credited_amount' => round((float) $lockedBill->credited_amount + $amount, 2),
                ]);
                $this->recalculateInvoiceTotals($lockedBill);
            }

            $locked->update([
                'status' => 'posted',
                'credited_ap_amount' => $creditedApAmount,
                'unsettled_claim_amount' => $unsettledClaimAmount,
                'posted_by_user_id' => $actor?->id,
                'posted_at' => now(),
            ]);

            $je = AccountingService::postSupplierAdjustment($locked);
            $locked->update(['journal_entry_id' => $je->id]);

            AuditLog::log(
                $actor,
                'supplier_adjustment.posted',
                'SupplierAdjustment',
                $locked->id,
                "Posted {$locked->adjustment_number} ({$locked->adjustment_type}/{$locked->category}, ৳{$amount}) for {$vendor->company_name} [JE: {$je->entry_number}]."
            );

            return $locked->fresh([
                'vendor',
                'purchaseOrder',
                'supplierInvoice',
                'purchaseReturn',
                'relatedSupplierPayment',
                'relatedAdjustment',
                'bankAccount',
                'journalEntry.lines.account',
            ]);
        });
    }

    public function cancel(SupplierAdjustment $adj, string $reason, ?User $actor = null): SupplierAdjustment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A cancellation reason is required.");
        }

        return DB::transaction(function () use ($adj, $cleanReason, $actor) {
            $locked = SupplierAdjustment::where('id', $adj->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['draft', 'pending_approval'], true) || $locked->journal_entry_id !== null) {
                throw new InvalidArgumentException("Only unposted draft or pending-approval adjustments can be cancelled.");
            }

            $locked->update([
                'status' => 'cancelled',
                'active_reference_key' => null,
                'cancelled_by_user_id' => $actor?->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $cleanReason,
            ]);

            AuditLog::log($actor, 'supplier_adjustment.cancelled', 'SupplierAdjustment', $locked->id, "Cancelled {$locked->adjustment_number}. Reason: {$cleanReason}");
            return $locked->fresh(['vendor', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment']);
        });
    }

    public function reverse(SupplierAdjustment $adj, string $reason, ?User $actor = null): SupplierAdjustment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A reversal reason is required to reverse a posted supplier adjustment.");
        }

        return DB::transaction(function () use ($adj, $cleanReason, $actor) {
            $vendor = Vendor::where('id', $adj->vendor_id)->lockForUpdate()->firstOrFail();

            $lockedBill = $adj->supplier_invoice_id
                ? SupplierInvoice::where('id', $adj->supplier_invoice_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedAdvance = $adj->related_supplier_payment_id
                ? SupplierPayment::where('id', $adj->related_supplier_payment_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedReturn = $adj->purchase_return_id
                ? PurchaseReturn::where('id', $adj->purchase_return_id)->lockForUpdate()->firstOrFail()
                : null;

            $lockedRelatedAdj = $adj->related_adjustment_id
                ? SupplierAdjustment::where('id', $adj->related_adjustment_id)->lockForUpdate()->firstOrFail()
                : null;

            $locked = SupplierAdjustment::where('id', $adj->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'posted') {
                throw new InvalidArgumentException("Only posted supplier adjustments can be reversed (current status: '{$locked->status}').");
            }

            $amount = round((float) $locked->amount, 2);

            if ($locked->adjustment_type === 'debit_note') {
                if ($locked->childSettlements()->where('status', 'posted')->exists()) {
                    throw new InvalidArgumentException("Cannot reverse debit note {$locked->adjustment_number} while downstream claim settlements remain posted.");
                }
                if ($lockedBill && (float) $locked->credited_ap_amount > 0) {
                    $lockedBill->update([
                        'credited_amount' => max(0.00, round((float) $lockedBill->credited_amount - (float) $locked->credited_ap_amount, 2)),
                    ]);
                    $this->recalculateInvoiceTotals($lockedBill);
                }
            } elseif ($locked->adjustment_type === 'credit_note') {
                if ($lockedBill) {
                    $newDebitAdj = round((float) $lockedBill->debit_adjustment_amount - $amount, 2);
                    $newBillCap = round((float) $lockedBill->total_amount + max(0.00, $newDebitAdj), 2);
                    $settledOnBill = round((float) $lockedBill->paid_amount + (float) $lockedBill->credited_amount, 2);
                    if ($newBillCap + 0.009 < $settledOnBill) {
                        throw new InvalidArgumentException(
                            "Cannot reverse credit note {$locked->adjustment_number} because payments/credits on {$lockedBill->invoice_number} already cover it. Reverse those settlements first."
                        );
                    }
                    $lockedBill->update(['debit_adjustment_amount' => max(0.00, $newDebitAdj)]);
                    $this->recalculateInvoiceTotals($lockedBill);
                }
            } elseif ($locked->adjustment_type === 'refund_receipt') {
                if ($locked->category === 'advance_refund' && $lockedAdvance) {
                    $lockedAdvance->update([
                        'refunded_amount' => max(0.00, round((float) $lockedAdvance->refunded_amount - $amount, 2)),
                    ]);
                } else {
                    $this->restoreOpenClaim($lockedReturn, $lockedRelatedAdj, $amount);
                }
            } else {
                // claim_offset reversal
                $this->restoreOpenClaim($lockedReturn, $lockedRelatedAdj, $amount);
                if ($lockedBill) {
                    $lockedBill->update([
                        'credited_amount' => max(0.00, round((float) $lockedBill->credited_amount - $amount, 2)),
                    ]);
                    $this->recalculateInvoiceTotals($lockedBill);
                }
            }

            if (!$locked->journalEntry) {
                throw new InvalidArgumentException("Adjustment {$locked->adjustment_number} is missing its accounting journal entry.");
            }

            $revJe = AccountingService::reverseJournalEntry($locked->journalEntry, $cleanReason, $actor?->id);

            $locked->update([
                'status' => 'reversed',
                'active_reference_key' => null,
                'unsettled_claim_amount' => 0.00,
                'reversal_journal_entry_id' => $revJe->id,
                'reversed_by_user_id' => $actor?->id,
                'reversed_at' => now(),
                'reversal_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'supplier_adjustment.reversed',
                'SupplierAdjustment',
                $locked->id,
                "Reversed {$locked->adjustment_number} for {$vendor->company_name} [Rev JE: {$revJe->entry_number}]. Reason: {$cleanReason}"
            );

            return $locked->fresh([
                'vendor',
                'supplierInvoice',
                'purchaseReturn',
                'relatedSupplierPayment',
                'relatedAdjustment',
                'journalEntry',
                'reversalJournalEntry',
            ]);
        });
    }

    private function assertValidTypeCategoryCombination(string $type, string $category): void
    {
        $valid = match ($type) {
            'debit_note' => in_array($category, self::DEBIT_NOTE_CATEGORIES, true),
            'credit_note' => in_array($category, self::CREDIT_NOTE_CATEGORIES, true),
            'refund_receipt' => in_array($category, self::REFUND_CATEGORIES, true),
            'claim_offset' => $category === 'claim_settlement',
            default => false,
        };

        if (!$valid) {
            throw new InvalidArgumentException("Invalid category '{$category}' for adjustment type '{$type}'.");
        }
    }

    private function consumeOpenClaim(?PurchaseReturn $return, ?SupplierAdjustment $relatedAdj, int $vendorId, float $amount): void
    {
        if ($return && $relatedAdj) {
            throw new InvalidArgumentException("Specify either purchase_return_id or related_adjustment_id, not both.");
        }

        if ($return) {
            if ((int) $return->vendor_id !== $vendorId) {
                throw new InvalidArgumentException("PurchaseReturn {$return->return_number} belongs to a different vendor.");
            }
            if (!in_array($return->status, ['dispatched', 'settled'], true)) {
                throw new InvalidArgumentException("PurchaseReturn {$return->return_number} must be dispatched before settling claims.");
            }
            $open = round((float) $return->unsettled_claim_amount, 2);
            if ($amount > $open + 0.0001) {
                throw new InvalidArgumentException("Amount (৳{$amount}) exceeds unsettled vendor claim (৳{$open}) on {$return->return_number}.");
            }
            $newOpen = max(0.00, round($open - $amount, 2));
            $return->update([
                'unsettled_claim_amount' => $newOpen,
                'status' => $newOpen <= 0.009 ? 'settled' : 'dispatched',
            ]);
            return;
        }

        if ($relatedAdj) {
            if ((int) $relatedAdj->vendor_id !== $vendorId) {
                throw new InvalidArgumentException("Claim adjustment {$relatedAdj->adjustment_number} belongs to a different vendor.");
            }
            if ($relatedAdj->status !== 'posted' || $relatedAdj->adjustment_type !== 'debit_note') {
                throw new InvalidArgumentException("Source claim {$relatedAdj->adjustment_number} must be a posted debit note.");
            }
            $open = round((float) $relatedAdj->unsettled_claim_amount, 2);
            if ($amount > $open + 0.0001) {
                throw new InvalidArgumentException("Amount (৳{$amount}) exceeds unsettled vendor claim (৳{$open}) on {$relatedAdj->adjustment_number}.");
            }
            $relatedAdj->update([
                'unsettled_claim_amount' => max(0.00, round($open - $amount, 2)),
            ]);
        }
    }

    private function restoreOpenClaim(?PurchaseReturn $return, ?SupplierAdjustment $relatedAdj, float $amount): void
    {
        if ($return) {
            $newOpen = round((float) $return->unsettled_claim_amount + $amount, 2);
            $return->update([
                'unsettled_claim_amount' => $newOpen,
                'status' => 'dispatched',
            ]);
        } elseif ($relatedAdj) {
            $relatedAdj->update([
                'unsettled_claim_amount' => round((float) $relatedAdj->unsettled_claim_amount + $amount, 2),
            ]);
        }
    }

    private function recalculateInvoiceTotals(SupplierInvoice $bill): void
    {
        $paidAmount = round((float) SupplierPaymentAllocation::where('supplier_invoice_id', $bill->id)
            ->where('status', 'posted')
            ->sum('amount'), 2);
        $creditedAmount = round((float) $bill->credited_amount, 2);
        $debitAdjAmount = round((float) ($bill->debit_adjustment_amount ?? 0), 2);
        $due = max(0.00, round((float) $bill->total_amount + $debitAdjAmount - $paidAmount - $creditedAmount, 2));

        $newStatus = $due <= 0.009
            ? 'paid'
            : (($paidAmount > 0.009 || $creditedAmount > 0.009) ? 'partially_paid' : 'posted');

        $bill->update([
            'paid_amount' => $paidAmount,
            'status' => $newStatus,
        ]);
    }
}
