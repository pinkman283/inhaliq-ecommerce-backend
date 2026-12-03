<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\Vendor;
use Carbon\Carbon;

class P2PWorkbenchService
{
    public const P2P_REFERENCE_TYPES = [
        'GoodsReceipt',
        'SupplierInvoice',
        'SupplierPayment',
        'SupplierPaymentAllocation',
        'PurchaseReturn',
        'SupplierAdjustment',
    ];

    public function build(?int $vendorIdFilter = null, ?string $search = null): array
    {
        $today = Carbon::today();
        $q = trim((string) $search);
        $qLower = mb_strtolower($q);

        // 1. Authoritative Global Control GL Balances (never masked or filtered)
        $grniGl = $this->computeCoaNetBalance('2015', false);
        $apGl = $this->computeCoaNetBalance('2010', false);
        $advGl = $this->computeCoaNetBalance('1150', true);
        $claimsGl = $this->computeCoaNetBalance('1155', true);

        // Load full P2P datasets for zero-blind-spot subledger, integrity, and exception checks
        $vendors = Vendor::orderBy('company_name')->get()->keyBy('id');
        $pos = PurchaseOrder::with(['vendor', 'items'])->orderByDesc('order_date')->orderByDesc('id')->get();
        $grns = GoodsReceipt::with(['vendor', 'purchaseOrder', 'items.purchaseOrderItem', 'items.product'])->orderByDesc('received_date')->orderByDesc('id')->get();
        $bills = SupplierInvoice::with(['vendor', 'purchaseOrder', 'journalEntry', 'reversalJournalEntry'])->orderByDesc('invoice_date')->orderByDesc('id')->get();
        $payments = SupplierPayment::with(['vendor', 'purchaseOrder', 'bankAccount', 'allocations', 'journalEntry', 'reversalJournalEntry'])->orderByDesc('payment_date')->orderByDesc('id')->get();
        $allocations = SupplierPaymentAllocation::with(['vendor', 'payment', 'supplierInvoice', 'journalEntry', 'reversalJournalEntry'])->get();
        $returns = PurchaseReturn::with(['vendor', 'purchaseOrder', 'goodsReceipt', 'supplierInvoice', 'journalEntry', 'reversalJournalEntry'])->orderByDesc('return_date')->orderByDesc('id')->get();
        $adjustments = SupplierAdjustment::with(['vendor', 'purchaseOrder', 'supplierInvoice', 'purchaseReturn', 'relatedSupplierPayment', 'relatedAdjustment', 'bankAccount', 'journalEntry', 'reversalJournalEntry'])->orderByDesc('adjustment_date')->orderByDesc('id')->get();

        $postedGrnJes = JournalEntry::where('reference_type', 'GoodsReceipt')
            ->get()
            ->groupBy('reference_id');

        $p2pJournals = JournalEntry::whereIn('reference_type', self::P2P_REFERENCE_TYPES)
            ->with('lines')
            ->get();

        // 2. Global Subledger Totals
        $grniSubledger = round((float) $grns->where('status', 'posted')->sum(
            fn (GoodsReceipt $g) => $g->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost)
        ), 2);

        $apSubledger = round((float) $bills->whereIn('status', ['posted', 'partially_paid'])->sum(
            fn (SupplierInvoice $b) => $b->due_amount
        ), 2);

        $advSubledger = round((float) $payments->where('payment_type', 'advance')->where('status', 'posted')->sum(
            fn (SupplierPayment $p) => $p->unapplied_amount
        ), 2);

        $claimsSubledger = round(
            (float) $returns->whereIn('status', ['dispatched', 'settled'])->sum('unsettled_claim_amount')
            + (float) $adjustments->where('status', 'posted')->where('adjustment_type', 'debit_note')->sum('unsettled_claim_amount'),
            2
        );

        $grniDiff = round(abs($grniGl - $grniSubledger), 2);
        $apDiff = round(abs($apGl - $apSubledger), 2);
        $advDiff = round(abs($advGl - $advSubledger), 2);
        $claimsDiff = round(abs($claimsGl - $claimsSubledger), 2);

        // P2P Journal Balance Parity
        $p2pJeDebit = 0.00;
        $p2pJeCredit = 0.00;
        $unbalancedJes = [];
        foreach ($p2pJournals->where('status', 'posted') as $je) {
            $deb = round((float) $je->lines->sum('debit'), 2);
            $cred = round((float) $je->lines->sum('credit'), 2);
            $p2pJeDebit = round($p2pJeDebit + $deb, 2);
            $p2pJeCredit = round($p2pJeCredit + $cred, 2);
            if (abs($deb - $cred) >= 0.01) {
                $unbalancedJes[] = [
                    'entry_number' => $je->entry_number,
                    'difference' => round(abs($deb - $cred), 2),
                ];
            }
        }
        $p2pJeDiff = round(abs($p2pJeDebit - $p2pJeCredit), 2);

        // 3. Per-Vendor Position Subledger Aggregation + Parity Check
        $vendorPositionsAll = $vendors->map(function (Vendor $v) use ($pos, $grns, $bills, $payments, $returns, $adjustments, $today) {
            $openPoCommit = round((float) $pos->where('vendor_id', $v->id)
                ->whereIn('status', ['approved', 'partially_received'])
                ->sum(function (PurchaseOrder $po) {
                    return $po->items->sum(fn ($it) => max(0, (int) $it->quantity_ordered - (int) $it->quantity_received) * (float) $it->unit_cost);
                }), 2);

            $unbilledGrni = round((float) $grns->where('vendor_id', $v->id)
                ->where('status', 'posted')
                ->sum(fn (GoodsReceipt $g) => $g->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost)), 2);

            $vendorOpenBills = $bills->where('vendor_id', $v->id)->whereIn('status', ['posted', 'partially_paid']);
            $openApDue = round((float) $vendorOpenBills->sum('due_amount'), 2);
            $overdueAp = round((float) $vendorOpenBills->filter(
                fn (SupplierInvoice $b) => $b->due_date && Carbon::parse($b->due_date)->lt($today) && $b->due_amount > 0.009
            )->sum('due_amount'), 2);

            $unappliedAdv = round((float) $payments->where('vendor_id', $v->id)
                ->where('payment_type', 'advance')
                ->where('status', 'posted')
                ->sum('unapplied_amount'), 2);

            $openClaims = round(
                (float) $returns->where('vendor_id', $v->id)->whereIn('status', ['dispatched', 'settled'])->sum('unsettled_claim_amount')
                + (float) $adjustments->where('vendor_id', $v->id)->where('status', 'posted')->where('adjustment_type', 'debit_note')->sum('unsettled_claim_amount'),
                2
            );

            return [
                'vendor_id' => $v->id,
                'vendor_code' => $v->vendor_code,
                'vendor_name' => $v->company_name ?: $v->name,
                'status' => $v->status,
                'open_po_commitments' => $openPoCommit,
                'unbilled_grni' => $unbilledGrni,
                'open_ap_due' => $openApDue,
                'overdue_ap' => $overdueAp,
                'unapplied_advances' => $unappliedAdv,
                'open_vendor_claims' => $openClaims,
                'net_supplier_position' => round($openApDue - $unappliedAdv - $openClaims, 2),
                'href' => "/admin/vendors/{$v->id}",
            ];
        })->values();

        $vendorParityDiff = round(
            abs((float) $vendorPositionsAll->sum('open_ap_due') - $apSubledger)
            + abs((float) $vendorPositionsAll->sum('unapplied_advances') - $advSubledger)
            + abs((float) $vendorPositionsAll->sum('open_vendor_claims') - $claimsSubledger),
            2
        );

        // 4. Deep Exceptions & Integrity Audit
        $exceptions = [];
        $pushException = function (array $ex) use (&$exceptions) {
            $exceptions[] = $ex;
        };

        // 4a. GL vs Subledger Exceptions (never masked)
        if ($grniDiff >= 0.01) {
            $pushException([
                'code' => 'GL_VARIANCE_2015',
                'severity' => 'critical',
                'category' => 'gl_variance',
                'doc_type' => 'gl_account',
                'doc_id' => null,
                'doc_number' => 'COA-2015',
                'vendor_id' => null,
                'vendor_name' => 'All Vendors',
                'amount' => $grniDiff,
                'message' => "2015 GRNI control variance detected: GL ৳{$grniGl} vs Subledger ৳{$grniSubledger} (Δ৳{$grniDiff}).",
                'href' => '/admin/accounting/ledger?search=2015',
            ]);
        }
        if ($apDiff >= 0.01) {
            $pushException([
                'code' => 'GL_VARIANCE_2010',
                'severity' => 'critical',
                'category' => 'gl_variance',
                'doc_type' => 'gl_account',
                'doc_id' => null,
                'doc_number' => 'COA-2010',
                'vendor_id' => null,
                'vendor_name' => 'All Vendors',
                'amount' => $apDiff,
                'message' => "2010 Accounts Payable variance detected: GL ৳{$apGl} vs Subledger ৳{$apSubledger} (Δ৳{$apDiff}).",
                'href' => '/admin/accounting/ledger?search=2010',
            ]);
        }
        if ($advDiff >= 0.01) {
            $pushException([
                'code' => 'GL_VARIANCE_1150',
                'severity' => 'critical',
                'category' => 'gl_variance',
                'doc_type' => 'gl_account',
                'doc_id' => null,
                'doc_number' => 'COA-1150',
                'vendor_id' => null,
                'vendor_name' => 'All Vendors',
                'amount' => $advDiff,
                'message' => "1150 Supplier Advances variance detected: GL ৳{$advGl} vs Subledger ৳{$advSubledger} (Δ৳{$advDiff}).",
                'href' => '/admin/accounting/ledger?search=1150',
            ]);
        }
        if ($claimsDiff >= 0.01) {
            $pushException([
                'code' => 'GL_VARIANCE_1155',
                'severity' => 'critical',
                'category' => 'gl_variance',
                'doc_type' => 'gl_account',
                'doc_id' => null,
                'doc_number' => 'COA-1155',
                'vendor_id' => null,
                'vendor_name' => 'All Vendors',
                'amount' => $claimsDiff,
                'message' => "1155 Vendor Receivables/Claims variance detected: GL ৳{$claimsGl} vs Subledger ৳{$claimsSubledger} (Δ৳{$claimsDiff}).",
                'href' => '/admin/accounting/ledger?search=1155',
            ]);
        }
        foreach ($unbalancedJes as $ub) {
            $pushException([
                'code' => 'UNBALANCED_JE',
                'severity' => 'critical',
                'category' => 'unbalanced_je',
                'doc_type' => 'journal_entry',
                'doc_id' => null,
                'doc_number' => $ub['entry_number'],
                'vendor_id' => null,
                'vendor_name' => 'System GL',
                'amount' => $ub['difference'],
                'message' => "P2P Journal Entry {$ub['entry_number']} debit/credit mismatch of ৳{$ub['difference']}.",
                'href' => '/admin/accounting/ledger?search=' . urlencode($ub['entry_number']),
            ]);
        }

        // 4b. Quantity & Counter Integrity + Cross-Vendor / Missing JE / Approval Exceptions
        $missingJeCount = 0;
        $counterMismatchCount = 0;
        $crossVendorCount = 0;
        $statusMismatchCount = 0;
        $duplicateRefCount = 0;

        foreach ($pos as $po) {
            $vName = $po->vendor?->company_name ?: $po->vendor?->name;
            foreach ($po->items as $item) {
                if ((int) $item->quantity_received > (int) $item->quantity_ordered) {
                    $counterMismatchCount++;
                    $pushException([
                        'code' => 'PO_OVER_RECEIVED',
                        'severity' => 'critical',
                        'category' => 'counter_mismatch',
                        'doc_type' => 'purchase_order',
                        'doc_id' => $po->id,
                        'doc_number' => $po->po_number,
                        'vendor_id' => $po->vendor_id,
                        'vendor_name' => $vName,
                        'amount' => (float) $po->total_amount,
                        'message' => "{$po->po_number} item '{$item->product_name}' has received qty ({$item->quantity_received}) > ordered qty ({$item->quantity_ordered}).",
                        'href' => "/admin/purchase-orders?search=" . urlencode($po->po_number),
                    ]);
                }
            }
            if ($po->status === 'submitted') {
                $pushException([
                    'code' => 'PO_PENDING_APPROVAL',
                    'severity' => 'info',
                    'category' => 'pending_approval',
                    'doc_type' => 'purchase_order',
                    'doc_id' => $po->id,
                    'doc_number' => $po->po_number,
                    'vendor_id' => $po->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $po->total_amount,
                    'message' => "Purchase Order {$po->po_number} is awaiting approval before receiving.",
                    'href' => "/admin/purchase-orders?search=" . urlencode($po->po_number),
                ]);
            }
        }

        foreach ($grns as $grn) {
            $vName = $grn->vendor?->company_name ?: $grn->vendor?->name;
            if ($grn->purchaseOrder && (int) $grn->vendor_id !== (int) $grn->purchaseOrder->vendor_id) {
                $crossVendorCount++;
                $pushException([
                    'code' => 'GRN_CROSS_VENDOR',
                    'severity' => 'critical',
                    'category' => 'cross_vendor',
                    'doc_type' => 'goods_receipt',
                    'doc_id' => $grn->id,
                    'doc_number' => $grn->receipt_number,
                    'vendor_id' => $grn->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => 0.0,
                    'message' => "GRN {$grn->receipt_number} vendor does not match PO {$grn->purchaseOrder->po_number}.",
                    'href' => "/admin/goods-receipts?search=" . urlencode($grn->receipt_number),
                ]);
            }
            if (in_array($grn->status, ['posted', 'reversed'], true) && empty($postedGrnJes->get($grn->id))) {
                $missingJeCount++;
                $pushException([
                    'code' => 'GRN_MISSING_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'goods_receipt',
                    'doc_id' => $grn->id,
                    'doc_number' => $grn->receipt_number,
                    'vendor_id' => $grn->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => round((float) $grn->items->sum('total_cost'), 2),
                    'message' => "Posted GRN {$grn->receipt_number} is missing its corresponding Journal Entry.",
                    'href' => "/admin/goods-receipts?search=" . urlencode($grn->receipt_number),
                ]);
            }
            foreach ($grn->items as $gi) {
                if ((int) $gi->quantity_returned > (int) $gi->quantity_received
                    || (int) $gi->quantity_billed > (int) $gi->quantity_received
                    || (int) $gi->quantity_returned_billed > (int) $gi->quantity_returned
                ) {
                    $counterMismatchCount++;
                    $pushException([
                        'code' => 'GRN_COUNTER_OUT_OF_BOUNDS',
                        'severity' => 'critical',
                        'category' => 'counter_mismatch',
                        'doc_type' => 'goods_receipt',
                        'doc_id' => $grn->id,
                        'doc_number' => $grn->receipt_number,
                        'vendor_id' => $grn->vendor_id,
                        'vendor_name' => $vName,
                        'amount' => (float) $gi->total_cost,
                        'message' => "GRN {$grn->receipt_number} line #{$gi->id} quantity counters out of bounds (rec:{$gi->quantity_received}, ret:{$gi->quantity_returned}, ret_billed:{$gi->quantity_returned_billed}, billed:{$gi->quantity_billed}).",
                        'href' => "/admin/goods-receipts?search=" . urlencode($grn->receipt_number),
                    ]);
                }
            }
        }

        // Duplicate active vendor invoice keys check
        $billDupGroups = $bills->filter(fn ($b) => !empty($b->active_duplicate_key))->groupBy('active_duplicate_key')->filter(fn ($g) => $g->count() > 1);
        foreach ($billDupGroups as $dupKey => $grp) {
            $duplicateRefCount++;
            $first = $grp->first();
            $pushException([
                'code' => 'BILL_DUPLICATE_KEY',
                'severity' => 'critical',
                'category' => 'duplicate_reference',
                'doc_type' => 'supplier_invoice',
                'doc_id' => $first->id,
                'doc_number' => $first->invoice_number,
                'vendor_id' => $first->vendor_id,
                'vendor_name' => $first->vendor?->company_name ?: $first->vendor?->name,
                'amount' => (float) $first->total_amount,
                'message' => "Duplicate active supplier invoice key '{$dupKey}' across {$grp->count()} bills.",
                'href' => "/admin/supplier-invoices/{$first->id}",
            ]);
        }

        foreach ($bills as $bill) {
            $vName = $bill->vendor?->company_name ?: $bill->vendor?->name;
            if (in_array($bill->status, ['posted', 'partially_paid', 'paid', 'reversed'], true) && !$bill->journal_entry_id) {
                $missingJeCount++;
                $pushException([
                    'code' => 'BILL_MISSING_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'supplier_invoice',
                    'doc_id' => $bill->id,
                    'doc_number' => $bill->invoice_number,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $bill->total_amount,
                    'message' => "Bill {$bill->invoice_number} ({$bill->status}) is missing a posted Journal Entry.",
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ]);
            }
            if ($bill->status === 'reversed' && !$bill->reversal_journal_entry_id) {
                $missingJeCount++;
                $pushException([
                    'code' => 'BILL_MISSING_REVERSAL_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'supplier_invoice',
                    'doc_id' => $bill->id,
                    'doc_number' => $bill->invoice_number,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $bill->total_amount,
                    'message' => "Reversed Bill {$bill->invoice_number} has no reversal Journal Entry.",
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ]);
            }
            if ($bill->status === 'paid' && $bill->due_amount > 0.01) {
                $statusMismatchCount++;
                $pushException([
                    'code' => 'BILL_STATUS_BALANCE_MISMATCH',
                    'severity' => 'critical',
                    'category' => 'status_mismatch',
                    'doc_type' => 'supplier_invoice',
                    'doc_id' => $bill->id,
                    'doc_number' => $bill->invoice_number,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => $bill->due_amount,
                    'message' => "Bill {$bill->invoice_number} is marked 'paid' but still has due balance ৳{$bill->due_amount}.",
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ]);
            }
            if ($bill->status === 'pending_approval') {
                $pushException([
                    'code' => 'BILL_VARIANCE_PENDING',
                    'severity' => 'warning',
                    'category' => 'pending_approval',
                    'doc_type' => 'supplier_invoice',
                    'doc_id' => $bill->id,
                    'doc_number' => $bill->invoice_number,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $bill->total_amount,
                    'message' => "Bill {$bill->invoice_number} requires variance approval before posting AP.",
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ]);
            }
            if (in_array($bill->status, ['posted', 'partially_paid'], true)
                && $bill->due_date
                && Carbon::parse($bill->due_date)->lt($today)
                && $bill->due_amount > 0.01
            ) {
                $daysPast = (int) Carbon::parse($bill->due_date)->diffInDays($today);
                $pushException([
                    'code' => 'BILL_OVERDUE',
                    'severity' => 'warning',
                    'category' => 'overdue_bill',
                    'doc_type' => 'supplier_invoice',
                    'doc_id' => $bill->id,
                    'doc_number' => $bill->invoice_number,
                    'vendor_id' => $bill->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => $bill->due_amount,
                    'message' => "Bill {$bill->invoice_number} is {$daysPast}d past due (৳{$bill->due_amount} outstanding).",
                    'href' => "/admin/supplier-invoices/{$bill->id}",
                ]);
            }
        }

        foreach ($payments as $pay) {
            $vName = $pay->vendor?->company_name ?: $pay->vendor?->name;
            if (in_array($pay->status, ['posted', 'reversed'], true) && !$pay->journal_entry_id) {
                $missingJeCount++;
                $pushException([
                    'code' => 'PAYMENT_MISSING_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'supplier_payment',
                    'doc_id' => $pay->id,
                    'doc_number' => $pay->payment_number,
                    'vendor_id' => $pay->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $pay->amount,
                    'message' => "Posted voucher {$pay->payment_number} is missing a Journal Entry.",
                    'href' => "/admin/supplier-payments/{$pay->id}",
                ]);
            }
            if ($pay->payment_type === 'advance'
                && ((float) $pay->applied_amount + (float) $pay->refunded_amount) > ((float) $pay->amount + 0.01)
            ) {
                $counterMismatchCount++;
                $pushException([
                    'code' => 'ADVANCE_OVER_CONSUMED',
                    'severity' => 'critical',
                    'category' => 'counter_mismatch',
                    'doc_type' => 'supplier_payment',
                    'doc_id' => $pay->id,
                    'doc_number' => $pay->payment_number,
                    'vendor_id' => $pay->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $pay->amount,
                    'message' => "Advance {$pay->payment_number} applied + refunded exceeds original amount.",
                    'href' => "/admin/supplier-payments/{$pay->id}",
                ]);
            }
            if ($pay->status === 'pending_approval') {
                $pushException([
                    'code' => 'PAYMENT_PENDING_APPROVAL',
                    'severity' => 'warning',
                    'category' => 'pending_approval',
                    'doc_type' => 'supplier_payment',
                    'doc_id' => $pay->id,
                    'doc_number' => $pay->payment_number,
                    'vendor_id' => $pay->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $pay->amount,
                    'message' => "Voucher {$pay->payment_number} is pending SoD approval.",
                    'href' => "/admin/supplier-payments/{$pay->id}",
                ]);
            }
        }

        foreach ($allocations as $alloc) {
            if ((int) ($alloc->payment?->vendor_id ?? $alloc->vendor_id) !== (int) $alloc->vendor_id
                || (int) ($alloc->supplierInvoice?->vendor_id ?? $alloc->vendor_id) !== (int) $alloc->vendor_id
            ) {
                $crossVendorCount++;
                $pushException([
                    'code' => 'ALLOC_CROSS_VENDOR',
                    'severity' => 'critical',
                    'category' => 'cross_vendor',
                    'doc_type' => 'supplier_payment',
                    'doc_id' => $alloc->supplier_payment_id,
                    'doc_number' => $alloc->allocation_number,
                    'vendor_id' => $alloc->vendor_id,
                    'vendor_name' => $alloc->vendor?->company_name ?: $alloc->vendor?->name,
                    'amount' => (float) $alloc->amount,
                    'message' => "Allocation {$alloc->allocation_number} links documents across mismatched vendors.",
                    'href' => "/admin/supplier-payments/{$alloc->supplier_payment_id}",
                ]);
            }
        }

        foreach ($returns as $ret) {
            $vName = $ret->vendor?->company_name ?: $ret->vendor?->name;
            if (in_array($ret->status, ['dispatched', 'settled', 'reversed'], true) && !$ret->journal_entry_id) {
                $missingJeCount++;
                $pushException([
                    'code' => 'PRET_MISSING_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'purchase_return',
                    'doc_id' => $ret->id,
                    'doc_number' => $ret->return_number,
                    'vendor_id' => $ret->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $ret->total_vendor_credit,
                    'message' => "Dispatched Return {$ret->return_number} is missing a Journal Entry.",
                    'href' => "/admin/purchase-returns/{$ret->id}",
                ]);
            }
            if ($ret->status === 'dispatched' && (float) $ret->unsettled_claim_amount > 0.009) {
                $pushException([
                    'code' => 'PRET_OPEN_CLAIM',
                    'severity' => 'info',
                    'category' => 'open_claim',
                    'doc_type' => 'purchase_return',
                    'doc_id' => $ret->id,
                    'doc_number' => $ret->return_number,
                    'vendor_id' => $ret->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $ret->unsettled_claim_amount,
                    'message' => "Purchase Return {$ret->return_number} holds ৳{$ret->unsettled_claim_amount} open claim (1155) awaiting refund/offset.",
                    'href' => "/admin/purchase-returns/{$ret->id}",
                ]);
            }
        }

        foreach ($adjustments as $adj) {
            $vName = $adj->vendor?->company_name ?: $adj->vendor?->name;
            if (in_array($adj->status, ['posted', 'reversed'], true) && !$adj->journal_entry_id) {
                $missingJeCount++;
                $pushException([
                    'code' => 'SADJ_MISSING_JE',
                    'severity' => 'critical',
                    'category' => 'missing_je',
                    'doc_type' => 'supplier_adjustment',
                    'doc_id' => $adj->id,
                    'doc_number' => $adj->adjustment_number,
                    'vendor_id' => $adj->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $adj->amount,
                    'message' => "Posted Adjustment {$adj->adjustment_number} is missing a Journal Entry.",
                    'href' => "/admin/supplier-adjustments/{$adj->id}",
                ]);
            }
            if ($adj->status === 'pending_approval') {
                $pushException([
                    'code' => 'SADJ_PENDING_APPROVAL',
                    'severity' => 'warning',
                    'category' => 'pending_approval',
                    'doc_type' => 'supplier_adjustment',
                    'doc_id' => $adj->id,
                    'doc_number' => $adj->adjustment_number,
                    'vendor_id' => $adj->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $adj->amount,
                    'message' => "Adjustment {$adj->adjustment_number} awaits independent approval.",
                    'href' => "/admin/supplier-adjustments/{$adj->id}",
                ]);
            }
            if ($adj->status === 'posted' && $adj->adjustment_type === 'debit_note' && (float) $adj->unsettled_claim_amount > 0.009) {
                $pushException([
                    'code' => 'SADJ_OPEN_CLAIM',
                    'severity' => 'info',
                    'category' => 'open_claim',
                    'doc_type' => 'supplier_adjustment',
                    'doc_id' => $adj->id,
                    'doc_number' => $adj->adjustment_number,
                    'vendor_id' => $adj->vendor_id,
                    'vendor_name' => $vName,
                    'amount' => (float) $adj->unsettled_claim_amount,
                    'message' => "Debit Note {$adj->adjustment_number} has ৳{$adj->unsettled_claim_amount} open claim (1155).",
                    'href' => "/admin/supplier-adjustments/{$adj->id}",
                ]);
            }
        }

        // Apply optional vendor_id / search filter to workbench tables & exceptions
        $matchesFilter = function (?int $vId, array $fields) use ($vendorIdFilter, $qLower): bool {
            if ($vendorIdFilter && $vId !== null && $vId !== $vendorIdFilter) {
                return false;
            }
            if ($vendorIdFilter && $vId === null) {
                return false;
            }
            if ($qLower === '') {
                return true;
            }
            foreach ($fields as $f) {
                if ($f !== null && str_contains(mb_strtolower((string) $f), $qLower)) {
                    return true;
                }
            }
            return false;
        };

        $openPos = $pos->whereIn('status', ['draft', 'submitted', 'approved', 'partially_received'])
            ->filter(fn (PurchaseOrder $po) => $matchesFilter($po->vendor_id, [
                $po->po_number,
                $po->vendor?->company_name,
                $po->vendor?->name,
                $po->status,
            ]))
            ->map(function (PurchaseOrder $po) {
                $orderedQty = (int) $po->items->sum('quantity_ordered');
                $receivedQty = (int) $po->items->sum('quantity_received');
                $outstandingQty = max(0, $orderedQty - $receivedQty);
                $outstandingAmt = round((float) $po->items->sum(
                    fn ($it) => max(0, (int) $it->quantity_ordered - (int) $it->quantity_received) * (float) $it->unit_cost
                ), 2);
                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'vendor_id' => $po->vendor_id,
                    'vendor_name' => $po->vendor?->company_name ?: $po->vendor?->name,
                    'order_date' => $po->order_date?->toDateString(),
                    'expected_delivery_date' => $po->expected_delivery_date?->toDateString(),
                    'status' => $po->status,
                    'ordered_qty' => $orderedQty,
                    'received_qty' => $receivedQty,
                    'outstanding_qty' => $outstandingQty,
                    'total_amount' => round((float) $po->total_amount, 2),
                    'outstanding_amount' => $outstandingAmt,
                    'href' => '/admin/purchase-orders?search=' . urlencode($po->po_number),
                ];
            })
            ->values();

        $unbilledGrns = $grns->where('status', 'posted')
            ->filter(function (GoodsReceipt $g) use ($matchesFilter) {
                $remQty = (int) $g->items->sum('remaining_billable_quantity');
                return $remQty > 0 && $matchesFilter($g->vendor_id, [
                    $g->receipt_number,
                    $g->purchaseOrder?->po_number,
                    $g->vendor?->company_name,
                    $g->vendor?->name,
                ]);
            })
            ->map(function (GoodsReceipt $g) {
                $remQty = (int) $g->items->sum('remaining_billable_quantity');
                $remVal = round((float) $g->items->sum(fn ($i) => $i->remaining_billable_quantity * (float) $i->unit_cost), 2);
                return [
                    'id' => $g->id,
                    'receipt_number' => $g->receipt_number,
                    'po_number' => $g->purchaseOrder?->po_number,
                    'vendor_id' => $g->vendor_id,
                    'vendor_name' => $g->vendor?->company_name ?: $g->vendor?->name,
                    'received_date' => $g->received_date?->toDateString(),
                    'remaining_billable_qty' => $remQty,
                    'unbilled_grni_amount' => $remVal,
                    'href' => '/admin/goods-receipts?search=' . urlencode($g->receipt_number),
                ];
            })
            ->values();

        $openClaimsList = collect()
            ->merge(
                $returns->whereIn('status', ['dispatched', 'settled'])
                    ->where('unsettled_claim_amount', '>', 0)
                    ->filter(fn (PurchaseReturn $r) => $matchesFilter($r->vendor_id, [$r->return_number, $r->vendor?->company_name, $r->goodsReceipt?->receipt_number]))
                    ->map(fn (PurchaseReturn $r) => [
                        'source_type' => 'PurchaseReturn',
                        'id' => $r->id,
                        'doc_number' => $r->return_number,
                        'vendor_id' => $r->vendor_id,
                        'vendor_name' => $r->vendor?->company_name ?: $r->vendor?->name,
                        'doc_date' => $r->return_date?->toDateString(),
                        'total_amount' => round((float) $r->total_vendor_credit, 2),
                        'unsettled_claim_amount' => round((float) $r->unsettled_claim_amount, 2),
                        'status' => $r->status,
                        'href' => "/admin/purchase-returns/{$r->id}",
                    ])
            )
            ->merge(
                $adjustments->where('status', 'posted')
                    ->where('adjustment_type', 'debit_note')
                    ->where('unsettled_claim_amount', '>', 0)
                    ->filter(fn (SupplierAdjustment $a) => $matchesFilter($a->vendor_id, [$a->adjustment_number, $a->vendor?->company_name, $a->reason]))
                    ->map(fn (SupplierAdjustment $a) => [
                        'source_type' => 'SupplierAdjustment',
                        'id' => $a->id,
                        'doc_number' => $a->adjustment_number,
                        'vendor_id' => $a->vendor_id,
                        'vendor_name' => $a->vendor?->company_name ?: $a->vendor?->name,
                        'doc_date' => $a->adjustment_date?->toDateString(),
                        'total_amount' => round((float) $a->amount, 2),
                        'unsettled_claim_amount' => round((float) $a->unsettled_claim_amount, 2),
                        'status' => $a->status,
                        'href' => "/admin/supplier-adjustments/{$a->id}",
                    ])
            )
            ->values();

        $recentAdjustments = $adjustments->filter(fn (SupplierAdjustment $a) => $matchesFilter($a->vendor_id, [
            $a->adjustment_number,
            $a->adjustment_type,
            $a->category,
            $a->vendor?->company_name,
            $a->reason,
        ]))
            ->take(25)
            ->map(fn (SupplierAdjustment $a) => [
                'id' => $a->id,
                'adjustment_number' => $a->adjustment_number,
                'adjustment_type' => $a->adjustment_type,
                'category' => $a->category,
                'vendor_id' => $a->vendor_id,
                'vendor_name' => $a->vendor?->company_name ?: $a->vendor?->name,
                'adjustment_date' => $a->adjustment_date?->toDateString(),
                'amount' => round((float) $a->amount, 2),
                'unsettled_claim_amount' => round((float) $a->unsettled_claim_amount, 2),
                'status' => $a->status,
                'href' => "/admin/supplier-adjustments/{$a->id}",
            ])
            ->values();

        $filteredVendorPositions = $vendorPositionsAll->filter(function (array $vp) use ($vendorIdFilter, $qLower) {
            if ($vendorIdFilter && $vp['vendor_id'] !== $vendorIdFilter) {
                return false;
            }
            if ($qLower !== '' && !str_contains(mb_strtolower($vp['vendor_name'] . ' ' . $vp['vendor_code']), $qLower)) {
                return false;
            }
            return $vp['open_po_commitments'] > 0
                || $vp['unbilled_grni'] > 0
                || $vp['open_ap_due'] > 0
                || $vp['unapplied_advances'] > 0
                || $vp['open_vendor_claims'] > 0;
        })->values();

        $filteredExceptions = collect($exceptions)->filter(function (array $ex) use ($vendorIdFilter, $qLower) {
            if ($vendorIdFilter && $ex['vendor_id'] !== null && (int) $ex['vendor_id'] !== $vendorIdFilter) {
                return false;
            }
            if ($qLower !== '') {
                $hay = mb_strtolower(($ex['doc_number'] ?? '') . ' ' . ($ex['vendor_name'] ?? '') . ' ' . ($ex['message'] ?? '') . ' ' . ($ex['code'] ?? ''));
                if (!str_contains($hay, $qLower)) {
                    return false;
                }
            }
            return true;
        })->sortBy(fn ($ex) => match ($ex['severity']) {
            'critical' => 0,
            'warning' => 1,
            default => 2,
        })->values();

        $criticalCount = collect($exceptions)->where('severity', 'critical')->count();
        $overdueCount = $bills->filter(
            fn (SupplierInvoice $b) => in_array($b->status, ['posted', 'partially_paid'], true)
                && $b->due_date && Carbon::parse($b->due_date)->lt($today) && $b->due_amount > 0.01
        )->count();
        $pendingApprovals = $pos->where('status', 'submitted')->count()
            + $bills->where('status', 'pending_approval')->count()
            + $payments->where('status', 'pending_approval')->count()
            + $adjustments->where('status', 'pending_approval')->count();

        $isFullyReconciled = ($grniDiff < 0.01)
            && ($apDiff < 0.01)
            && ($advDiff < 0.01)
            && ($claimsDiff < 0.01)
            && ($p2pJeDiff < 0.01)
            && ($vendorParityDiff < 0.01)
            && ($missingJeCount === 0)
            && ($counterMismatchCount === 0)
            && ($crossVendorCount === 0)
            && ($statusMismatchCount === 0)
            && ($duplicateRefCount === 0);

        return [
            'success' => true,
            'summary' => [
                'open_po_count' => $openPos->count(),
                'open_po_outstanding_qty' => (int) $openPos->sum('outstanding_qty'),
                'open_po_commitment_amount' => round((float) $openPos->sum('outstanding_amount'), 2),
                'unbilled_grn_count' => $unbilledGrns->count(),
                'unbilled_grni_amount' => $grniSubledger,
                'open_bill_count' => $bills->whereIn('status', ['posted', 'partially_paid'])->count(),
                'overdue_bill_count' => $overdueCount,
                'open_ap_amount' => $apSubledger,
                'unapplied_advance_count' => $payments->where('payment_type', 'advance')->where('status', 'posted')->filter(fn ($p) => $p->unapplied_amount > 0)->count(),
                'unapplied_advance_amount' => $advSubledger,
                'open_claim_count' => $openClaimsList->count(),
                'open_claim_amount' => $claimsSubledger,
                'pending_approval_count' => $pendingApprovals,
                'exception_count' => count($exceptions),
                'critical_exception_count' => $criticalCount,
                'is_fully_reconciled' => $isFullyReconciled,
            ],
            'reconciliation' => [
                'grni_2015' => [
                    'account_code' => '2015',
                    'label' => 'Goods Received Not Invoiced (GRNI)',
                    'gl_balance' => $grniGl,
                    'subledger_balance' => $grniSubledger,
                    'difference' => $grniDiff,
                    'is_synced' => $grniDiff < 0.01,
                ],
                'ap_2010' => [
                    'account_code' => '2010',
                    'label' => 'Accounts Payable (Supplier Bills)',
                    'gl_balance' => $apGl,
                    'subledger_balance' => $apSubledger,
                    'difference' => $apDiff,
                    'is_synced' => $apDiff < 0.01,
                ],
                'advances_1150' => [
                    'account_code' => '1150',
                    'label' => 'Supplier Advances / Prepayments',
                    'gl_balance' => $advGl,
                    'subledger_balance' => $advSubledger,
                    'difference' => $advDiff,
                    'is_synced' => $advDiff < 0.01,
                ],
                'claims_1155' => [
                    'account_code' => '1155',
                    'label' => 'Vendor Receivables & Debit Claims',
                    'gl_balance' => $claimsGl,
                    'subledger_balance' => $claimsSubledger,
                    'difference' => $claimsDiff,
                    'is_synced' => $claimsDiff < 0.01,
                ],
                'p2p_journal_balance' => [
                    'label' => 'P2P Posted Journal Entries (Dr vs Cr)',
                    'total_debit' => $p2pJeDebit,
                    'total_credit' => $p2pJeCredit,
                    'difference' => $p2pJeDiff,
                    'is_synced' => $p2pJeDiff < 0.01 && count($unbalancedJes) === 0,
                ],
                'vendor_subledger_parity' => [
                    'label' => 'Vendor Position Subledger vs P2P Totals',
                    'difference' => $vendorParityDiff,
                    'is_synced' => $vendorParityDiff < 0.01,
                ],
            ],
            'integrity_checks' => [
                'missing_je_count' => $missingJeCount,
                'unbalanced_je_count' => count($unbalancedJes),
                'counter_mismatch_count' => $counterMismatchCount,
                'cross_vendor_mismatch_count' => $crossVendorCount,
                'status_balance_mismatch_count' => $statusMismatchCount,
                'duplicate_reference_count' => $duplicateRefCount,
            ],
            'exceptions' => $filteredExceptions,
            'open_pos' => $openPos,
            'unbilled_grns' => $unbilledGrns,
            'open_claims' => $openClaimsList,
            'recent_adjustments' => $recentAdjustments,
            'vendor_positions' => $filteredVendorPositions,
        ];
    }

    private function computeCoaNetBalance(string $accountCode, bool $normalDebit): float
    {
        $coa = ChartOfAccount::where('account_code', $accountCode)->first();
        if (!$coa) {
            return 0.00;
        }

        $row = JournalEntryLine::where('chart_of_account_id', $coa->id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->selectRaw('SUM(debit) as deb, SUM(credit) as cred')
            ->first();

        $deb = (float) ($row->deb ?? 0);
        $cred = (float) ($row->cred ?? 0);

        return $normalDebit ? round($deb - $cred, 2) : round($cred - $deb, 2);
    }
}
