<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\CourierSettlement;
use App\Models\CourierSettlementItem;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationSession;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CourierSettlementService
{
    protected AccountingService $accountingService;

    public function __construct(AccountingService $accountingService)
    {
        $this->accountingService = $accountingService;
    }

    /**
     * Legacy-compatible courier settlement entry point consolidated onto
     * the authoritative CourierSettlement + 1120/6040 engine.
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
        $referenceNumber = trim($payload['reference_number'] ?? DocumentSequenceService::nextSettlementNumber($courier));
        $bankAccountCode = $payload['bank_account_code'] ?? '1020';

        $idempotencyKey = "COURIER-SETTL-{$courier}-" . preg_replace('/[^A-Za-z0-9\-_]/', '', $referenceNumber);

        // Check if already processed
        $existingSession = ReconciliationSession::where('type', 'courier_cod')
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
            $lockedDupSession = ReconciliationSession::where('type', 'courier_cod')
                ->where('notes', 'like', "%{$idempotencyKey}%")
                ->lockForUpdate()
                ->first();

            if ($lockedDupSession) {
                return [
                    'success' => true,
                    'already_processed' => true,
                    'session' => $lockedDupSession->load('items'),
                    'message' => "Settlement statement {$referenceNumber} was already reconciled.",
                ];
            }

            $bankCoa = AccountingService::resolveChartOfAccount($bankAccountCode);
            $codCoa = AccountingService::resolveChartOfAccount('1120');
            $bankAccount = BankAccount::where('chart_of_account_id', $bankCoa->id)->first();

            $totalCod = 0.00;
            $totalCharge = 0.00;
            $totalNetRemitted = 0.00;

            $matchedCount = 0;
            $unmatchedCount = 0;
            $batchItems = [];
            $seenShipmentIds = [];

            // 1. Create authoritative CourierSettlement header
            $settlementNumber = CourierSettlement::where('settlement_number', $referenceNumber)->exists()
                ? DocumentSequenceService::nextSettlementNumber($courier)
                : $referenceNumber;

            $settlement = CourierSettlement::create([
                'settlement_number' => $settlementNumber,
                'provider' => $courier,
                'settlement_date' => $settlementDate,
                'bank_account_id' => $bankAccount?->id,
                'status' => 'reconciled',
                'reconciled_by_user_id' => $user?->id,
                'reconciled_at' => now(),
                'notes' => "Reconciled via CourierSettlementService (ref: {$referenceNumber}, key: {$idempotencyKey})",
            ]);

            // 2. Create ReconciliationSession (for API & reporting backward compatibility)
            $session = ReconciliationSession::create([
                'session_number' => 'REC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))),
                'type' => 'courier_cod',
                'bank_account_id' => $bankAccount?->id,
                'chart_of_account_id' => $codCoa->id,
                'statement_start_date' => $settlementDate,
                'statement_end_date' => $settlementDate,
                'opening_balance' => 0.00,
                'closing_balance' => 0.00,
                'status' => 'in_progress',
                'notes' => "Courier COD Remittance [{$courier}]: {$referenceNumber} (key: {$idempotencyKey}, batch: {$settlement->settlement_number})",
            ]);

            foreach ($payload['items'] as $item) {
                $cod = round((float) ($item['cod_amount'] ?? 0), 2);
                $charge = round((float) ($item['courier_charge'] ?? 0), 2);
                $net = round((float) ($item['net_remitted'] ?? ($cod - $charge)), 2);

                $totalCod += $cod;
                $totalCharge += $charge;
                $totalNetRemitted += $net;

                // Match and lock shipment
                $shipment = null;
                if (!empty($item['tracking_code'])) {
                    $shipment = Shipment::where('tracking_code', $item['tracking_code'])->lockForUpdate()->first();
                }
                if (!$shipment && !empty($item['consignment_id'])) {
                    $shipment = Shipment::where('consignment_id', $item['consignment_id'])->lockForUpdate()->first();
                }
                if (!$shipment && !empty($item['order_number'])) {
                    $shipment = Shipment::whereHas('order', fn($q) => $q->where('order_number', $item['order_number']))->lockForUpdate()->first();
                }

                if ($shipment) {
                    if (isset($seenShipmentIds[$shipment->id])) {
                        throw new InvalidArgumentException("Duplicate shipment ({$shipment->consignment_id}) in settlement.");
                    }
                    $seenShipmentIds[$shipment->id] = true;

                    if ($shipment->settlement_status === 'settled') {
                        throw new InvalidArgumentException("Shipment #{$shipment->consignment_id} is already settled.");
                    }
                }

                $isMatched = $shipment !== null;
                if ($isMatched) {
                    $matchedCount++;
                    $shipment->update([
                        'courier_settlement_id' => $settlement->id,
                        'collected_amount' => $cod > 0 ? $cod : $shipment->collected_amount,
                        'remitted_amount' => $net,
                        'settlement_status' => 'settled',
                        'courier_charge' => $charge > 0 ? $charge : $shipment->courier_charge,
                        'cod_amount' => $cod > 0 ? $cod : $shipment->cod_amount,
                        'last_synced_at' => now(),
                    ]);
                    if ($shipment->order_id) {
                        $order = Order::where('id', $shipment->order_id)->lockForUpdate()->first();
                        if ($order) {
                            self::syncSettledOrderPayment(
                                $order,
                                $shipment,
                                $cod,
                                $net,
                                $courier,
                                $settlement->settlement_number,
                                $user?->id
                            );
                        }
                    }
                } else {
                    $unmatchedCount++;
                }

                CourierSettlementItem::create([
                    'courier_settlement_id' => $settlement->id,
                    'shipment_id' => $shipment?->id,
                    'order_id' => $shipment?->order_id,
                    'consignment_id' => $item['consignment_id'] ?? $shipment?->consignment_id,
                    'tracking_code' => $item['tracking_code'] ?? $shipment?->tracking_code,
                    'cod_collected' => $cod,
                    'delivery_fee' => $charge,
                    'rto_fee' => 0.00,
                    'cod_fee' => 0.00,
                    'other_fee' => 0.00,
                    'net_payout' => $net,
                    'status' => $isMatched ? 'matched' : 'unmatched',
                ]);

                ReconciliationItem::create([
                    'reconciliation_session_id' => $session->id,
                    'item_type' => 'statement_line',
                    'transaction_date' => $settlementDate,
                    'reference_number' => $item['tracking_code'] ?? $item['consignment_id'] ?? $item['order_number'] ?? 'N/A',
                    'description' => "Courier settlement {$settlement->settlement_number} ({$courier})",
                    'amount' => $net,
                    'direction' => 'credit',
                    'status' => $isMatched ? 'matched' : 'unmatched',
                    'notes' => "COD: ৳{$cod}, Courier Charge: ৳{$charge}, Net Remitted: ৳{$net}",
                ]);
            }

            $expectedPayout = round($totalCod - $totalCharge, 2);
            $settlement->update([
                'total_cod_collected' => round($totalCod, 2),
                'delivery_fees' => round($totalCharge, 2),
                'expected_payout' => $expectedPayout,
                'actual_payout' => round($totalNetRemitted, 2),
                'variance' => round($expectedPayout - $totalNetRemitted, 2),
            ]);

            // 3. Post single authoritative GL entry (1020 Bank + 6040 Courier Expense vs 1120 COD Clearing)
            $journalEntry = AccountingService::postCourierSettlementBatch($settlement, $bankAccount?->id);
            if ($journalEntry) {
                $settlement->update(['journal_entry_id' => $journalEntry->id]);
            }

            // 4. Finalize Session
            $session->update([
                'status' => 'reconciled',
                'closing_balance' => round($totalNetRemitted, 2),
                'total_matched_credits' => round($totalNetRemitted, 2),
                'total_matched_debits' => round($totalCod, 2),
                'reconciled_at' => now(),
                'reconciled_by_user_id' => $user?->id,
            ]);

            return [
                'success' => true,
                'session' => $session->fresh('items'),
                'courier_settlement' => $settlement->fresh('items'),
                'journal_entry' => $journalEntry,
                'summary' => [
                    'total_cod' => round($totalCod, 2),
                    'total_courier_charges' => round($totalCharge, 2),
                    'net_remitted_bank' => round($totalNetRemitted, 2),
                    'matched_shipments' => $matchedCount,
                    'unmatched_shipments' => $unmatchedCount,
                ],
            ];
        });
    }

    /**
     * Synchronize a settled courier order's remittance totals, missing OrderPayment ledger
     * collection, Order.payment_status, and SalesInvoice.payment_status_snapshot atomically.
     *
     * Must be invoked inside an active DB::transaction with $order locked for update.
     */
    public static function syncSettledOrderPayment(
        Order $order,
        ?Shipment $shipment,
        float $codCollected,
        float $netPayout,
        string $provider,
        string $settlementNumber,
        ?int $userId = null
    ): void {
        $cod = round(max(0.00, $codCollected), 2);
        $net = round($netPayout, 2);

        $order->update([
            'amount_remitted_merchant' => round((float) ($order->amount_remitted_merchant ?? 0) + $net, 2),
            'amount_collected_courier' => max((float) ($order->amount_collected_courier ?? 0), $cod),
        ]);

        if ($cod <= 0 || in_array($order->order_status, ['cancelled'], true)) {
            $order->recalculatePaymentStatus();
            return;
        }

        // Determine existing completed incoming payments so partial or full COD webhooks are never double-counted
        $ledgerPaid = (float) $order->payments()
            ->where('status', 'completed')
            ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
            ->sum('amount');

        $targetCollectible = min((float) $order->effective_collectible_total, $cod);
        $delta = round(max(0.00, $targetCollectible - $ledgerPaid), 2);

        $txnRef = (string) ($shipment?->consignment_id ?: $shipment?->tracking_code ?: "{$settlementNumber}-ORD-{$order->id}");

        $duplicateTxn = OrderPayment::where('order_id', $order->id)
            ->where('status', 'completed')
            ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
            ->where('transaction_id', $txnRef)
            ->exists();

        $effectiveProvider = $provider ?: ($shipment?->provider ?: 'courier');

        if ($delta > 0 && !$duplicateTxn) {
            OrderPayment::withoutEvents(function () use ($order, $delta, $effectiveProvider, $txnRef, $settlementNumber, $userId) {
                $newTotalPaid = round((float) $order->payments()
                    ->where('status', 'completed')
                    ->whereIn('type', ['collection', 'partial_payment', 'full_payment', 'advance'])
                    ->sum('amount') + $delta, 2);

                $type = ($newTotalPaid >= (float) $order->effective_collectible_total) ? 'full_payment' : 'partial_payment';

                $order->payments()->create([
                    'payment_number' => OrderPayment::generatePaymentNumber(),
                    'payment_method' => in_array(strtolower((string) $order->payment_method), ['cash_on_delivery', 'cod'], true)
                        ? 'cash_on_delivery'
                        : ($order->payment_method ?: 'cash_on_delivery'),
                    'provider' => $effectiveProvider,
                    'transaction_id' => $txnRef,
                    'amount' => $delta,
                    'currency' => 'BDT',
                    'status' => 'completed',
                    'type' => $type,
                    'collected_at' => now(),
                    'notes' => "Courier COD settled via batch #{$settlementNumber} (Consignment #{$txnRef})",
                    'created_by_user_id' => $userId,
                ]);
            });
        }

        $order->recalculatePaymentStatus();
    }
}
