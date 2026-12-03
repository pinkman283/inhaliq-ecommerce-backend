<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\GoodsReceipt;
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

class SupplierPaymentService
{
    public function create(array $data, ?User $actor = null): SupplierPayment
    {
        return DB::transaction(function () use ($data, $actor) {
            $vendor = Vendor::where('id', (int) $data['vendor_id'])->lockForUpdate()->firstOrFail();
            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Vendor '{$vendor->company_name}' is inactive and cannot receive new supplier payments.");
            }

            $paymentType = (string) ($data['payment_type'] ?? 'bill_settlement');
            if (!in_array($paymentType, ['bill_settlement', 'advance'], true)) {
                throw new InvalidArgumentException("Unsupported payment type '{$paymentType}'.");
            }

            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                throw new InvalidArgumentException("Payment amount must be greater than zero.");
            }

            $paymentDate = Carbon::parse($data['payment_date']);
            $bankAccount = null;
            if (!empty($data['bank_account_id'])) {
                $bankAccount = BankAccount::where('id', (int) $data['bank_account_id'])->lockForUpdate()->firstOrFail();
                if (!$bankAccount->is_active) {
                    throw new InvalidArgumentException("Selected bank/cash account '{$bankAccount->account_name}' is inactive.");
                }
            }

            $approvalThreshold = (float) Setting::get('p2p_payment_approval_threshold', 0.0);
            $requiresApproval = (bool) ($data['requires_approval'] ?? false)
                || ($approvalThreshold > 0 && $amount >= $approvalThreshold);
            $submitForApproval = (bool) ($data['submit_for_approval'] ?? false);
            $autoPost = array_key_exists('auto_post', $data) ? (bool) $data['auto_post'] : true;

            $initialStatus = ($requiresApproval || $submitForApproval) ? 'pending_approval' : 'draft';
            $allocationsInput = $data['allocations'] ?? [];

            if ($paymentType === 'bill_settlement') {
                $normalizedAllocs = $this->normalizeAndValidateAllocations($allocationsInput, $amount, $vendor->id);

                $billIds = array_map(fn (array $a) => (int) $a['supplier_invoice_id'], $normalizedAllocs);
                sort($billIds);
                $lockedBills = SupplierInvoice::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $this->assertAllocatableBills($normalizedAllocs, $lockedBills, $vendor);

                $poId = !empty($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null;
                if ($poId !== null) {
                    $po = PurchaseOrder::where('id', $poId)->lockForUpdate()->firstOrFail();
                    if ((int) $po->vendor_id !== (int) $vendor->id) {
                        throw new InvalidArgumentException("Purchase Order #{$po->po_number} does not belong to vendor '{$vendor->company_name}'.");
                    }
                } elseif ($lockedBills->count() === 1) {
                    $poId = $lockedBills->first()->purchase_order_id;
                }

                $paymentNumber = DocumentSequenceService::nextSupplierPaymentNumber($paymentDate);
                $activeRefKey = SupplierPayment::normalizeReferenceKey($vendor->id, $data['reference_number'] ?? null);

                $payment = SupplierPayment::create([
                    'payment_number' => $paymentNumber,
                    'payment_type' => 'bill_settlement',
                    'status' => $initialStatus,
                    'purchase_order_id' => $poId,
                    'vendor_id' => $vendor->id,
                    'amount' => $amount,
                    'applied_amount' => 0.00,
                    'refunded_amount' => 0.00,
                    'payment_method' => (string) $data['payment_method'],
                    'bank_account_id' => $bankAccount?->id,
                    'payment_date' => $paymentDate->toDateString(),
                    'reference_number' => !empty($data['reference_number']) ? trim((string) $data['reference_number']) : null,
                    'active_reference_key' => $activeRefKey,
                    'notes' => $data['notes'] ?? null,
                    'requires_approval' => $requiresApproval,
                    'created_by_user_id' => $actor?->id,
                ]);

                foreach ($normalizedAllocs as $alloc) {
                    SupplierPaymentAllocation::create([
                        'allocation_number' => DocumentSequenceService::nextSupplierAllocationNumber((int) $paymentDate->year),
                        'supplier_payment_id' => $payment->id,
                        'supplier_invoice_id' => (int) $alloc['supplier_invoice_id'],
                        'vendor_id' => $vendor->id,
                        'allocation_type' => 'cash_settlement',
                        'allocation_date' => $paymentDate->toDateString(),
                        'amount' => $alloc['amount'],
                        'status' => 'draft',
                        'created_by_user_id' => $actor?->id,
                    ]);
                }
            } else {
                if (!empty($allocationsInput)) {
                    throw new InvalidArgumentException("Advance payments cannot include direct bill allocations on creation. Post the advance first, then apply it to bills.");
                }

                $poId = !empty($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null;
                if ($poId !== null) {
                    $po = PurchaseOrder::where('id', $poId)->lockForUpdate()->firstOrFail();
                    if ((int) $po->vendor_id !== (int) $vendor->id) {
                        throw new InvalidArgumentException("Purchase Order #{$po->po_number} does not belong to vendor '{$vendor->company_name}'.");
                    }
                    if (!in_array($po->status, ['approved', 'partially_received'], true)) {
                        throw new InvalidArgumentException("Advances linked to Purchase Order #{$po->po_number} require an approved or partially received PO (current status: '{$po->status}').");
                    }

                    $existingAdvanceNet = $this->sumActivePoAdvances($po->id);
                    if (round($existingAdvanceNet + $amount, 2) > round((float) $po->total_amount + 0.01, 2)) {
                        $remainingCap = max(0.00, round((float) $po->total_amount - $existingAdvanceNet, 2));
                        throw new InvalidArgumentException(
                            "Advance amount (৳{$amount}) exceeds remaining PO commitment cap (৳{$remainingCap}) for PO #{$po->po_number}."
                        );
                    }
                }

                $paymentNumber = DocumentSequenceService::nextSupplierAdvanceNumber((int) $paymentDate->year);
                $activeRefKey = SupplierPayment::normalizeReferenceKey($vendor->id, $data['reference_number'] ?? null);

                $payment = SupplierPayment::create([
                    'payment_number' => $paymentNumber,
                    'payment_type' => 'advance',
                    'status' => $initialStatus,
                    'purchase_order_id' => $poId,
                    'vendor_id' => $vendor->id,
                    'amount' => $amount,
                    'applied_amount' => 0.00,
                    'refunded_amount' => 0.00,
                    'payment_method' => (string) $data['payment_method'],
                    'bank_account_id' => $bankAccount?->id,
                    'payment_date' => $paymentDate->toDateString(),
                    'reference_number' => !empty($data['reference_number']) ? trim((string) $data['reference_number']) : null,
                    'active_reference_key' => $activeRefKey,
                    'notes' => $data['notes'] ?? null,
                    'requires_approval' => $requiresApproval,
                    'created_by_user_id' => $actor?->id,
                ]);
            }

            AuditLog::log(
                $actor,
                'supplier_payment.created',
                'SupplierPayment',
                $payment->id,
                "Created {$payment->payment_type} {$payment->payment_number} (৳{$amount}) for {$vendor->company_name} in status '{$payment->status}'.",
                null,
                $payment->load('allocations')->toArray()
            );

            if ($autoPost && !$requiresApproval && !$submitForApproval) {
                return $this->post($payment, $actor);
            }

            return $payment->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']);
        });
    }

    public function updateDraft(SupplierPayment $payment, array $data, ?User $actor = null): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $data, $actor) {
            $vendor = Vendor::where('id', $payment->vendor_id)->lockForUpdate()->firstOrFail();
            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException("Only draft or pending-approval supplier payments can be edited (current status: '{$locked->status}').");
            }

            $oldSnapshot = $locked->load('allocations')->toArray();

            $amount = array_key_exists('amount', $data) ? round((float) $data['amount'], 2) : (float) $locked->amount;
            if ($amount <= 0) {
                throw new InvalidArgumentException("Payment amount must be greater than zero.");
            }

            $paymentDate = isset($data['payment_date']) ? Carbon::parse($data['payment_date']) : Carbon::parse($locked->payment_date);
            $bankAccountId = array_key_exists('bank_account_id', $data) ? $data['bank_account_id'] : $locked->bank_account_id;
            if ($bankAccountId) {
                $bank = BankAccount::where('id', (int) $bankAccountId)->lockForUpdate()->firstOrFail();
                if (!$bank->is_active) {
                    throw new InvalidArgumentException("Selected bank/cash account '{$bank->account_name}' is inactive.");
                }
            }

            $referenceNumber = array_key_exists('reference_number', $data)
                ? (!empty($data['reference_number']) ? trim((string) $data['reference_number']) : null)
                : $locked->reference_number;
            $activeRefKey = SupplierPayment::normalizeReferenceKey($vendor->id, $referenceNumber);

            $locked->update([
                'amount' => $amount,
                'payment_method' => $data['payment_method'] ?? $locked->payment_method,
                'bank_account_id' => $bankAccountId ?: null,
                'payment_date' => $paymentDate->toDateString(),
                'reference_number' => $referenceNumber,
                'active_reference_key' => $activeRefKey,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ]);

            if ($locked->payment_type === 'bill_settlement' && array_key_exists('allocations', $data)) {
                $normalizedAllocs = $this->normalizeAndValidateAllocations($data['allocations'], $amount, $vendor->id);
                $billIds = array_map(fn (array $a) => (int) $a['supplier_invoice_id'], $normalizedAllocs);
                sort($billIds);
                $lockedBills = SupplierInvoice::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $this->assertAllocatableBills($normalizedAllocs, $lockedBills, $vendor);

                $locked->allocations()->where('status', 'draft')->delete();
                foreach ($normalizedAllocs as $alloc) {
                    SupplierPaymentAllocation::create([
                        'allocation_number' => DocumentSequenceService::nextSupplierAllocationNumber((int) $paymentDate->year),
                        'supplier_payment_id' => $locked->id,
                        'supplier_invoice_id' => (int) $alloc['supplier_invoice_id'],
                        'vendor_id' => $vendor->id,
                        'allocation_type' => 'cash_settlement',
                        'allocation_date' => $paymentDate->toDateString(),
                        'amount' => $alloc['amount'],
                        'status' => 'draft',
                        'created_by_user_id' => $actor?->id,
                    ]);
                }
            } elseif ($locked->payment_type === 'bill_settlement') {
                $draftSum = round((float) $locked->allocations()->where('status', 'draft')->sum('amount'), 2);
                if (abs($draftSum - $amount) > 0.01) {
                    throw new InvalidArgumentException("Updated amount (৳{$amount}) does not match existing draft allocations (৳{$draftSum}). Update allocations together.");
                }
            } elseif ($locked->purchase_order_id !== null) {
                $po = PurchaseOrder::where('id', $locked->purchase_order_id)->lockForUpdate()->firstOrFail();
                $otherAdvances = $this->sumActivePoAdvances($po->id, $locked->id);
                if (round($otherAdvances + $amount, 2) > round((float) $po->total_amount + 0.01, 2)) {
                    throw new InvalidArgumentException("Updated advance exceeds PO #{$po->po_number} total commitment.");
                }
            }

            AuditLog::log(
                $actor,
                'supplier_payment.updated',
                'SupplierPayment',
                $locked->id,
                "Updated draft {$locked->payment_number} (৳{$amount}).",
                $oldSnapshot,
                $locked->fresh('allocations')->toArray()
            );

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']);
        });
    }

    public function submitForApproval(SupplierPayment $payment, ?User $actor = null): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $actor) {
            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new InvalidArgumentException("Only draft payments can be submitted for approval.");
            }

            $locked->update([
                'status' => 'pending_approval',
                'requires_approval' => true,
            ]);

            AuditLog::log(
                $actor,
                'supplier_payment.submitted',
                'SupplierPayment',
                $locked->id,
                "Submitted {$locked->payment_number} (৳{$locked->amount}) for approval."
            );

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice']);
        });
    }

    public function approve(SupplierPayment $payment, ?User $actor = null, bool $autoPost = true): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $actor, $autoPost) {
            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_approval') {
                throw new InvalidArgumentException("Only pending-approval payments can be approved (current status: '{$locked->status}').");
            }

            if ($actor && $locked->created_by_user_id && (int) $actor->id === (int) $locked->created_by_user_id && !$actor->hasRole('super_admin')) {
                throw new InvalidArgumentException("Segregation of duties violation: the payment creator cannot self-approve {$locked->payment_number}.");
            }

            $locked->update([
                'status' => 'draft',
                'requires_approval' => false,
                'approved_by_user_id' => $actor?->id,
                'approved_at' => now(),
            ]);

            AuditLog::log(
                $actor,
                'supplier_payment.approved',
                'SupplierPayment',
                $locked->id,
                "Approved supplier payment {$locked->payment_number} (৳{$locked->amount})."
            );

            if ($autoPost) {
                return $this->post($locked, $actor);
            }

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']);
        });
    }

    public function post(SupplierPayment $payment, ?User $actor = null): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $actor) {
            $vendor = Vendor::where('id', $payment->vendor_id)->lockForUpdate()->firstOrFail();

            // Acquire deterministic lock order: Vendor -> SupplierInvoice(id ASC) -> SupplierPayment
            $allocIds = SupplierPaymentAllocation::where('supplier_payment_id', $payment->id)
                ->pluck('supplier_invoice_id')
                ->unique()
                ->values()
                ->all();
            sort($allocIds);

            $lockedBills = !empty($allocIds)
                ? SupplierInvoice::whereIn('id', $allocIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'posted' && $locked->journal_entry_id !== null) {
                return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']);
            }

            if ($locked->status === 'pending_approval' || $locked->requires_approval) {
                throw new InvalidArgumentException("Payment {$locked->payment_number} requires approval before posting.");
            }

            if (!in_array($locked->status, ['draft'], true)) {
                throw new InvalidArgumentException("Payment {$locked->payment_number} cannot be posted from status '{$locked->status}'.");
            }

            if ($locked->bank_account_id) {
                $bank = BankAccount::where('id', $locked->bank_account_id)->lockForUpdate()->firstOrFail();
                if (!$bank->is_active) {
                    throw new InvalidArgumentException("Bank/cash account '{$bank->account_name}' is inactive.");
                }
            }

            PeriodLockGuard::assertOpen(Carbon::parse($locked->payment_date));

            if ($locked->payment_type === 'bill_settlement') {
                $draftAllocations = $locked->allocations()->where('status', 'draft')->orderBy('id')->lockForUpdate()->get();
                if ($draftAllocations->isEmpty()) {
                    throw new InvalidArgumentException("Bill settlement {$locked->payment_number} has no draft allocations to settle.");
                }

                $allocPayload = $draftAllocations->map(fn (SupplierPaymentAllocation $a) => [
                    'supplier_invoice_id' => $a->supplier_invoice_id,
                    'amount' => (float) $a->amount,
                ])->all();
                $this->assertAllocatableBills($allocPayload, $lockedBills, $vendor);

                $allocSum = round((float) $draftAllocations->sum('amount'), 2);
                if (abs($allocSum - round((float) $locked->amount, 2)) > 0.01) {
                    throw new InvalidArgumentException("Allocated total (৳{$allocSum}) does not match payment amount (৳{$locked->amount}).");
                }

                $locked->posted_by_user_id = $actor?->id;
                $je = AccountingService::postSupplierPayment($locked);

                $locked->update([
                    'status' => 'posted',
                    'applied_amount' => round((float) $locked->amount, 2),
                    'journal_entry_id' => $je->id,
                    'posted_by_user_id' => $actor?->id,
                    'posted_at' => now(),
                ]);

                foreach ($draftAllocations as $alloc) {
                    $alloc->update([
                        'status' => 'posted',
                        'journal_entry_id' => $je->id,
                    ]);
                }

                foreach ($lockedBills as $bill) {
                    $this->recalculateInvoiceTotals($bill);
                }
            } else {
                if ($locked->purchase_order_id !== null) {
                    $po = PurchaseOrder::where('id', $locked->purchase_order_id)->lockForUpdate()->firstOrFail();
                    if (!in_array($po->status, ['approved', 'partially_received'], true)) {
                        throw new InvalidArgumentException("Purchase Order #{$po->po_number} is '{$po->status}' and cannot receive advance postings.");
                    }
                    $otherAdvances = $this->sumActivePoAdvances($po->id, $locked->id);
                    if (round($otherAdvances + (float) $locked->amount, 2) > round((float) $po->total_amount + 0.01, 2)) {
                        throw new InvalidArgumentException("Advance posting exceeds remaining PO #{$po->po_number} commitment cap.");
                    }
                }

                $locked->posted_by_user_id = $actor?->id;
                $je = AccountingService::postSupplierPayment($locked);

                $locked->update([
                    'status' => 'posted',
                    'journal_entry_id' => $je->id,
                    'posted_by_user_id' => $actor?->id,
                    'posted_at' => now(),
                ]);
            }

            AuditLog::log(
                $actor,
                'supplier_payment.posted',
                'SupplierPayment',
                $locked->id,
                "Posted {$locked->payment_number} (৳{$locked->amount}) via {$locked->payment_method} [JE: {$je->entry_number}]."
            );

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']);
        });
    }

    public function applyAdvance(SupplierPayment $advance, array $allocationsInput, ?string $allocationDate = null, ?User $actor = null): array
    {
        return DB::transaction(function () use ($advance, $allocationsInput, $allocationDate, $actor) {
            $vendor = Vendor::where('id', $advance->vendor_id)->lockForUpdate()->firstOrFail();

            $normalizedAllocs = $this->normalizeAndValidateAllocations($allocationsInput, null, $vendor->id);
            $billIds = array_map(fn (array $a) => (int) $a['supplier_invoice_id'], $normalizedAllocs);
            sort($billIds);

            // Strict lock order: Vendor -> SupplierInvoice (id ASC) -> SupplierPayment
            $lockedBills = SupplierInvoice::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedAdvance = SupplierPayment::where('id', $advance->id)->lockForUpdate()->firstOrFail();

            if ($lockedAdvance->payment_type !== 'advance') {
                throw new InvalidArgumentException("Voucher {$lockedAdvance->payment_number} is not an advance payment.");
            }
            if ($lockedAdvance->status !== 'posted') {
                throw new InvalidArgumentException("Advance {$lockedAdvance->payment_number} must be posted before it can be applied to bills.");
            }

            $totalApply = round(array_sum(array_column($normalizedAllocs, 'amount')), 2);
            $unapplied = $lockedAdvance->unapplied_amount;
            if ($totalApply > $unapplied + 0.0001) {
                throw new InvalidArgumentException(
                    "Total requested advance application (৳{$totalApply}) exceeds unapplied advance balance (৳{$unapplied}) on {$lockedAdvance->payment_number}."
                );
            }

            $this->assertAllocatableBills($normalizedAllocs, $lockedBills, $vendor);

            $date = $allocationDate ? Carbon::parse($allocationDate) : now();
            PeriodLockGuard::assertOpen($date);

            $createdAllocations = [];
            foreach ($normalizedAllocs as $alloc) {
                $allocRecord = SupplierPaymentAllocation::create([
                    'allocation_number' => DocumentSequenceService::nextSupplierAllocationNumber((int) $date->year),
                    'supplier_payment_id' => $lockedAdvance->id,
                    'supplier_invoice_id' => (int) $alloc['supplier_invoice_id'],
                    'vendor_id' => $vendor->id,
                    'allocation_type' => 'advance_settlement',
                    'allocation_date' => $date->toDateString(),
                    'amount' => $alloc['amount'],
                    'status' => 'posted',
                    'created_by_user_id' => $actor?->id,
                ]);

                $je = AccountingService::postSupplierPaymentAllocation($allocRecord);
                $allocRecord->update(['journal_entry_id' => $je->id]);
                $createdAllocations[] = $allocRecord->fresh(['supplierInvoice', 'journalEntry']);
            }

            $newApplied = round((float) SupplierPaymentAllocation::where('supplier_payment_id', $lockedAdvance->id)
                ->where('status', 'posted')
                ->sum('amount'), 2);
            $lockedAdvance->update(['applied_amount' => $newApplied]);

            foreach ($lockedBills as $bill) {
                $this->recalculateInvoiceTotals($bill);
            }

            AuditLog::log(
                $actor,
                'supplier_advance.applied',
                'SupplierPayment',
                $lockedAdvance->id,
                "Applied ৳{$totalApply} from advance {$lockedAdvance->payment_number} across " . count($createdAllocations) . " bill(s)."
            );

            return [
                'advance' => $lockedAdvance->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry']),
                'allocations' => $createdAllocations,
            ];
        });
    }

    public function detachDraftAllocation(SupplierPayment $payment, SupplierPaymentAllocation $allocation, ?User $actor = null): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $allocation, $actor) {
            $lockedPayment = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();
            $lockedAlloc = SupplierPaymentAllocation::where('id', $allocation->id)->lockForUpdate()->firstOrFail();

            if ((int) $lockedAlloc->supplier_payment_id !== (int) $lockedPayment->id) {
                throw new InvalidArgumentException("Allocation does not belong to this payment.");
            }
            if (!in_array($lockedPayment->status, ['draft', 'pending_approval'], true) || $lockedAlloc->status !== 'draft') {
                throw new InvalidArgumentException("Only draft allocations on unposted payments can be detached directly.");
            }

            $remainingDrafts = $lockedPayment->allocations()->where('status', 'draft')->where('id', '!=', $lockedAlloc->id)->count();
            if ($lockedPayment->payment_type === 'bill_settlement' && $remainingDrafts === 0) {
                throw new InvalidArgumentException("Bill settlement payments must retain at least one bill allocation; cancel the draft payment instead.");
            }

            $removedAmt = round((float) $lockedAlloc->amount, 2);
            $lockedAlloc->delete();
            $lockedPayment->update([
                'amount' => max(0.01, round((float) $lockedPayment->amount - $removedAmt, 2)),
            ]);

            AuditLog::log(
                $actor,
                'supplier_allocation.detached',
                'SupplierPayment',
                $lockedPayment->id,
                "Detached draft allocation {$lockedAlloc->allocation_number} (৳{$removedAmt}) from {$lockedPayment->payment_number}."
            );

            return $lockedPayment->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice']);
        });
    }

    public function unallocate(SupplierPaymentAllocation $allocation, string $reason, ?User $actor = null): SupplierPaymentAllocation
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A reversal reason is required to unallocate a posted allocation.");
        }

        return DB::transaction(function () use ($allocation, $cleanReason, $actor) {
            $vendor = Vendor::where('id', $allocation->vendor_id)->lockForUpdate()->firstOrFail();
            $bill = SupplierInvoice::where('id', $allocation->supplier_invoice_id)->lockForUpdate()->firstOrFail();
            $payment = SupplierPayment::where('id', $allocation->supplier_payment_id)->lockForUpdate()->firstOrFail();
            $lockedAlloc = SupplierPaymentAllocation::where('id', $allocation->id)->lockForUpdate()->firstOrFail();

            if ($lockedAlloc->status !== 'posted') {
                throw new InvalidArgumentException("Allocation {$lockedAlloc->allocation_number} is '{$lockedAlloc->status}' and cannot be unallocated.");
            }

            if ($lockedAlloc->allocation_type !== 'advance_settlement') {
                throw new InvalidArgumentException(
                    "Posted cash settlement allocations ({$lockedAlloc->allocation_number}) cannot be unallocated individually because bank cash cannot sit in AP unallocated; reverse payment {$payment->payment_number} instead."
                );
            }

            if (!$lockedAlloc->journalEntry) {
                throw new InvalidArgumentException("Allocation {$lockedAlloc->allocation_number} is missing its accounting journal entry.");
            }

            $revJe = AccountingService::reverseJournalEntry($lockedAlloc->journalEntry, $cleanReason, $actor?->id);

            $lockedAlloc->update([
                'status' => 'reversed',
                'reversal_journal_entry_id' => $revJe->id,
                'reversed_by_user_id' => $actor?->id,
                'reversed_at' => now(),
                'reversal_reason' => $cleanReason,
            ]);

            $newApplied = round((float) SupplierPaymentAllocation::where('supplier_payment_id', $payment->id)
                ->where('status', 'posted')
                ->sum('amount'), 2);
            $payment->update(['applied_amount' => $newApplied]);

            $this->recalculateInvoiceTotals($bill);

            AuditLog::log(
                $actor,
                'supplier_allocation.reversed',
                'SupplierPaymentAllocation',
                $lockedAlloc->id,
                "Reversed advance allocation {$lockedAlloc->allocation_number} (৳{$lockedAlloc->amount}) on {$bill->invoice_number} for {$vendor->company_name}. Reason: {$cleanReason}"
            );

            return $lockedAlloc->fresh(['payment', 'supplierInvoice', 'journalEntry', 'reversalJournalEntry']);
        });
    }

    public function reverse(SupplierPayment $payment, string $reason, ?User $actor = null): SupplierPayment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A reversal reason is required to reverse a posted supplier payment.");
        }

        return DB::transaction(function () use ($payment, $cleanReason, $actor) {
            $vendor = Vendor::where('id', $payment->vendor_id)->lockForUpdate()->firstOrFail();

            $billIds = SupplierPaymentAllocation::where('supplier_payment_id', $payment->id)
                ->where('status', 'posted')
                ->pluck('supplier_invoice_id')
                ->unique()
                ->values()
                ->all();
            sort($billIds);

            $lockedBills = !empty($billIds)
                ? SupplierInvoice::whereIn('id', $billIds)->orderBy('id')->lockForUpdate()->get()
                : collect();

            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'posted') {
                throw new InvalidArgumentException("Only posted supplier payments can be reversed (current status: '{$locked->status}').");
            }

            if ($locked->payment_type === 'advance') {
                $hasActiveAllocs = $locked->allocations()->where('status', 'posted')->exists();
                if ($hasActiveAllocs || (float) $locked->applied_amount > 0.001 || (float) $locked->refunded_amount > 0.001) {
                    throw new InvalidArgumentException(
                        "Advance {$locked->payment_number} has already been applied or refunded; reverse its allocations before reversing the advance voucher."
                    );
                }
            }

            $je = $locked->journalEntry ?: \App\Models\JournalEntry::where('reference_type', 'SupplierPayment')->where('reference_id', $locked->id)->first();
            if (!$je) {
                throw new InvalidArgumentException("Payment {$locked->payment_number} has no linked journal entry to reverse.");
            }

            $revJe = AccountingService::reverseJournalEntry($je, $cleanReason, $actor?->id);

            $postedAllocs = $locked->allocations()->where('status', 'posted')->lockForUpdate()->get();
            foreach ($postedAllocs as $alloc) {
                $alloc->update([
                    'status' => 'reversed',
                    'reversal_journal_entry_id' => $revJe->id,
                    'reversed_by_user_id' => $actor?->id,
                    'reversed_at' => now(),
                    'reversal_reason' => $cleanReason,
                ]);
            }

            $locked->update([
                'status' => 'reversed',
                'active_reference_key' => null,
                'applied_amount' => 0.00,
                'reversal_journal_entry_id' => $revJe->id,
                'reversed_by_user_id' => $actor?->id,
                'reversed_at' => now(),
                'reversal_reason' => $cleanReason,
            ]);

            foreach ($lockedBills as $bill) {
                $this->recalculateInvoiceTotals($bill);
            }

            AuditLog::log(
                $actor,
                'supplier_payment.reversed',
                'SupplierPayment',
                $locked->id,
                "Reversed {$locked->payment_number} (৳{$locked->amount}) for {$vendor->company_name} [Rev JE: {$revJe->entry_number}]. Reason: {$cleanReason}"
            );

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry', 'reversalJournalEntry']);
        });
    }

    public function cancel(SupplierPayment $payment, string $reason, ?User $actor = null): SupplierPayment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException("A cancellation reason is required.");
        }

        return DB::transaction(function () use ($payment, $cleanReason, $actor) {
            $locked = SupplierPayment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['draft', 'pending_approval'], true) || $locked->journal_entry_id !== null) {
                throw new InvalidArgumentException("Only unposted draft or pending-approval payments can be cancelled (current status: '{$locked->status}').");
            }

            $locked->allocations()->where('status', 'draft')->update(['status' => 'cancelled']);

            $locked->update([
                'status' => 'cancelled',
                'active_reference_key' => null,
                'cancelled_by_user_id' => $actor?->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $cleanReason,
            ]);

            AuditLog::log(
                $actor,
                'supplier_payment.cancelled',
                'SupplierPayment',
                $locked->id,
                "Cancelled unposted payment {$locked->payment_number}. Reason: {$cleanReason}"
            );

            return $locked->fresh(['vendor', 'purchaseOrder', 'bankAccount', 'allocations.supplierInvoice']);
        });
    }

    public function buildVendorStatement(Vendor $vendor, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $bills = SupplierInvoice::with(['purchaseOrder', 'journalEntry', 'reversalJournalEntry'])
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', ['posted', 'partially_paid', 'paid', 'reversed'])
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();

        $payments = SupplierPayment::with(['purchaseOrder', 'bankAccount', 'allocations.supplierInvoice', 'journalEntry', 'reversalJournalEntry'])
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        $advanceAllocs = SupplierPaymentAllocation::with(['payment', 'supplierInvoice', 'journalEntry', 'reversalJournalEntry'])
            ->where('vendor_id', $vendor->id)
            ->where('allocation_type', 'advance_settlement')
            ->whereIn('status', ['posted', 'reversed'])
            ->orderBy('allocation_date')
            ->orderBy('id')
            ->get();

        $events = [];

        foreach ($bills as $bill) {
            $total = round((float) $bill->total_amount, 2);
            $events[] = [
                'event_date' => $bill->invoice_date?->toDateString() ?? $bill->created_at->toDateString(),
                'sort_ts' => $bill->created_at?->timestamp ?? 0,
                'doc_type' => 'supplier_invoice',
                'doc_id' => $bill->id,
                'doc_number' => $bill->invoice_number,
                'external_ref' => $bill->vendor_invoice_number,
                'description' => "Supplier Bill {$bill->invoice_number} ({$bill->vendor_invoice_number})",
                'journal_entry_number' => $bill->journalEntry?->entry_number,
                'ap_delta' => $total,
                'advance_delta' => 0.00,
                'status' => $bill->status === 'reversed' ? 'posted_then_reversed' : $bill->status,
                'href' => "/admin/supplier-invoices/{$bill->id}",
            ];

            if ($bill->status === 'reversed' && $bill->reversed_at) {
                $events[] = [
                    'event_date' => $bill->reversed_at->toDateString(),
                    'sort_ts' => $bill->reversed_at->timestamp,
                    'doc_type' => 'supplier_invoice_reversal',
                    'doc_id' => $bill->id,
                    'doc_number' => 'REV-' . $bill->invoice_number,
                    'external_ref' => $bill->reversal_reason,
                    'description' => "Reversal of Bill {$bill->invoice_number}: {$bill->reversal_reason}",
                    'journal_entry_number' => $bill->reversalJournalEntry?->entry_number,
                    'ap_delta' => -$total,
                    'advance_delta' => 0.00,
                    'status' => 'reversed',
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ];
            }
        }

        foreach ($payments as $p) {
            $amt = round((float) $p->amount, 2);
            $isAdvance = $p->payment_type === 'advance';
            $billRefs = $p->allocations->pluck('supplierInvoice.invoice_number')->filter()->implode(', ');
            $desc = $isAdvance
                ? "Advance Paid {$p->payment_number}" . ($p->purchaseOrder ? " (PO: {$p->purchaseOrder->po_number})" : '')
                : "Bill Settlement {$p->payment_number}" . ($billRefs ? " → {$billRefs}" : '');

            $events[] = [
                'event_date' => $p->payment_date?->toDateString() ?? $p->created_at->toDateString(),
                'sort_ts' => $p->created_at?->timestamp ?? 0,
                'doc_type' => $isAdvance ? 'supplier_advance' : 'supplier_payment',
                'doc_id' => $p->id,
                'doc_number' => $p->payment_number,
                'external_ref' => $p->reference_number,
                'description' => $desc,
                'journal_entry_number' => $p->journalEntry?->entry_number,
                'ap_delta' => $isAdvance ? 0.00 : -$amt,
                'advance_delta' => $isAdvance ? $amt : 0.00,
                'status' => $p->status === 'reversed' ? 'posted_then_reversed' : $p->status,
                'href' => "/admin/supplier-payments/{$p->id}",
            ];

            if ($p->status === 'reversed' && $p->reversed_at) {
                $events[] = [
                    'event_date' => $p->reversed_at->toDateString(),
                    'sort_ts' => $p->reversed_at->timestamp,
                    'doc_type' => $isAdvance ? 'supplier_advance_reversal' : 'supplier_payment_reversal',
                    'doc_id' => $p->id,
                    'doc_number' => 'REV-' . $p->payment_number,
                    'external_ref' => $p->reversal_reason,
                    'description' => "Reversal of {$p->payment_number}: {$p->reversal_reason}",
                    'journal_entry_number' => $p->reversalJournalEntry?->entry_number,
                    'ap_delta' => $isAdvance ? 0.00 : $amt,
                    'advance_delta' => $isAdvance ? -$amt : 0.00,
                    'status' => 'reversed',
                    'href' => "/admin/supplier-payments/{$p->id}",
                ];
            }
        }

        foreach ($advanceAllocs as $alloc) {
            $amt = round((float) $alloc->amount, 2);
            $advNum = $alloc->payment?->payment_number ?? "#{$alloc->supplier_payment_id}";
            $billNum = $alloc->supplierInvoice?->invoice_number ?? "#{$alloc->supplier_invoice_id}";

            $events[] = [
                'event_date' => $alloc->allocation_date?->toDateString() ?? $alloc->created_at->toDateString(),
                'sort_ts' => $alloc->created_at?->timestamp ?? 0,
                'doc_type' => 'advance_allocation',
                'doc_id' => $alloc->supplier_payment_id,
                'doc_number' => $alloc->allocation_number,
                'external_ref' => "{$advNum} → {$billNum}",
                'description' => "Apply Advance {$advNum} to {$billNum}",
                'journal_entry_number' => $alloc->journalEntry?->entry_number,
                'ap_delta' => -$amt,
                'advance_delta' => -$amt,
                'claim_delta' => 0.00,
                'status' => $alloc->status === 'reversed' ? 'posted_then_reversed' : $alloc->status,
                'href' => "/admin/supplier-payments/{$alloc->supplier_payment_id}",
            ];

            if ($alloc->status === 'reversed' && $alloc->reversed_at) {
                $events[] = [
                    'event_date' => $alloc->reversed_at->toDateString(),
                    'sort_ts' => $alloc->reversed_at->timestamp,
                    'doc_type' => 'advance_allocation_reversal',
                    'doc_id' => $alloc->supplier_payment_id,
                    'doc_number' => 'REV-' . $alloc->allocation_number,
                    'external_ref' => $alloc->reversal_reason,
                    'description' => "Unallocate Advance {$advNum} from {$billNum}: {$alloc->reversal_reason}",
                    'journal_entry_number' => $alloc->reversalJournalEntry?->entry_number,
                    'ap_delta' => $amt,
                    'advance_delta' => $amt,
                    'claim_delta' => 0.00,
                    'status' => 'reversed',
                    'href' => "/admin/supplier-payments/{$alloc->supplier_payment_id}",
                ];
            }
        }

        $returns = PurchaseReturn::with(['goodsReceipt', 'supplierInvoice', 'journalEntry', 'reversalJournalEntry'])
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', ['dispatched', 'settled', 'reversed'])
            ->orderBy('return_date')
            ->orderBy('id')
            ->get();

        foreach ($returns as $ret) {
            $apCred = round((float) $ret->credited_ap_amount, 2);
            $raisedClaim = max(0.00, round((float) $ret->total_vendor_credit - $apCred, 2));
            if ($ret->settlement_target === 'grni_reduction') {
                $raisedClaim = 0.00;
            }
            $events[] = [
                'event_date' => $ret->return_date?->toDateString() ?? $ret->created_at->toDateString(),
                'sort_ts' => $ret->created_at?->timestamp ?? 0,
                'doc_type' => 'purchase_return',
                'doc_id' => $ret->id,
                'doc_number' => $ret->return_number,
                'external_ref' => $ret->external_reference,
                'description' => "Purchase Return {$ret->return_number} ({$ret->settlement_target}, {$ret->goodsReceipt?->receipt_number})",
                'journal_entry_number' => $ret->journalEntry?->entry_number,
                'ap_delta' => -$apCred,
                'advance_delta' => 0.00,
                'claim_delta' => $raisedClaim,
                'status' => $ret->status === 'reversed' ? 'posted_then_reversed' : $ret->status,
                'href' => "/admin/purchase-returns/{$ret->id}",
            ];

            if ($ret->status === 'reversed' && $ret->reversed_at) {
                $events[] = [
                    'event_date' => $ret->reversed_at->toDateString(),
                    'sort_ts' => $ret->reversed_at->timestamp,
                    'doc_type' => 'purchase_return_reversal',
                    'doc_id' => $ret->id,
                    'doc_number' => 'REV-' . $ret->return_number,
                    'external_ref' => $ret->reversal_reason,
                    'description' => "Reversal of Return {$ret->return_number}: {$ret->reversal_reason}",
                    'journal_entry_number' => $ret->reversalJournalEntry?->entry_number,
                    'ap_delta' => $apCred,
                    'advance_delta' => 0.00,
                    'claim_delta' => -$raisedClaim,
                    'status' => 'reversed',
                    'href' => "/admin/purchase-returns/{$ret->id}",
                ];
            }
        }

        $adjustments = SupplierAdjustment::with(['supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment', 'journalEntry', 'reversalJournalEntry'])
            ->where('vendor_id', $vendor->id)
            ->whereIn('status', ['posted', 'reversed'])
            ->orderBy('adjustment_date')
            ->orderBy('id')
            ->get();

        foreach ($adjustments as $adj) {
            $amt = round((float) $adj->amount, 2);
            $apDelta = 0.00;
            $advDelta = 0.00;
            $claimDelta = 0.00;

            if ($adj->adjustment_type === 'debit_note') {
                $apDelta = -round((float) $adj->credited_ap_amount, 2);
                $claimDelta = max(0.00, round($amt - (float) $adj->credited_ap_amount, 2));
            } elseif ($adj->adjustment_type === 'credit_note') {
                $apDelta = $amt;
            } elseif ($adj->adjustment_type === 'refund_receipt') {
                if ($adj->category === 'advance_refund') {
                    $advDelta = -$amt;
                } else {
                    $claimDelta = -$amt;
                }
            } elseif ($adj->adjustment_type === 'claim_offset') {
                $apDelta = -$amt;
                $claimDelta = -$amt;
            }

            $events[] = [
                'event_date' => $adj->adjustment_date?->toDateString() ?? $adj->created_at->toDateString(),
                'sort_ts' => $adj->created_at?->timestamp ?? 0,
                'doc_type' => 'supplier_adjustment',
                'doc_id' => $adj->id,
                'doc_number' => $adj->adjustment_number,
                'external_ref' => $adj->reference_number,
                'description' => "Supplier Adjustment {$adj->adjustment_number} ({$adj->adjustment_type}/{$adj->category})",
                'journal_entry_number' => $adj->journalEntry?->entry_number,
                'ap_delta' => $apDelta,
                'advance_delta' => $advDelta,
                'claim_delta' => $claimDelta,
                'status' => $adj->status === 'reversed' ? 'posted_then_reversed' : $adj->status,
                'href' => "/admin/supplier-adjustments/{$adj->id}",
            ];

            if ($adj->status === 'reversed' && $adj->reversed_at) {
                $events[] = [
                    'event_date' => $adj->reversed_at->toDateString(),
                    'sort_ts' => $adj->reversed_at->timestamp,
                    'doc_type' => 'supplier_adjustment_reversal',
                    'doc_id' => $adj->id,
                    'doc_number' => 'REV-' . $adj->adjustment_number,
                    'external_ref' => $adj->reversal_reason,
                    'description' => "Reversal of Adjustment {$adj->adjustment_number}: {$adj->reversal_reason}",
                    'journal_entry_number' => $adj->reversalJournalEntry?->entry_number,
                    'ap_delta' => -$apDelta,
                    'advance_delta' => -$advDelta,
                    'claim_delta' => -$claimDelta,
                    'status' => 'reversed',
                    'href' => "/admin/supplier-adjustments/{$adj->id}",
                ];
            }
        }

        usort($events, function (array $a, array $b) {
            return [$a['event_date'], $a['sort_ts'], $a['doc_number']] <=> [$b['event_date'], $b['sort_ts'], $b['doc_number']];
        });

        $fromDate = $dateFrom ? Carbon::parse($dateFrom)->toDateString() : null;
        $toDate = $dateTo ? Carbon::parse($dateTo)->toDateString() : null;

        $openingAp = 0.00;
        $openingAdvance = 0.00;
        $openingClaim = 0.00;
        $runningAp = 0.00;
        $runningAdvance = 0.00;
        $runningClaim = 0.00;
        $filteredEvents = [];

        foreach ($events as $ev) {
            $d = $ev['event_date'];
            $claimDelta = (float) ($ev['claim_delta'] ?? 0.00);
            if ($fromDate && $d < $fromDate) {
                $openingAp = round($openingAp + $ev['ap_delta'], 2);
                $openingAdvance = round($openingAdvance + $ev['advance_delta'], 2);
                $openingClaim = round($openingClaim + $claimDelta, 2);
                $runningAp = $openingAp;
                $runningAdvance = $openingAdvance;
                $runningClaim = $openingClaim;
                continue;
            }
            if ($toDate && $d > $toDate) {
                continue;
            }

            $runningAp = round($runningAp + $ev['ap_delta'], 2);
            $runningAdvance = round($runningAdvance + $ev['advance_delta'], 2);
            $runningClaim = round($runningClaim + $claimDelta, 2);
            $ev['claim_delta'] = $claimDelta;
            $ev['running_ap_balance'] = $runningAp;
            $ev['running_advance_balance'] = $runningAdvance;
            $ev['running_claim_balance'] = $runningClaim;
            $ev['running_net_payable'] = round($runningAp - $runningAdvance - $runningClaim, 2);
            unset($ev['sort_ts']);
            $filteredEvents[] = $ev;
        }

        // Authoritative live vendor subledger summary
        $openBills = SupplierInvoice::where('vendor_id', $vendor->id)
            ->whereIn('status', ['posted', 'partially_paid'])
            ->with('purchaseOrder')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $postedBills = SupplierInvoice::where('vendor_id', $vendor->id)
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->get();

        $totalBilled = round((float) $postedBills->sum('total_amount') + (float) $postedBills->sum('debit_adjustment_amount'), 2);
        $totalPaidToBills = round((float) $postedBills->sum('paid_amount'), 2);
        $totalCreditedOnBills = round((float) $postedBills->sum('credited_amount'), 2);
        $openApDue = round((float) $openBills->sum('due_amount'), 2);

        $postedAdvances = SupplierPayment::where('vendor_id', $vendor->id)
            ->where('payment_type', 'advance')
            ->where('status', 'posted')
            ->with('purchaseOrder')
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();

        $totalAdvancesPaid = round((float) $postedAdvances->sum('amount'), 2);
        $totalAdvancesApplied = round((float) $postedAdvances->sum('applied_amount'), 2);
        $totalAdvancesRefunded = round((float) $postedAdvances->sum('refunded_amount'), 2);
        $unappliedAdvances = round((float) $postedAdvances->sum('unapplied_amount'), 2);

        $openReturnClaims = PurchaseReturn::where('vendor_id', $vendor->id)
            ->whereIn('status', ['dispatched', 'settled'])
            ->where('unsettled_claim_amount', '>', 0)
            ->get();
        $openDebitNoteClaims = SupplierAdjustment::where('vendor_id', $vendor->id)
            ->where('status', 'posted')
            ->where('adjustment_type', 'debit_note')
            ->where('unsettled_claim_amount', '>', 0)
            ->get();
        $openVendorClaims = round(
            (float) $openReturnClaims->sum('unsettled_claim_amount') + (float) $openDebitNoteClaims->sum('unsettled_claim_amount'),
            2
        );

        $unbilledGrni = round((float) GoodsReceipt::where('vendor_id', $vendor->id)
            ->where('status', 'posted')
            ->with('items')
            ->get()
            ->sum(fn (GoodsReceipt $grn) => $grn->items->sum(
                fn ($item) => $item->remaining_billable_quantity * (float) $item->unit_cost
            )), 2);

        $openPoCommitments = round((float) PurchaseOrder::where('vendor_id', $vendor->id)
            ->whereIn('status', ['approved', 'partially_received'])
            ->sum('total_amount'), 2);

        return [
            'vendor' => $vendor,
            'period' => [
                'from' => $fromDate,
                'to' => $toDate,
            ],
            'summary' => [
                'open_po_commitments' => $openPoCommitments,
                'unbilled_grni' => $unbilledGrni,
                'total_billed' => $totalBilled,
                'total_paid_to_bills' => $totalPaidToBills,
                'total_credited_on_bills' => $totalCreditedOnBills,
                'open_ap_due' => $openApDue,
                'total_advances_paid' => $totalAdvancesPaid,
                'total_advances_applied' => $totalAdvancesApplied,
                'total_advances_refunded' => $totalAdvancesRefunded,
                'unapplied_advances' => $unappliedAdvances,
                'open_vendor_claims' => $openVendorClaims,
                'net_supplier_position' => round($openApDue - $unappliedAdvances - $openVendorClaims, 2),
                'opening_ap_balance' => $openingAp,
                'opening_advance_balance' => $openingAdvance,
                'opening_claim_balance' => $openingClaim,
                'opening_net_payable' => round($openingAp - $openingAdvance - $openingClaim, 2),
                'gl_reconciled' => (abs($runningAp - $openApDue) < 0.01 && abs($runningAdvance - $unappliedAdvances) < 0.01 && abs($runningClaim - $openVendorClaims) < 0.01) || ($dateTo !== null),
            ],
            'open_bills' => $openBills,
            'unapplied_advances_list' => $postedAdvances->filter(fn (SupplierPayment $a) => $a->unapplied_amount > 0)->values(),
            'open_claims_list' => [
                'purchase_returns' => $openReturnClaims->values(),
                'debit_notes' => $openDebitNoteClaims->values(),
            ],
            'entries' => $filteredEvents,
        ];
    }

    private function normalizeAndValidateAllocations(array $allocationsInput, ?float $expectedTotal, int $vendorId): array
    {
        if (empty($allocationsInput)) {
            throw new InvalidArgumentException("At least one supplier bill allocation is required.");
        }

        $seenBills = [];
        $normalized = [];
        $sum = 0.00;

        foreach ($allocationsInput as $row) {
            $billId = (int) ($row['supplier_invoice_id'] ?? 0);
            $amt = round((float) ($row['amount'] ?? 0), 2);
            if ($billId <= 0 || $amt < 0.01) {
                throw new InvalidArgumentException("Each bill allocation must specify a valid supplier_invoice_id and amount >= 0.01.");
            }
            if (isset($seenBills[$billId])) {
                throw new InvalidArgumentException("Duplicate allocation row for Supplier Invoice #{$billId} in the same request.");
            }
            $seenBills[$billId] = true;
            $normalized[] = [
                'supplier_invoice_id' => $billId,
                'amount' => $amt,
            ];
            $sum = round($sum + $amt, 2);
        }

        if ($expectedTotal !== null && abs($sum - round($expectedTotal, 2)) > 0.01) {
            throw new InvalidArgumentException(
                "Allocation sum (৳{$sum}) must equal payment amount (৳" . round($expectedTotal, 2) . ") for bill settlement (use payment_type='advance' for unallocated prepayments)."
            );
        }

        return $normalized;
    }

    private function assertAllocatableBills(array $normalizedAllocs, $lockedBills, Vendor $vendor): void
    {
        foreach ($normalizedAllocs as $alloc) {
            $bill = $lockedBills->get((int) $alloc['supplier_invoice_id']);
            if (!$bill) {
                throw new InvalidArgumentException("Supplier Invoice #{$alloc['supplier_invoice_id']} was not found.");
            }
            if ((int) $bill->vendor_id !== (int) $vendor->id) {
                throw new InvalidArgumentException(
                    "Cross-vendor allocation blocked: {$bill->invoice_number} belongs to another vendor, not '{$vendor->company_name}'."
                );
            }
            if (!in_array($bill->status, ['posted', 'partially_paid'], true)) {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$bill->invoice_number} cannot accept payment in status '{$bill->status}'."
                );
            }
            $due = $bill->due_amount;
            if ($alloc['amount'] > $due + 0.0001) {
                throw new InvalidArgumentException(
                    "Overpayment blocked: allocation ৳{$alloc['amount']} exceeds open due balance ৳{$due} on {$bill->invoice_number}."
                );
            }
        }
    }

    private function sumActivePoAdvances(int $poId, ?int $excludePaymentId = null): float
    {
        $query = SupplierPayment::where('purchase_order_id', $poId)
            ->where('payment_type', 'advance')
            ->whereIn('status', ['draft', 'pending_approval', 'posted']);

        if ($excludePaymentId !== null) {
            $query->where('id', '!=', $excludePaymentId);
        }

        return round((float) $query->get()->sum(
            fn (SupplierPayment $p) => max(0.00, round((float) $p->amount - (float) $p->refunded_amount, 2))
        ), 2);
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
