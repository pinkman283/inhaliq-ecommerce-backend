<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationSession;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CourierSettlementService
{
    protected AccountingService $accountingService;

    public function __construct(AccountingService $accountingService)
    {
        $this->accountingService = $accountingService;
    }

    /**
     * Process Courier Settlement Remittance (Steadfast, Pathao, or Paperfly)
     *
     * @param array{
     *     courier: string,
     *     settlement_date: string,
     *     reference_number: string,
     *     bank_account_code?: string,
     *     items: array<array{
     *         tracking_code?: string|null,
     *         consignment_id?: string|null,
     *         order_number?: string|null,
     *         cod_amount: float,
     *         courier_charge: float,
     *         net_remitted: float
     *     }>
     * } $payload
     * @param User|null $user
     * @return array
     */
    public function processSettlement(array $payload, ?User $user = null): array
    {
        $courier = strtolower(trim($payload['courier']));
        $settlementDate = $payload['settlement_date'] ?? now()->toDateString();
        $referenceNumber = trim($payload['reference_number'] ?? ('SETTL-' . strtoupper(bin2hex(random_bytes(4)))));
        $bankAccountCode = $payload['bank_account_code'] ?? '1020'; // Default to 1020 Bank

        $idempotencyKey = "COURIER-SETTL-{$courier}-" . preg_replace('/[^A-Za-z0-9\-_]/', '', $referenceNumber);

        // Check if already processed
        $existingSession = ReconciliationSession::where('reconciliation_type', 'courier_cod')
            ->where('notes', 'like', "%{$idempotencyKey}%")
            ->first();

        if ($existingSession) {
            return [
                'success' => true,
                'already_processed' => true,
                'session' => $existingSession->load('items'),
                'message' => "Settlement statement {$referenceNumber} was already reconciled.",
            ];
        }

        return DB::transaction(function () use ($payload, $courier, $settlementDate, $referenceNumber, $bankAccountCode, $idempotencyKey, $user) {
            $totalCod = 0.00;
            $totalCharge = 0.00;
            $totalNetRemitted = 0.00;

            $matchedCount = 0;
            $unmatchedCount = 0;
            $processedItems = [];

            // 1. Create Reconciliation Session
            $session = ReconciliationSession::create([
                'session_number' => 'REC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'reconciliation_type' => 'courier_cod',
                'period_start' => $settlementDate,
                'period_end' => $settlementDate,
                'status' => 'in_progress',
                'notes' => "Courier COD Remittance [{$courier}]: {$referenceNumber} (key: {$idempotencyKey})",
                'created_by_user_id' => $user?->id,
            ]);

            // 2. Process each item
            foreach ($payload['items'] as $item) {
                $cod = round((float) ($item['cod_amount'] ?? 0), 2);
                $charge = round((float) ($item['courier_charge'] ?? 0), 2);
                $net = round((float) ($item['net_remitted'] ?? ($cod - $charge)), 2);

                $totalCod += $cod;
                $totalCharge += $charge;
                $totalNetRemitted += $net;

                // Match shipment
                $shipment = null;
                if (!empty($item['tracking_code'])) {
                    $shipment = Shipment::where('tracking_code', $item['tracking_code'])->first();
                }
                if (!$shipment && !empty($item['consignment_id'])) {
                    $shipment = Shipment::where('consignment_id', $item['consignment_id'])->first();
                }
                if (!$shipment && !empty($item['order_number'])) {
                    $shipment = Shipment::whereHas('order', fn($q) => $q->where('order_number', $item['order_number']))->first();
                }

                $isMatched = $shipment !== null;
                if ($isMatched) {
                    $matchedCount++;
                    // Mark shipment remitted
                    $shipment->update([
                        'remitted_amount' => $net,
                        'settlement_status' => 'settled',
                        'courier_charge' => $charge > 0 ? $charge : $shipment->courier_charge,
                        'cod_amount' => $cod > 0 ? $cod : $shipment->cod_amount,
                        'last_synced_at' => now(),
                    ]);
                    if ($shipment->order) {
                        $shipment->order->update([
                            'amount_remitted_merchant' => $net,
                        ]);
                    }
                } else {
                    $unmatchedCount++;
                }

                // Record Item
                ReconciliationItem::create([
                    'reconciliation_session_id' => $session->id,
                    'line_type' => 'external_statement',
                    'reference_type' => 'Shipment',
                    'reference_id' => $shipment?->id,
                    'reference_number' => $item['tracking_code'] ?? $item['consignment_id'] ?? $item['order_number'] ?? 'N/A',
                    'transaction_date' => $settlementDate,
                    'statement_amount' => $net,
                    'ledger_amount' => $isMatched ? $cod : 0.00,
                    'discrepancy_amount' => $isMatched ? round($cod - $net - $charge, 2) : 0.00,
                    'match_status' => $isMatched ? 'matched' : 'unmatched',
                    'notes' => "COD: ৳{$cod}, Courier Charge: ৳{$charge}, Net Remitted: ৳{$net}",
                ]);
            }

            // 3. Post Double-Entry Journal Entry
            // Debit Bank Account (e.g., 1020) for net remitted amount
            // Debit Freight & Delivery Expense (6080) for courier service charges
            // Credit Courier COD Clearing (1120) for total COD collected
            $clearingCoa = ChartOfAccount::firstOrCreate(
                ['account_code' => '1120'],
                ['account_name' => 'Courier COD Clearing / In-Transit Cash', 'account_type' => 'asset', 'normal_balance' => 'debit', 'status' => 'active']
            );

            $bankCoa = ChartOfAccount::firstOrCreate(
                ['account_code' => $bankAccountCode],
                ['account_name' => 'Bank Accounts', 'account_type' => 'asset', 'normal_balance' => 'debit', 'status' => 'active']
            );

            $freightCoa = ChartOfAccount::firstOrCreate(
                ['account_code' => '6080'],
                ['account_name' => 'Shipping & Delivery Freight Expense', 'account_type' => 'expense', 'normal_balance' => 'debit', 'status' => 'active']
            );

            $journalLines = [];

            // Net money deposited to Bank
            if ($totalNetRemitted > 0) {
                $journalLines[] = [
                    'chart_of_account_id' => $bankCoa->id,
                    'account_code' => $bankAccountCode,
                    'debit' => $totalNetRemitted,
                    'credit' => 0.00,
                    'memo' => "Net courier remittance for [{$courier}] ref: {$referenceNumber}",
                ];
            }

            // Courier charges recognized as delivery expense
            if ($totalCharge > 0) {
                $journalLines[] = [
                    'chart_of_account_id' => $freightCoa->id,
                    'account_code' => '6080',
                    'debit' => $totalCharge,
                    'credit' => 0.00,
                    'memo' => "Courier delivery & COD service charges for [{$courier}] ref: {$referenceNumber}",
                ];
            }

            // Clearing the in-transit courier receivable
            if ($totalCod > 0) {
                $journalLines[] = [
                    'chart_of_account_id' => $clearingCoa->id,
                    'account_code' => '1120',
                    'debit' => 0.00,
                    'credit' => $totalCod,
                    'memo' => "Clear Courier COD Clearing for [{$courier}] ref: {$referenceNumber}",
                ];
            }

            $journalEntry = null;
            if (count($journalLines) >= 2) {
                $header = [
                    'entry_date' => $settlementDate,
                    'reference_type' => 'CourierSettlement',
                    'reference_id' => $session->id,
                    'reference_number' => $referenceNumber,
                    'narration' => "Courier COD Remittance Settlement for [{$courier}] Ref #{$referenceNumber}",
                    'idempotency_key' => $idempotencyKey,
                    'source_module' => 'COURIER_RECONCILIATION',
                    'created_by_user_id' => $user?->id,
                ];

                $journalEntry = $this->accountingService->postJournalEntry($header, $journalLines);
            }

            // 4. Finalize Session
            $session->update([
                'status' => 'reconciled',
                'statement_ending_balance' => $totalNetRemitted,
                'ledger_ending_balance' => $totalCod,
                'reconciled_balance' => $totalNetRemitted,
                'difference_amount' => 0.00,
                'completed_at' => now(),
            ]);

            return [
                'success' => true,
                'session' => $session->fresh('items'),
                'journal_entry' => $journalEntry,
                'summary' => [
                    'total_cod' => $totalCod,
                    'total_courier_charges' => $totalCharge,
                    'net_remitted_bank' => $totalNetRemitted,
                    'matched_shipments' => $matchedCount,
                    'unmatched_shipments' => $unmatchedCount,
                ],
            ];
        });
    }
}
