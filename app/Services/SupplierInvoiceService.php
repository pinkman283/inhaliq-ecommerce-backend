<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SupplierInvoiceService
{
    public function createDraft(array $payload, User $actor, bool $autoPost = false): SupplierInvoice
    {
        return DB::transaction(function () use ($payload, $actor, $autoPost) {
            $vendor = Vendor::where('id', (int) $payload['vendor_id'])->lockForUpdate()->firstOrFail();
            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Cannot create bill for inactive vendor '{$vendor->company_name}'.");
            }

            $dupKey = SupplierInvoice::normalizeDuplicateKey($vendor->id, (string) $payload['vendor_invoice_number']);
            if (SupplierInvoice::where('active_duplicate_key', $dupKey)->exists()) {
                throw new InvalidArgumentException(
                    "Duplicate vendor invoice number '{$payload['vendor_invoice_number']}' already exists for vendor '{$vendor->company_name}'."
                );
            }

            $built = $this->validateAndMatch($vendor, $payload);

            $invoiceNumber = DocumentSequenceService::nextSupplierInvoiceNumber();
            $needsApproval = $built['variance_exceeds_tolerance'];

            $bill = SupplierInvoice::create([
                'invoice_number' => $invoiceNumber,
                'vendor_id' => $vendor->id,
                'purchase_order_id' => $built['purchase_order_id'],
                'vendor_invoice_number' => trim((string) $payload['vendor_invoice_number']),
                'active_duplicate_key' => $dupKey,
                'bill_type' => $built['bill_type'],
                'status' => $needsApproval ? 'pending_approval' : 'draft',
                'match_status' => $built['match_status'],
                'invoice_date' => $built['invoice_date'],
                'due_date' => $built['due_date'],
                'received_date' => $built['received_date'],
                'payment_terms_snapshot' => $vendor->payment_terms ?: 'net_30',
                'subtotal' => $built['subtotal'],
                'shipping_amount' => $built['shipping_amount'],
                'other_charges' => $built['other_charges'],
                'matched_grni_amount' => $built['matched_grni_amount'],
                'variance_amount' => $built['variance_amount'],
                'total_amount' => $built['total_amount'],
                'paid_amount' => 0.00,
                'credited_amount' => 0.00,
                'variance_exceeds_tolerance' => $needsApproval,
                'discrepancy_summary' => $built['discrepancy_summary'],
                'created_by_user_id' => $actor->id,
                'notes' => $payload['notes'] ?? null,
            ]);

            foreach ($built['items'] as $lineData) {
                $bill->items()->create($lineData);
            }

            AuditLog::log(
                $actor,
                'supplier_invoice.created',
                'SupplierInvoice',
                $bill->id,
                "Created supplier bill {$bill->invoice_number} (Ref: {$bill->vendor_invoice_number}, Total: ৳{$bill->total_amount}, Match: {$bill->match_status}).",
                null,
                $bill->toArray()
            );

            if ($autoPost && !$needsApproval) {
                return $this->post($bill, $actor);
            }

            return $bill->fresh(['vendor', 'purchaseOrder', 'items.goodsReceipt', 'items.purchaseOrderItem']);
        });
    }

    public function updateDraft(SupplierInvoice $bill, array $payload, User $actor): SupplierInvoice
    {
        return DB::transaction(function () use ($bill, $payload, $actor) {
            $lockedBill = SupplierInvoice::where('id', $bill->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedBill->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$lockedBill->invoice_number} is '{$lockedBill->status}' and immutable."
                );
            }

            $vendorId = (int) ($payload['vendor_id'] ?? $lockedBill->vendor_id);
            $vendor = Vendor::where('id', $vendorId)->lockForUpdate()->firstOrFail();
            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Cannot assign bill to inactive vendor '{$vendor->company_name}'.");
            }

            $vendorRef = (string) ($payload['vendor_invoice_number'] ?? $lockedBill->vendor_invoice_number);
            $dupKey = SupplierInvoice::normalizeDuplicateKey($vendor->id, $vendorRef);
            $duplicateExists = SupplierInvoice::where('active_duplicate_key', $dupKey)
                ->where('id', '!=', $lockedBill->id)
                ->exists();
            if ($duplicateExists) {
                throw new InvalidArgumentException(
                    "Duplicate vendor invoice number '{$vendorRef}' already exists for vendor '{$vendor->company_name}'."
                );
            }

            $oldValues = $lockedBill->load('items')->toArray();
            $built = $this->validateAndMatch($vendor, $payload);
            $needsApproval = $built['variance_exceeds_tolerance'];

            $lockedBill->update([
                'vendor_id' => $vendor->id,
                'purchase_order_id' => $built['purchase_order_id'],
                'vendor_invoice_number' => trim($vendorRef),
                'active_duplicate_key' => $dupKey,
                'bill_type' => $built['bill_type'],
                'status' => $needsApproval ? 'pending_approval' : 'draft',
                'match_status' => $built['match_status'],
                'approved_by_user_id' => null,
                'approved_at' => null,
                'invoice_date' => $built['invoice_date'],
                'due_date' => $built['due_date'],
                'received_date' => $built['received_date'],
                'payment_terms_snapshot' => $vendor->payment_terms ?: 'net_30',
                'subtotal' => $built['subtotal'],
                'shipping_amount' => $built['shipping_amount'],
                'other_charges' => $built['other_charges'],
                'matched_grni_amount' => $built['matched_grni_amount'],
                'variance_amount' => $built['variance_amount'],
                'total_amount' => $built['total_amount'],
                'variance_exceeds_tolerance' => $needsApproval,
                'discrepancy_summary' => $built['discrepancy_summary'],
                'notes' => array_key_exists('notes', $payload) ? $payload['notes'] : $lockedBill->notes,
            ]);

            $lockedBill->items()->delete();
            foreach ($built['items'] as $lineData) {
                $lockedBill->items()->create($lineData);
            }

            AuditLog::log(
                $actor,
                'supplier_invoice.updated',
                'SupplierInvoice',
                $lockedBill->id,
                "Updated supplier bill {$lockedBill->invoice_number} (Total: ৳{$lockedBill->total_amount}, Match: {$lockedBill->match_status}).",
                $oldValues,
                $lockedBill->fresh('items')->toArray()
            );

            return $lockedBill->fresh(['vendor', 'purchaseOrder', 'items.goodsReceipt', 'items.purchaseOrderItem']);
        });
    }

    public function approveVariance(SupplierInvoice $bill, User $actor, ?string $notes = null): SupplierInvoice
    {
        return DB::transaction(function () use ($bill, $actor, $notes) {
            $lockedBill = SupplierInvoice::where('id', $bill->id)->lockForUpdate()->firstOrFail();

            if ($lockedBill->status !== 'pending_approval' || $lockedBill->match_status !== 'variance_pending_approval') {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$lockedBill->invoice_number} is not awaiting variance approval (status: {$lockedBill->status}, match: {$lockedBill->match_status})."
                );
            }

            $isSelfApproval = (int) $lockedBill->created_by_user_id === (int) $actor->id;
            if ($isSelfApproval && !$actor->isSuperAdmin()) {
                throw new InvalidArgumentException(
                    'Segregation of duties violation: bill creator cannot self-approve a price variance exception.'
                );
            }

            $lockedBill->update([
                'match_status' => 'variance_approved',
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
                'notes' => $notes ? trim(($lockedBill->notes ? $lockedBill->notes . "\n" : '') . "[Variance Approved]: {$notes}") : $lockedBill->notes,
            ]);

            $overrideTag = $isSelfApproval ? ' [Super Admin self-approval override]' : '';
            AuditLog::log(
                $actor,
                'supplier_invoice.variance_approved',
                'SupplierInvoice',
                $lockedBill->id,
                "Approved three-way match variance (৳{$lockedBill->variance_amount}) for {$lockedBill->invoice_number}.{$overrideTag}"
            );

            return $lockedBill->fresh(['vendor', 'purchaseOrder', 'items', 'approvedByUser']);
        });
    }

    public function post(SupplierInvoice $bill, User $actor): SupplierInvoice
    {
        return DB::transaction(function () use ($bill, $actor) {
            // 1. Lock Vendor + Bill cleanly (strict lock ordering: Vendor -> Bill)
            $billPre = SupplierInvoice::findOrFail($bill->id);
            $vendor = Vendor::where('id', $billPre->vendor_id)->lockForUpdate()->firstOrFail();
            $lockedBill = SupplierInvoice::where('id', $billPre->id)->lockForUpdate()->with('items')->firstOrFail();

            if (!in_array($lockedBill->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$lockedBill->invoice_number} cannot be posted from status '{$lockedBill->status}'."
                );
            }

            if ($lockedBill->variance_exceeds_tolerance && $lockedBill->match_status !== 'variance_approved') {
                throw new InvalidArgumentException(
                    "Three-way match variance on {$lockedBill->invoice_number} exceeds policy tolerance and requires variance approval before posting."
                );
            }

            if ($vendor->status !== 'active') {
                throw new InvalidArgumentException("Cannot post bill for inactive vendor '{$vendor->company_name}'.");
            }

            if ($lockedBill->items->isEmpty() && $lockedBill->bill_type !== 'freight_only') {
                throw new InvalidArgumentException("Supplier Invoice {$lockedBill->invoice_number} has no line items.");
            }

            // 2. Lock & consume GRN item billable quantities deterministically (sorted by id ASC)
            if ($lockedBill->bill_type === 'grn_matched') {
                $grnIds = $lockedBill->items->pluck('goods_receipt_id')->filter()->unique()->sort()->values()->all();
                $grnItemIds = $lockedBill->items->pluck('goods_receipt_item_id')->filter()->unique()->sort()->values()->all();

                $lockedGrns = GoodsReceipt::whereIn('id', $grnIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $lockedGrnItems = GoodsReceiptItem::whereIn('id', $grnItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $poIds = $lockedGrns->pluck('purchase_order_id')->filter()->unique()->sort()->values()->all();
                $lockedPos = PurchaseOrder::whereIn('id', $poIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($lockedBill->items as $line) {
                    $grnItem = $lockedGrnItems->get($line->goods_receipt_item_id);
                    $grn = $grnItem ? $lockedGrns->get($grnItem->goods_receipt_id) : null;
                    $po = $grn ? $lockedPos->get($grn->purchase_order_id) : null;

                    if (!$grnItem || !$grn || $grn->status !== 'posted') {
                        throw new InvalidArgumentException(
                            "Matched Goods Receipt for line '{$line->description}' is missing or has been reversed."
                        );
                    }
                    if ((int) $grn->vendor_id !== (int) $vendor->id) {
                        throw new InvalidArgumentException("GRN #{$grn->receipt_number} belongs to a different vendor.");
                    }
                    if (!$po || in_array($po->status, ['draft', 'submitted', 'cancelled'], true)) {
                        throw new InvalidArgumentException("Parent Purchase Order for GRN #{$grn->receipt_number} is not active for billing.");
                    }

                    $eligible = $grnItem->remaining_billable_quantity;
                    if ((int) $line->quantity > $eligible) {
                        throw new InvalidArgumentException(
                            "Cannot bill {$line->quantity} unit(s) against GRN #{$grn->receipt_number} line #{$grnItem->id}; remaining billable quantity is {$eligible}."
                        );
                    }

                    $grnItem->increment('quantity_billed', (int) $line->quantity);
                }
            }

            $lockedBill->update([
                'status' => 'posted',
                'posted_by_user_id' => $actor->id,
                'posted_at' => now(),
            ]);

            $journalEntry = AccountingService::postSupplierInvoice($lockedBill);

            $lockedBill->update([
                'journal_entry_id' => $journalEntry->id,
            ]);

            AuditLog::log(
                $actor,
                'supplier_invoice.posted',
                'SupplierInvoice',
                $lockedBill->id,
                "Posted Supplier Invoice {$lockedBill->invoice_number} (Total: ৳{$lockedBill->total_amount}, GRNI cleared: ৳{$lockedBill->matched_grni_amount}, JE: {$journalEntry->entry_number})."
            );

            return $lockedBill->fresh(['vendor', 'purchaseOrder', 'items.goodsReceipt', 'items.purchaseOrderItem', 'journalEntry.lines.account']);
        });
    }

    public function cancel(SupplierInvoice $bill, User $actor, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($bill, $actor, $reason) {
            $lockedBill = SupplierInvoice::where('id', $bill->id)->lockForUpdate()->firstOrFail();

            if (!in_array($lockedBill->status, ['draft', 'pending_approval'], true)) {
                throw new InvalidArgumentException(
                    "Only draft or pending-approval Supplier Invoices can be cancelled; use reversal for posted bills."
                );
            }

            $lockedBill->update([
                'status' => 'cancelled',
                'active_duplicate_key' => null,
                'cancelled_by_user_id' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            AuditLog::log(
                $actor,
                'supplier_invoice.cancelled',
                'SupplierInvoice',
                $lockedBill->id,
                "Cancelled unposted Supplier Invoice {$lockedBill->invoice_number}. Reason: {$reason}"
            );

            return $lockedBill->fresh(['vendor', 'items']);
        });
    }

    public function reverse(SupplierInvoice $bill, User $actor, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($bill, $actor, $reason) {
            $lockedBill = SupplierInvoice::where('id', $bill->id)->lockForUpdate()->with('items')->firstOrFail();

            if ($lockedBill->status !== 'posted') {
                throw new InvalidArgumentException(
                    "Only posted Supplier Invoices with zero settlements can be reversed (current status: {$lockedBill->status})."
                );
            }

            if ((float) $lockedBill->paid_amount > 0 || (float) $lockedBill->credited_amount > 0 || (float) $lockedBill->debit_adjustment_amount > 0) {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$lockedBill->invoice_number} has recorded payments or adjustments and cannot be reversed directly."
                );
            }

            if ($lockedBill->purchaseReturns()->whereIn('status', ['dispatched', 'settled'])->exists()
                || $lockedBill->supplierAdjustments()->where('status', 'posted')->exists()
            ) {
                throw new InvalidArgumentException(
                    "Supplier Invoice {$lockedBill->invoice_number} has posted returns or supplier adjustments and cannot be reversed directly."
                );
            }

            // Restore GRN billed quantities under deterministic lock order
            if ($lockedBill->bill_type === 'grn_matched') {
                $grnItemIds = $lockedBill->items->pluck('goods_receipt_item_id')->filter()->unique()->sort()->values()->all();
                $lockedGrnItems = GoodsReceiptItem::whereIn('id', $grnItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($lockedBill->items as $line) {
                    $grnItem = $lockedGrnItems->get($line->goods_receipt_item_id);
                    if ($grnItem) {
                        $decrementBy = min((int) $line->quantity, (int) $grnItem->quantity_billed);
                        if ($decrementBy > 0) {
                            $grnItem->decrement('quantity_billed', $decrementBy);
                        }
                    }
                }
            }

            $revJe = null;
            $origJe = $lockedBill->journal_entry_id
                ? JournalEntry::find($lockedBill->journal_entry_id)
                : JournalEntry::where('reference_type', 'SupplierInvoice')->where('reference_id', $lockedBill->id)->first();

            if ($origJe && !$origJe->is_reversed) {
                $revJe = AccountingService::reverseJournalEntry(
                    $origJe,
                    "Supplier Invoice reversal {$lockedBill->invoice_number}: {$reason}",
                    $actor->id
                );
            }

            $lockedBill->update([
                'status' => 'reversed',
                'active_duplicate_key' => null,
                'reversed_by_user_id' => $actor->id,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
                'reversal_journal_entry_id' => $revJe?->id,
            ]);

            AuditLog::log(
                $actor,
                'supplier_invoice.reversed',
                'SupplierInvoice',
                $lockedBill->id,
                "Reversed posted Supplier Invoice {$lockedBill->invoice_number} (Reversal JE: {$revJe?->entry_number}). Reason: {$reason}"
            );

            return $lockedBill->fresh(['vendor', 'purchaseOrder', 'items', 'journalEntry', 'reversalJournalEntry']);
        });
    }

    /**
     * Execute three-way matching (PO <-> GRN <-> BILL) and compute bill totals & tolerances.
     */
    private function validateAndMatch(Vendor $vendor, array $payload): array
    {
        $billType = (string) ($payload['bill_type'] ?? 'grn_matched');
        $invoiceDate = Carbon::parse($payload['invoice_date'])->toDateString();
        $receivedDate = !empty($payload['received_date']) ? Carbon::parse($payload['received_date'])->toDateString() : now()->toDateString();

        $dueDate = !empty($payload['due_date'])
            ? Carbon::parse($payload['due_date'])->toDateString()
            : $this->computeDueDate($invoiceDate, $vendor->payment_terms ?: 'net_30');

        if ($dueDate < $invoiceDate) {
            throw new InvalidArgumentException('Due date must be on or after the invoice date.');
        }

        $headerPoId = !empty($payload['purchase_order_id']) ? (int) $payload['purchase_order_id'] : null;
        if ($headerPoId) {
            $headerPo = PurchaseOrder::where('id', $headerPoId)->lockForUpdate()->firstOrFail();
            if ((int) $headerPo->vendor_id !== (int) $vendor->id) {
                throw new InvalidArgumentException("Purchase Order #{$headerPo->po_number} does not belong to vendor '{$vendor->company_name}'.");
            }
            if (in_array($headerPo->status, ['draft', 'submitted', 'cancelled'], true)) {
                throw new InvalidArgumentException("Purchase Order #{$headerPo->po_number} in status '{$headerPo->status}' cannot be billed.");
            }
        }

        $shipping = round((float) ($payload['shipping_amount'] ?? 0), 2);
        $otherCharges = round((float) ($payload['other_charges'] ?? 0), 2);
        $rawItems = $payload['items'] ?? [];

        if ($billType === 'grn_matched') {
            return $this->matchGrnItems($vendor, $headerPoId, $invoiceDate, $dueDate, $receivedDate, $shipping, $otherCharges, $rawItems);
        }

        if ($billType === 'freight_only') {
            $subtotal = 0.00;
            $builtLines = [];
            foreach ($rawItems as $line) {
                $qty = max(1, (int) ($line['quantity'] ?? 1));
                $unitCost = round((float) ($line['unit_cost'] ?? 0), 2);
                $lineTotal = round($qty * $unitCost, 2);
                $subtotal = round($subtotal + $lineTotal, 2);
                $builtLines[] = [
                    'purchase_order_id' => $headerPoId,
                    'description' => trim((string) ($line['description'] ?? 'Procurement Freight / Logistics Charge')),
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'matched_grni_amount' => 0.00,
                    'variance_amount' => 0.00,
                    'line_total' => $lineTotal,
                ];
            }
            $totalAmount = round($subtotal + $shipping + $otherCharges, 2);
            if ($totalAmount <= 0) {
                throw new InvalidArgumentException('Freight-only bill total amount must be greater than zero.');
            }

            return [
                'bill_type' => 'freight_only',
                'purchase_order_id' => $headerPoId,
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'received_date' => $receivedDate,
                'subtotal' => $subtotal,
                'shipping_amount' => $shipping,
                'other_charges' => $otherCharges,
                'matched_grni_amount' => 0.00,
                'variance_amount' => 0.00,
                'total_amount' => $totalAmount,
                'match_status' => 'unmatched',
                'variance_exceeds_tolerance' => false,
                'discrepancy_summary' => null,
                'items' => $builtLines,
            ];
        }

        // direct_service
        if (empty($rawItems)) {
            throw new InvalidArgumentException('Direct service bills require at least one expense line item.');
        }

        $subtotal = 0.00;
        $builtLines = [];
        $coaIds = collect($rawItems)->pluck('expense_coa_id')->filter()->unique()->all();
        $validCoas = ChartOfAccount::whereIn('id', $coaIds)
            ->whereIn('account_type', ['expense', 'cogs'])
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        foreach ($rawItems as $line) {
            $coaId = !empty($line['expense_coa_id']) ? (int) $line['expense_coa_id'] : null;
            if ($coaId !== null && !in_array($coaId, $validCoas, true)) {
                throw new InvalidArgumentException("Expense account #{$coaId} must be an active expense or COGS account.");
            }
            $qty = max(1, (int) ($line['quantity'] ?? 1));
            $unitCost = round((float) ($line['unit_cost'] ?? 0), 2);
            $lineTotal = round($qty * $unitCost, 2);
            if ($lineTotal <= 0) {
                throw new InvalidArgumentException('Each direct service line total must be greater than zero.');
            }
            $subtotal = round($subtotal + $lineTotal, 2);
            $builtLines[] = [
                'purchase_order_id' => $headerPoId,
                'expense_coa_id' => $coaId,
                'description' => trim((string) ($line['description'] ?? 'Direct Vendor Service')),
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'matched_grni_amount' => 0.00,
                'variance_amount' => 0.00,
                'line_total' => $lineTotal,
            ];
        }

        return [
            'bill_type' => 'direct_service',
            'purchase_order_id' => $headerPoId,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'received_date' => $receivedDate,
            'subtotal' => $subtotal,
            'shipping_amount' => $shipping,
            'other_charges' => $otherCharges,
            'matched_grni_amount' => 0.00,
            'variance_amount' => 0.00,
            'total_amount' => round($subtotal + $shipping + $otherCharges, 2),
            'match_status' => 'unmatched',
            'variance_exceeds_tolerance' => false,
            'discrepancy_summary' => null,
            'items' => $builtLines,
        ];
    }

    private function matchGrnItems(
        Vendor $vendor,
        ?int $headerPoId,
        string $invoiceDate,
        string $dueDate,
        string $receivedDate,
        float $shipping,
        float $otherCharges,
        array $rawItems
    ): array {
        if (empty($rawItems)) {
            throw new InvalidArgumentException('GRN-matched bills require at least one Goods Receipt line.');
        }

        $grnItemIds = [];
        foreach ($rawItems as $line) {
            $grnItemId = (int) ($line['goods_receipt_item_id'] ?? 0);
            if ($grnItemId <= 0) {
                throw new InvalidArgumentException('Each matched invoice line must reference a valid goods_receipt_item_id.');
            }
            if (in_array($grnItemId, $grnItemIds, true)) {
                throw new InvalidArgumentException(
                    "Duplicate goods_receipt_item_id #{$grnItemId} in the same bill; combine quantities into one line."
                );
            }
            $grnItemIds[] = $grnItemId;
        }

        sort($grnItemIds);
        $grnItems = GoodsReceiptItem::whereIn('id', $grnItemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $grnIds = $grnItems->pluck('goods_receipt_id')->unique()->sort()->values()->all();
        $grns = GoodsReceipt::whereIn('id', $grnIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $poItemIds = $grnItems->pluck('purchase_order_item_id')->unique()->sort()->values()->all();
        $poItems = PurchaseOrderItem::whereIn('id', $poItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $poIds = $grns->pluck('purchase_order_id')->unique()->sort()->values()->all();
        $pos = PurchaseOrder::whereIn('id', $poIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $subtotal = 0.00;
        $totalMatchedGrni = 0.00;
        $totalVariance = 0.00;
        $builtLines = [];
        $discrepancies = [];
        $inferredPoIds = [];

        foreach ($rawItems as $line) {
            $grnItemId = (int) $line['goods_receipt_item_id'];
            /** @var GoodsReceiptItem|null $grnItem */
            $grnItem = $grnItems->get($grnItemId);
            if (!$grnItem) {
                throw new InvalidArgumentException("Goods Receipt Item #{$grnItemId} not found.");
            }

            /** @var GoodsReceipt|null $grn */
            $grn = $grns->get($grnItem->goods_receipt_id);
            /** @var PurchaseOrderItem|null $poItem */
            $poItem = $poItems->get($grnItem->purchase_order_item_id);
            /** @var PurchaseOrder|null $po */
            $po = $grn ? $pos->get($grn->purchase_order_id) : null;

            if (!$grn || $grn->status !== 'posted') {
                throw new InvalidArgumentException("Goods Receipt for line #{$grnItemId} has been reversed and cannot be billed.");
            }
            if ((int) $grn->vendor_id !== (int) $vendor->id) {
                throw new InvalidArgumentException("Goods Receipt #{$grn->receipt_number} belongs to a different vendor.");
            }
            if (!$po || !$poItem || in_array($po->status, ['draft', 'submitted', 'cancelled'], true)) {
                throw new InvalidArgumentException("Purchase Order for GRN #{$grn->receipt_number} is cancelled or unapproved.");
            }
            if ($headerPoId !== null && (int) $po->id !== $headerPoId) {
                throw new InvalidArgumentException(
                    "GRN #{$grn->receipt_number} belongs to PO #{$po->po_number}, which does not match selected PO."
                );
            }

            $inferredPoIds[$po->id] = true;

            $qty = (int) ($line['quantity'] ?? 0);
            if ($qty <= 0) {
                throw new InvalidArgumentException("Billed quantity for SKU '{$poItem->sku}' must be greater than zero.");
            }

            $eligibleQty = $grnItem->remaining_billable_quantity;
            if ($qty > $eligibleQty) {
                throw new InvalidArgumentException(
                    "Overbilling blocked: requested {$qty} unit(s) for '{$poItem->sku}' on GRN #{$grn->receipt_number}, but only {$eligibleQty} accepted unbilled unit(s) remain."
                );
            }

            $billedUnitCost = round((float) ($line['unit_cost'] ?? $grnItem->unit_cost), 2);
            if ($billedUnitCost < 0) {
                throw new InvalidArgumentException('Billed unit cost cannot be negative.');
            }

            $grnUnitCost = round((float) $grnItem->unit_cost, 2);
            $poUnitCost = round((float) $poItem->unit_cost, 2);

            $lineTotal = round($qty * $billedUnitCost, 2);
            $matchedGrniLine = round($qty * $grnUnitCost, 2);
            $lineVariance = round($lineTotal - $matchedGrniLine, 2);

            $subtotal = round($subtotal + $lineTotal, 2);
            $totalMatchedGrni = round($totalMatchedGrni + $matchedGrniLine, 2);
            $totalVariance = round($totalVariance + $lineVariance, 2);

            if (abs($lineVariance) > 0.001) {
                $discrepancies[] = [
                    'grn_number' => $grn->receipt_number,
                    'po_number' => $po->po_number,
                    'sku' => $poItem->sku,
                    'quantity' => $qty,
                    'po_unit_cost' => $poUnitCost,
                    'grn_unit_cost' => $grnUnitCost,
                    'billed_unit_cost' => $billedUnitCost,
                    'variance_amount' => $lineVariance,
                ];
            }

            $builtLines[] = [
                'purchase_order_id' => $po->id,
                'purchase_order_item_id' => $poItem->id,
                'goods_receipt_id' => $grn->id,
                'goods_receipt_item_id' => $grnItem->id,
                'product_id' => $grnItem->product_id,
                'variant_id' => $grnItem->variant_id,
                'description' => trim((string) ($line['description'] ?? $poItem->product_name)),
                'sku' => $poItem->sku,
                'quantity' => $qty,
                'unit_cost' => $billedUnitCost,
                'po_unit_cost_snapshot' => $poUnitCost,
                'grn_unit_cost_snapshot' => $grnUnitCost,
                'matched_grni_amount' => $matchedGrniLine,
                'variance_amount' => $lineVariance,
                'line_total' => $lineTotal,
            ];
        }

        $pctTol = (float) Setting::get('p2p_price_variance_percent_tolerance', 2.0);
        $amtTol = (float) Setting::get('p2p_price_variance_amount_tolerance', 500.0);

        $absVariance = abs($totalVariance);
        $variancePct = $totalMatchedGrni > 0
            ? round(($absVariance / $totalMatchedGrni) * 100, 4)
            : ($absVariance > 0 ? 100.0 : 0.0);

        $exceedsTolerance = $absVariance > 0.001 && ($absVariance > $amtTol || $variancePct > $pctTol);

        $matchStatus = 'matched';
        if ($exceedsTolerance) {
            $matchStatus = 'variance_pending_approval';
        } elseif ($absVariance > 0.001) {
            $matchStatus = 'matched_within_tolerance';
        }

        $resolvedPoId = $headerPoId ?? (count($inferredPoIds) === 1 ? (int) array_key_first($inferredPoIds) : null);

        return [
            'bill_type' => 'grn_matched',
            'purchase_order_id' => $resolvedPoId,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'received_date' => $receivedDate,
            'subtotal' => $subtotal,
            'shipping_amount' => $shipping,
            'other_charges' => $otherCharges,
            'matched_grni_amount' => $totalMatchedGrni,
            'variance_amount' => $totalVariance,
            'total_amount' => round($subtotal + $shipping + $otherCharges, 2),
            'match_status' => $matchStatus,
            'variance_exceeds_tolerance' => $exceedsTolerance,
            'discrepancy_summary' => !empty($discrepancies) ? [
                'percent_tolerance' => $pctTol,
                'amount_tolerance' => $amtTol,
                'actual_variance_percent' => $variancePct,
                'actual_variance_amount' => $totalVariance,
                'lines' => $discrepancies,
            ] : null,
            'items' => $builtLines,
        ];
    }

    private function computeDueDate(string $invoiceDate, string $paymentTerms): string
    {
        $terms = strtolower(trim($paymentTerms));
        $days = match ($terms) {
            'cod', 'due_on_receipt' => 0,
            'net_7' => 7,
            'net_15' => 15,
            'net_30' => 30,
            'net_45' => 45,
            'net_60' => 60,
            'net_90' => 90,
            default => preg_match('/^net_(\d+)$/', $terms, $m) ? (int) $m[1] : 30,
        };

        return Carbon::parse($invoiceDate)->addDays($days)->toDateString();
    }
}
