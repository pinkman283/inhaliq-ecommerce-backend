<?php

namespace App\Services;

use App\Models\CourierSettlement;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderReturn;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\RefundAdjustment;
use App\Models\SalesInvoice;
use App\Models\Shipment;
use App\Models\SupplierAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Permission-aware unified Global Document Search across e-commerce,
 * fulfillment, accounting, and procurement entities.
 */
class GlobalDocumentSearchService
{
    public const ALL_TYPES = [
        'order',
        'sales_invoice',
        'order_payment',
        'customer_payment',
        'refund',
        'refund_adjustment',
        'order_return',
        'shipment',
        'journal_entry',
        'courier_settlement',
        'purchase_order',
        'goods_receipt',
        'supplier_invoice',
        'supplier_payment',
        'purchase_return',
        'supplier_adjustment',
        'expense',
        'lead',
    ];

    /**
     * Concrete document types queried directly in grouped (type=all) mode
     * without duplicating records via the composite "refund" filter.
     */
    private const GROUPED_BASE_TYPES = [
        'order',
        'sales_invoice',
        'order_payment',
        'customer_payment',
        'refund_adjustment',
        'order_return',
        'shipment',
        'journal_entry',
        'courier_settlement',
        'purchase_order',
        'goods_receipt',
        'supplier_invoice',
        'supplier_payment',
        'purchase_return',
        'supplier_adjustment',
        'expense',
        'lead',
    ];

    /**
     * Order-linked JournalEntry reference_type values that resolve back to an Order.
     */
    private const ORDER_LINKED_JE_TYPES = [
        'Order',
        'OrderRefund',
        'OrderCancellation',
        'OrderPayment',
        'OrderReturn',
        'RefundAdjustment',
    ];

    /**
     * Search across permitted document categories.
     *
     * @param  array{q: string, type?: string|null, per_page?: int, page?: int, date_from?: string|null, date_to?: string|null}  $filters
     */
    public function search(User $user, array $filters): array
    {
        if (!$user->isActive() || !$user->isStaffOrAdmin()) {
            throw new AccessDeniedHttpException('Unauthorized staff access.');
        }

        $queryStr = trim((string) $filters['q']);
        $requestedType = !empty($filters['type']) ? strtolower((string) $filters['type']) : 'all';
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? ($requestedType === 'all' ? 5 : 20))));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $dateFrom = !empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : null;
        $dateTo = !empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : null;

        $allowedTypes = $this->allowedTypesFor($user);

        if ($requestedType !== 'all') {
            if (!in_array($requestedType, $allowedTypes, true)) {
                throw new AccessDeniedHttpException("You do not have permission to search {$requestedType} documents.");
            }

            if ($requestedType === 'refund') {
                return $this->paginatedRefundSearch($user, $queryStr, $perPage, $page, $dateFrom, $dateTo, $allowedTypes);
            }

            return $this->paginatedSingleTypeSearch($user, $requestedType, $queryStr, $perPage, $page, $dateFrom, $dateTo, $allowedTypes);
        }

        return $this->groupedSearch($user, $queryStr, min(10, $perPage), $dateFrom, $dateTo, $allowedTypes);
    }

    /**
     * Resolve RBAC permissions in strict parity with authoritative backend destination controllers.
     *
     * @return list<string>
     */
    public function allowedTypesFor(User $user): array
    {
        if (!$user->isActive() || !$user->isStaffOrAdmin()) {
            return [];
        }

        $canOrders = $user->hasPermission('orders.view') || $user->hasPermission('orders.manage');
        $canSales = $canOrders || $user->hasPermission('finance.reports_view');
        $canAccounting = $user->hasPermission('accounting.view') || $user->hasPermission('accounting.manage');
        $canReturns = $user->hasPermission('returns.view') || $user->hasPermission('returns.manage');
        $canPo = $user->hasPermission('purchase_orders.view');
        $canGrn = $user->hasPermission('goods_receipts.view') || $user->hasPermission('goods_receipts.manage');
        $canBills = $user->hasPermission('supplier_invoices.view')
            || $user->hasPermission('supplier_invoices.manage')
            || $canAccounting;
        $canSupplierPay = $canAccounting;
        $canPurchaseReturns = $user->hasPermission('purchase_returns.view')
            || $user->hasPermission('purchase_returns.manage')
            || $canGrn
            || $canAccounting;
        $canSupplierAdj = $user->hasPermission('supplier_adjustments.view')
            || $user->hasPermission('supplier_adjustments.manage')
            || $canAccounting;
        $canExpenses = $user->hasPermission('expenses.view') || $user->hasPermission('expenses.manage');
        $canLeads = $user->hasPermission('leads.view');

        $allowed = [];
        if ($canOrders) {
            $allowed[] = 'order';
            $allowed[] = 'shipment';
        }
        if ($canSales) {
            $allowed[] = 'sales_invoice';
        }
        if ($canOrders || $canAccounting) {
            $allowed[] = 'order_payment';
        }
        if ($canAccounting) {
            $allowed[] = 'customer_payment';
            $allowed[] = 'journal_entry';
            $allowed[] = 'courier_settlement';
        }
        if ($canReturns) {
            $allowed[] = 'order_return';
        }
        if ($canOrders || $canAccounting || $canReturns) {
            $allowed[] = 'refund';
        }
        if ($canOrders || $canAccounting || $canReturns || $user->hasPermission('finance.reports_view')) {
            $allowed[] = 'refund_adjustment';
        }
        if ($canPo) {
            $allowed[] = 'purchase_order';
        }
        if ($canGrn) {
            $allowed[] = 'goods_receipt';
        }
        if ($canBills) {
            $allowed[] = 'supplier_invoice';
        }
        if ($canSupplierPay) {
            $allowed[] = 'supplier_payment';
        }
        if ($canPurchaseReturns) {
            $allowed[] = 'purchase_return';
        }
        if ($canSupplierAdj) {
            $allowed[] = 'supplier_adjustment';
        }
        if ($canExpenses) {
            $allowed[] = 'expense';
        }
        if ($canLeads) {
            $allowed[] = 'lead';
        }

        return $allowed;
    }

    private function groupedSearch(
        User $user,
        string $q,
        int $perTypeLimit,
        ?Carbon $dateFrom,
        ?Carbon $dateTo,
        array $allowedTypes
    ): array {
        $ctx = $this->buildContext($q, $allowedTypes);
        $canSeeCustomerPii = $this->canSeeCustomerPii($user);
        $canOpenOrder = in_array('order', $allowedTypes, true);

        $results = [];
        $countsByType = [];

        foreach (self::GROUPED_BASE_TYPES as $type) {
            if (!in_array($type, $allowedTypes, true)) {
                continue;
            }

            $rows = $this->queryTypeRows($type, $ctx, $perTypeLimit, 1, $dateFrom, $dateTo, $canSeeCustomerPii, $canOpenOrder, false);
            $countsByType[$type] = $rows['total'];
            foreach ($rows['items'] as $item) {
                $results[] = $item;
            }
        }

        // Rank exact document number matches first, then recency
        usort($results, function (array $a, array $b) use ($q) {
            $aExact = strcasecmp((string) $a['document_number'], $q) === 0 ? 1 : 0;
            $bExact = strcasecmp((string) $b['document_number'], $q) === 0 ? 1 : 0;
            if ($aExact !== $bExact) {
                return $bExact <=> $aExact;
            }
            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });

        return [
            'query' => $q,
            'mode' => 'grouped',
            'type' => 'all',
            'allowed_types' => $allowedTypes,
            'counts_by_type' => $countsByType,
            'results' => $results,
            'pagination' => null,
        ];
    }

    private function paginatedSingleTypeSearch(
        User $user,
        string $type,
        string $q,
        int $perPage,
        int $page,
        ?Carbon $dateFrom,
        ?Carbon $dateTo,
        array $allowedTypes
    ): array {
        $ctx = $this->buildContext($q, $allowedTypes);
        $canSeeCustomerPii = $this->canSeeCustomerPii($user);
        $canOpenOrder = in_array('order', $allowedTypes, true);

        $rows = $this->queryTypeRows($type, $ctx, $perPage, $page, $dateFrom, $dateTo, $canSeeCustomerPii, $canOpenOrder, true);

        return [
            'query' => $q,
            'mode' => 'paginated',
            'type' => $type,
            'allowed_types' => $allowedTypes,
            'counts_by_type' => [$type => $rows['total']],
            'results' => $rows['items'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $rows['total'],
                'last_page' => max(1, (int) ceil($rows['total'] / $perPage)),
            ],
        ];
    }

    /**
     * Composite refund search returning deduplicated concrete refund artifacts
     * permitted for the current user.
     */
    private function paginatedRefundSearch(
        User $user,
        string $q,
        int $perPage,
        int $page,
        ?Carbon $dateFrom,
        ?Carbon $dateTo,
        array $allowedTypes
    ): array {
        $ctx = $this->buildContext($q, $allowedTypes);
        $canOrdersOrAcct = in_array('order_payment', $allowedTypes, true);
        $canAccounting = in_array('journal_entry', $allowedTypes, true);
        $canReturns = in_array('order_return', $allowedTypes, true);
        $canOpenOrder = in_array('order', $allowedTypes, true);
        $canSeeCustomerPii = $this->canSeeCustomerPii($user);

        $combined = [];

        if ($canOrdersOrAcct) {
            $opays = $this->buildOrderPaymentQuery($ctx, $dateFrom, $dateTo, onlyRefunds: true)
                ->limit(50)
                ->get();
            foreach ($opays as $p) {
                $combined[] = $this->mapOrderPayment($p, $ctx, $canSeeCustomerPii, $canOpenOrder);
            }
        }

        if ($canReturns) {
            $rets = $this->buildOrderReturnQuery($ctx, $dateFrom, $dateTo, onlyWithRefund: true)
                ->limit(50)
                ->get();
            foreach ($rets as $r) {
                $combined[] = $this->mapOrderReturn($r, $ctx, $canSeeCustomerPii, $canOpenOrder);
            }
        }

        if (in_array('refund_adjustment', $allowedTypes, true)) {
            $adjs = $this->buildRefundAdjustmentQuery($ctx, $dateFrom, $dateTo)
                ->limit(50)
                ->get();
            foreach ($adjs as $adj) {
                $combined[] = $this->mapRefundAdjustment($adj, $ctx, $canSeeCustomerPii, $canOpenOrder);
            }
        }

        if ($canAccounting) {
            $jes = $this->buildJournalEntryQuery($ctx, $dateFrom, $dateTo, onlyOrderRefunds: true)
                ->limit(50)
                ->get();
            $jeResolution = $this->resolveOrderNumbersForJournalEntries($jes);
            foreach ($jes as $je) {
                $combined[] = $this->mapJournalEntry($je, $ctx, $jeResolution, $canOpenOrder);
            }
        }

        usort($combined, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        $total = count($combined);
        $sliced = array_slice($combined, ($page - 1) * $perPage, $perPage);

        return [
            'query' => $q,
            'mode' => 'paginated',
            'type' => 'refund',
            'allowed_types' => $allowedTypes,
            'counts_by_type' => ['refund' => $total],
            'results' => array_values($sliced),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    private function canSeeCustomerPii(User $user): bool
    {
        return $user->hasPermission('orders.view')
            || $user->hasPermission('orders.manage')
            || $user->hasPermission('returns.view')
            || $user->hasPermission('returns.manage');
    }

    /**
     * Precompute escaped LIKE patterns and permission-scoped bounded cross-document IDs.
     *
     * @param  list<string>  $allowedTypes
     */
    private function buildContext(string $rawQuery, array $allowedTypes): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rawQuery);
        $upper = strtoupper($rawQuery);
        $isNumeric = ctype_digit($rawQuery);
        $prefixMatch = [];
        $hasDocPrefix = (bool) preg_match('/^(ORD|INV|PAY|CPAY|SPAY|SADV|SPALLOC|JE|RET|RTO|ADJ|REF|PO|GRN|BILL|PRET|SADJ|EXP|SET|ST)-/i', $rawQuery, $prefixMatch);
        $docPrefixType = $hasDocPrefix ? strtoupper($prefixMatch[1]) : null;

        $prefixPattern = $escaped . '%';
        $containsPattern = '%' . $escaped . '%';
        $docPattern = $hasDocPrefix ? $prefixPattern : $containsPattern;

        $canOrders = in_array('order', $allowedTypes, true);
        $canSales = in_array('sales_invoice', $allowedTypes, true);
        $canOrderPay = in_array('order_payment', $allowedTypes, true);
        $canCustPay = in_array('customer_payment', $allowedTypes, true);
        $canShipments = in_array('shipment', $allowedTypes, true);
        $canReturns = in_array('order_return', $allowedTypes, true);
        $canAdjustments = in_array('refund_adjustment', $allowedTypes, true);
        $canJEs = in_array('journal_entry', $allowedTypes, true);
        $canLeads = in_array('lead', $allowedTypes, true);

        $hasAnyOrderLinkedAccess = $canOrders || $canSales || $canOrderPay || $canCustPay || $canShipments || $canReturns || $canAdjustments || $canJEs || $canLeads;

        $linkedOrderIds = [];

        if ($hasAnyOrderLinkedAccess) {
            // Only query document tables/columns the caller is authorized to search
            $orderLookup = Order::query()
                ->select(['id'])
                ->where(function ($q) use (
                    $rawQuery,
                    $docPattern,
                    $prefixPattern,
                    $containsPattern,
                    $isNumeric,
                    $hasDocPrefix,
                    $docPrefixType,
                    $canOrders,
                    $canSales,
                    $canOrderPay,
                    $canCustPay,
                    $canShipments,
                    $canReturns,
                    $canAdjustments
                ) {
                    if ($docPrefixType === 'ORD') {
                        $q->where('order_number', 'LIKE', $prefixPattern);
                    } elseif ($docPrefixType === 'INV' && $canSales) {
                        $q->whereHas('salesInvoices', fn ($iq) => $iq->where('invoice_number', 'LIKE', $prefixPattern));
                    } elseif ($docPrefixType === 'PAY') {
                        if ($canOrderPay) {
                            $q->whereHas('payments', fn ($pq) => $pq->where('payment_number', 'LIKE', $prefixPattern));
                        } else {
                            $q->whereRaw('1 = 0');
                        }
                    } elseif ($docPrefixType === 'CPAY') {
                        if ($canCustPay) {
                            $q->whereHas('customerPayments', fn ($cpq) => $cpq->where('payment_number', 'LIKE', $prefixPattern));
                        } else {
                            $q->whereRaw('1 = 0');
                        }
                    } elseif (in_array($docPrefixType, ['RET', 'RTO'], true)) {
                        if ($canReturns) {
                            $q->whereHas('returns', fn ($rq) => $rq->where('return_number', 'LIKE', $prefixPattern));
                        } else {
                            $q->whereRaw('1 = 0');
                        }
                    } elseif ($docPrefixType === 'ADJ') {
                        if ($canAdjustments) {
                            $q->whereHas('adjustments', fn ($aq) => $aq->where('adjustment_number', 'LIKE', $prefixPattern));
                        } else {
                            $q->whereRaw('1 = 0');
                        }
                    } elseif ($docPrefixType === 'ST') {
                        $hasTrackingClause = false;
                        if ($canOrders) {
                            $q->where('tracking_code', 'LIKE', $prefixPattern);
                            $hasTrackingClause = true;
                        }
                        if ($canShipments) {
                            $method = $hasTrackingClause ? 'orWhereHas' : 'whereHas';
                            $q->{$method}('shipments', fn ($sq) => $sq->where('tracking_code', 'LIKE', $prefixPattern)->orWhere('consignment_id', 'LIKE', $prefixPattern));
                            $hasTrackingClause = true;
                        }
                        if ($canReturns) {
                            $method = $hasTrackingClause ? 'orWhereHas' : 'whereHas';
                            $q->{$method}('returns', fn ($rq) => $rq->where('courier_tracking_code', 'LIKE', $prefixPattern));
                            $hasTrackingClause = true;
                        }
                        if (!$hasTrackingClause) {
                            $q->whereRaw('1 = 0');
                        }
                    } elseif (in_array($docPrefixType, ['JE', 'REF', 'PO', 'GRN', 'BILL', 'PRET', 'SADJ', 'EXP', 'SET', 'SPAY', 'SADV', 'SPALLOC'], true)) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->where('order_number', 'LIKE', $docPattern);

                        if ($canOrders) {
                            $q->orWhere('tracking_code', 'LIKE', $prefixPattern)
                              ->orWhere('payment_transaction_id', 'LIKE', $prefixPattern);
                        }
                        if ($canSales) {
                            $q->orWhereHas('salesInvoices', fn ($iq) => $iq->where('invoice_number', 'LIKE', $docPattern));
                        }
                        if ($canOrderPay) {
                            $payPattern = $hasDocPrefix ? $prefixPattern : $containsPattern;
                            $q->orWhereHas('payments', fn ($pq) => $pq->where('payment_number', 'LIKE', $docPattern)->orWhere('transaction_id', 'LIKE', $payPattern));
                        }
                        if ($canCustPay) {
                            $cpPattern = $hasDocPrefix ? $prefixPattern : $containsPattern;
                            $q->orWhereHas('customerPayments', fn ($cpq) => $cpq->where('payment_number', 'LIKE', $docPattern)->orWhere('reference_number', 'LIKE', $cpPattern));
                        }
                        if ($canShipments) {
                            $q->orWhereHas('shipments', fn ($sq) => $sq->where('tracking_code', 'LIKE', $prefixPattern)->orWhere('consignment_id', 'LIKE', $prefixPattern));
                        }
                        if ($canReturns) {
                            $q->orWhereHas('returns', fn ($rq) => $rq->where('return_number', 'LIKE', $docPattern)->orWhere('courier_tracking_code', 'LIKE', $prefixPattern));
                        }
                        if ($canAdjustments) {
                            $q->orWhereHas('adjustments', fn ($aq) => $aq->where('adjustment_number', 'LIKE', $docPattern));
                        }
                        if ($isNumeric) {
                            $q->orWhere('id', (int) $rawQuery);
                        }
                    }
                })
                ->orderByDesc('id');

            $linkedOrderIds = $orderLookup->limit(25)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        // Resolve Order IDs referenced by permitted Journal Entries (including OrderPayment & OrderReturn JEs)
        if ($canJEs && (str_starts_with($upper, 'JE-') || str_starts_with($upper, 'REF-') || $isNumeric)) {
            $jeRefs = JournalEntry::query()
                ->select(['reference_type', 'reference_id'])
                ->where(function ($jq) use ($docPattern, $isNumeric, $rawQuery) {
                    $jq->where('entry_number', 'LIKE', $docPattern)
                       ->orWhere('reference_number', 'LIKE', $docPattern);
                    if ($isNumeric) {
                        $jq->orWhere('id', (int) $rawQuery);
                    }
                })
                ->orderByDesc('id')
                ->limit(15)
                ->get();

            $opayRefIds = [];
            $retRefIds = [];
            $adjRefIds = [];

            foreach ($jeRefs as $ref) {
                if (!$ref->reference_id) {
                    continue;
                }
                if (in_array($ref->reference_type, ['Order', 'OrderRefund', 'OrderCancellation'], true)) {
                    $linkedOrderIds[] = (int) $ref->reference_id;
                } elseif ($ref->reference_type === 'OrderPayment') {
                    $opayRefIds[] = (int) $ref->reference_id;
                } elseif ($ref->reference_type === 'OrderReturn') {
                    $retRefIds[] = (int) $ref->reference_id;
                } elseif ($ref->reference_type === 'RefundAdjustment') {
                    $adjRefIds[] = (int) $ref->reference_id;
                }
            }

            if (!empty($opayRefIds)) {
                $linkedOrderIds = array_merge(
                    $linkedOrderIds,
                    OrderPayment::whereIn('id', array_unique($opayRefIds))
                        ->pluck('order_id')
                        ->filter()
                        ->map(fn ($id) => (int) $id)
                        ->all()
                );
            }

            if (!empty($retRefIds)) {
                $linkedOrderIds = array_merge(
                    $linkedOrderIds,
                    OrderReturn::whereIn('id', array_unique($retRefIds))
                        ->pluck('order_id')
                        ->filter()
                        ->map(fn ($id) => (int) $id)
                        ->all()
                );
            }

            if (!empty($adjRefIds)) {
                $linkedOrderIds = array_merge(
                    $linkedOrderIds,
                    RefundAdjustment::whereIn('id', array_unique($adjRefIds))
                        ->pluck('order_id')
                        ->filter()
                        ->map(fn ($id) => (int) $id)
                        ->all()
                );
            }
        }

        $linkedOrderIds = array_slice(array_values(array_unique($linkedOrderIds)), 0, 25);

        // Precompute bounded child IDs for OrderPayment / OrderReturn / RefundAdjustment JE reverse lookup
        $linkedOrderPaymentIds = [];
        $linkedOrderReturnIds = [];
        $linkedRefundAdjustmentIds = [];
        if ($canJEs && !empty($linkedOrderIds)) {
            $linkedOrderPaymentIds = OrderPayment::whereIn('order_id', $linkedOrderIds)
                ->orderByDesc('id')
                ->limit(50)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $linkedOrderReturnIds = OrderReturn::whereIn('order_id', $linkedOrderIds)
                ->orderByDesc('id')
                ->limit(50)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $linkedRefundAdjustmentIds = RefundAdjustment::whereIn('order_id', $linkedOrderIds)
                ->orderByDesc('id')
                ->limit(50)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return [
            'raw' => $rawQuery,
            'upper' => $upper,
            'escaped' => $escaped,
            'is_numeric' => $isNumeric,
            'has_doc_prefix' => $hasDocPrefix,
            'doc_prefix_type' => $docPrefixType,
            'prefix' => $prefixPattern,
            'contains' => $containsPattern,
            'doc' => $docPattern,
            'linked_order_ids' => $linkedOrderIds,
            'linked_order_payment_ids' => $linkedOrderPaymentIds,
            'linked_order_return_ids' => $linkedOrderReturnIds,
            'linked_refund_adjustment_ids' => $linkedRefundAdjustmentIds,
        ];
    }

    private function queryTypeRows(
        string $type,
        array $ctx,
        int $limit,
        int $page,
        ?Carbon $dateFrom,
        ?Carbon $dateTo,
        bool $canSeeCustomerPii,
        bool $canOpenOrder,
        bool $paginate
    ): array {
        $query = match ($type) {
            'order' => $this->buildOrderQuery($ctx, $dateFrom, $dateTo),
            'sales_invoice' => $this->buildSalesInvoiceQuery($ctx, $dateFrom, $dateTo),
            'order_payment' => $this->buildOrderPaymentQuery($ctx, $dateFrom, $dateTo),
            'customer_payment' => $this->buildCustomerPaymentQuery($ctx, $dateFrom, $dateTo),
            'order_return' => $this->buildOrderReturnQuery($ctx, $dateFrom, $dateTo),
            'refund_adjustment' => $this->buildRefundAdjustmentQuery($ctx, $dateFrom, $dateTo),
            'shipment' => $this->buildShipmentQuery($ctx, $dateFrom, $dateTo),
            'journal_entry' => $this->buildJournalEntryQuery($ctx, $dateFrom, $dateTo),
            'courier_settlement' => $this->buildCourierSettlementQuery($ctx, $dateFrom, $dateTo),
            'purchase_order' => $this->buildPurchaseOrderQuery($ctx, $dateFrom, $dateTo),
            'goods_receipt' => $this->buildGoodsReceiptQuery($ctx, $dateFrom, $dateTo),
            'supplier_invoice' => $this->buildSupplierInvoiceQuery($ctx, $dateFrom, $dateTo),
            'supplier_payment' => $this->buildSupplierPaymentQuery($ctx, $dateFrom, $dateTo),
            'purchase_return' => $this->buildPurchaseReturnQuery($ctx, $dateFrom, $dateTo),
            'supplier_adjustment' => $this->buildSupplierAdjustmentQuery($ctx, $dateFrom, $dateTo),
            'expense' => $this->buildExpenseQuery($ctx, $dateFrom, $dateTo),
            'lead' => $this->buildLeadQuery($ctx, $dateFrom, $dateTo),
            default => null,
        };

        if (!$query) {
            return ['total' => 0, 'items' => []];
        }

        if ($paginate) {
            $paginator = $query->paginate($limit, ['*'], 'page', $page);
            $collection = collect($paginator->items());
            $total = $paginator->total();
        } else {
            $fetched = (clone $query)->limit($limit + 1)->get();
            if ($fetched->count() > $limit) {
                $total = $query->count();
                $collection = $fetched->take($limit);
            } else {
                $total = $fetched->count();
                $collection = $fetched;
            }
        }

        $jeResolution = ($type === 'journal_entry')
            ? $this->resolveOrderNumbersForJournalEntries($collection)
            : ['order_id_by_je' => [], 'order_numbers' => []];

        $items = $collection->map(function ($row) use ($type, $ctx, $canSeeCustomerPii, $canOpenOrder, $jeResolution) {
            return match ($type) {
                'order' => $this->mapOrder($row, $ctx, $canSeeCustomerPii),
                'sales_invoice' => $this->mapSalesInvoice($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'order_payment' => $this->mapOrderPayment($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'customer_payment' => $this->mapCustomerPayment($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'order_return' => $this->mapOrderReturn($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'refund_adjustment' => $this->mapRefundAdjustment($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'shipment' => $this->mapShipment($row, $ctx, $canSeeCustomerPii, $canOpenOrder),
                'journal_entry' => $this->mapJournalEntry($row, $ctx, $jeResolution, $canOpenOrder),
                'courier_settlement' => $this->mapCourierSettlement($row, $ctx),
                'purchase_order' => $this->mapPurchaseOrder($row, $ctx),
                'goods_receipt' => $this->mapGoodsReceipt($row, $ctx),
                'supplier_invoice' => $this->mapSupplierInvoice($row, $ctx),
                'supplier_payment' => $this->mapSupplierPayment($row, $ctx),
                'purchase_return' => $this->mapPurchaseReturn($row, $ctx),
                'supplier_adjustment' => $this->mapSupplierAdjustment($row, $ctx),
                'expense' => $this->mapExpense($row, $ctx),
                'lead' => $this->mapLead($row, $ctx, $canOpenOrder),
            };
        })->values()->all();

        return ['total' => $total, 'items' => $items];
    }

    private function applyDateRange(Builder $q, string $col, ?Carbon $from, ?Carbon $to): void
    {
        if ($from) {
            $q->where($col, '>=', $from);
        }
        if ($to) {
            $q->where($col, '<=', $to);
        }
    }

    private function applyBusinessDateRange(Builder $q, string $col, ?Carbon $from, ?Carbon $to): void
    {
        if ($from) {
            $q->where($col, '>=', $from->toDateString());
        }
        if ($to) {
            $q->where($col, '<=', $to->toDateString());
        }
    }

    private function buildOrderQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = Order::query()
            ->select([
                'id', 'order_number', 'order_source', 'order_status', 'payment_status',
                'payment_method', 'payment_transaction_id', 'tracking_code', 'carrier',
                'customer_name', 'total_amount', 'created_at',
            ])
            ->with(['salesInvoice:id,order_id,invoice_number,status'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'ORD') {
                    $sub->where('order_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if ($prefixType === 'ST') {
                        $sub->where('tracking_code', 'LIKE', $ctx['prefix']);
                        if (!empty($ctx['linked_order_ids'])) {
                            $sub->orWhereIn('id', $ctx['linked_order_ids']);
                        }
                    } elseif (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('order_number', 'LIKE', $ctx['doc'])
                    ->orWhere('tracking_code', 'LIKE', $ctx['prefix'])
                    ->orWhere('payment_transaction_id', 'LIKE', $ctx['prefix'])
                    ->orWhere('customer_name', 'LIKE', $ctx['contains'])
                    ->orWhere('customer_phone', 'LIKE', $ctx['contains'])
                    ->orWhere('customer_email', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    private function buildSalesInvoiceQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = SalesInvoice::query()
            ->select([
                'id', 'invoice_number', 'order_id', 'status', 'order_number_snapshot',
                'order_source', 'customer_name', 'total_amount', 'payment_status_snapshot',
                'currency', 'issued_at', 'created_at',
            ])
            ->with(['order:id,order_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'INV') {
                    $sub->where('invoice_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if ($prefixType === 'ORD') {
                        $sub->where('order_number_snapshot', 'LIKE', $ctx['prefix']);
                        if (!empty($ctx['linked_order_ids'])) {
                            $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                        }
                    } elseif (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('invoice_number', 'LIKE', $ctx['doc'])
                    ->orWhere('order_number_snapshot', 'LIKE', $ctx['doc'])
                    ->orWhere('customer_name', 'LIKE', $ctx['contains'])
                    ->orWhere('customer_phone', 'LIKE', $ctx['contains'])
                    ->orWhere('customer_email', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw'])
                        ->orWhere('order_id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($from) {
            $q->where(function ($dq) use ($from) {
                $dq->where(fn ($sub) => $sub->whereNotNull('issued_at')->where('issued_at', '>=', $from))
                   ->orWhere(fn ($sub) => $sub->whereNull('issued_at')->where('created_at', '>=', $from));
            });
        }
        if ($to) {
            $q->where(function ($dq) use ($to) {
                $dq->where(fn ($sub) => $sub->whereNotNull('issued_at')->where('issued_at', '<=', $to))
                   ->orWhere(fn ($sub) => $sub->whereNull('issued_at')->where('created_at', '<=', $to));
            });
        }

        return $q;
    }

    private function buildOrderPaymentQuery(array $ctx, ?Carbon $from, ?Carbon $to, bool $onlyRefunds = false): Builder
    {
        $q = OrderPayment::query()
            ->select([
                'id', 'order_id', 'payment_number', 'payment_method', 'provider',
                'transaction_id', 'amount', 'currency', 'status', 'type', 'created_at',
            ])
            ->with(['order:id,order_number,customer_name'])
            ->when($onlyRefunds, fn ($sub) => $sub->where('type', 'refund'))
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'PAY') {
                    $sub->where('payment_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if ($prefixType === 'REF') {
                        $sub->where('transaction_id', 'LIKE', $ctx['prefix']);
                        if (!empty($ctx['linked_order_ids'])) {
                            $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                        }
                    } elseif (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('payment_number', 'LIKE', $ctx['doc'])
                    ->orWhere('transaction_id', 'LIKE', $ctx['contains'])
                    ->orWhere('notes', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    private function buildCustomerPaymentQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = CustomerPayment::query()
            ->select([
                'id', 'payment_number', 'order_id', 'user_id', 'amount',
                'payment_method', 'payment_date', 'reference_number', 'created_at',
            ])
            ->with(['order:id,order_number,customer_name'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'CPAY') {
                    $sub->where('payment_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('payment_number', 'LIKE', $ctx['doc'])
                    ->orWhere('reference_number', 'LIKE', $ctx['contains'])
                    ->orWhere('notes', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'payment_date', $from, $to);
        return $q;
    }

    private function buildOrderReturnQuery(array $ctx, ?Carbon $from, ?Carbon $to, bool $onlyWithRefund = false): Builder
    {
        $q = OrderReturn::query()
            ->select([
                'id', 'return_number', 'order_id', 'return_type', 'status',
                'refund_status', 'refund_amount', 'order_total_snapshot',
                'courier_tracking_code', 'created_at',
            ])
            ->with(['order:id,order_number,customer_name'])
            ->when($onlyWithRefund, function ($sub) {
                $sub->where(function ($rf) {
                    $rf->where('refund_amount', '>', 0)
                       ->orWhereIn('refund_status', ['processed', 'store_credit_issued']);
                });
            })
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if (in_array($prefixType, ['RET', 'RTO'], true)) {
                    $sub->where('return_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if ($prefixType === 'ST') {
                        $sub->where('courier_tracking_code', 'LIKE', $ctx['prefix']);
                        if (!empty($ctx['linked_order_ids'])) {
                            $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                        }
                    } elseif (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('return_number', 'LIKE', $ctx['doc'])
                    ->orWhere('courier_tracking_code', 'LIKE', $ctx['prefix'])
                    ->orWhere('return_reason', 'LIKE', $ctx['contains'])
                    ->orWhere('notes', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    private function buildRefundAdjustmentQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = RefundAdjustment::query()
            ->select([
                'id', 'adjustment_number', 'status', 'category', 'settlement_channel',
                'order_id', 'order_number_snapshot', 'invoice_number_snapshot',
                'adjustment_amount', 'reason', 'issued_at', 'created_at',
            ])
            ->with(['order:id,order_number,customer_name'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'ADJ') {
                    $sub->where('adjustment_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if ($prefixType === 'ORD') {
                        $sub->where('order_number_snapshot', 'LIKE', $ctx['prefix']);
                    } elseif ($prefixType === 'INV') {
                        $sub->where('invoice_number_snapshot', 'LIKE', $ctx['prefix']);
                    } elseif (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('adjustment_number', 'LIKE', $ctx['doc'])
                    ->orWhere('order_number_snapshot', 'LIKE', $ctx['doc'])
                    ->orWhere('invoice_number_snapshot', 'LIKE', $ctx['doc'])
                    ->orWhere('reason', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    private function buildShipmentQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = Shipment::query()
            ->select([
                'id', 'order_id', 'provider', 'consignment_id', 'tracking_code',
                'status', 'settlement_status', 'recipient_name', 'cod_amount', 'created_at',
            ])
            ->with(['order:id,order_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'ST') {
                    $sub->where('tracking_code', 'LIKE', $ctx['prefix'])
                        ->orWhere('consignment_id', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType !== null) {
                    if (!empty($ctx['linked_order_ids'])) {
                        $sub->whereIn('order_id', $ctx['linked_order_ids']);
                    } else {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('tracking_code', 'LIKE', $ctx['prefix'])
                    ->orWhere('consignment_id', 'LIKE', $ctx['prefix'])
                    ->orWhere('recipient_name', 'LIKE', $ctx['contains'])
                    ->orWhere('recipient_phone', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    private function buildJournalEntryQuery(array $ctx, ?Carbon $from, ?Carbon $to, bool $onlyOrderRefunds = false): Builder
    {
        $q = JournalEntry::query()
            ->select([
                'id', 'entry_number', 'entry_date', 'reference_type', 'reference_id',
                'reference_number', 'narration', 'status', 'is_reversed', 'source_module', 'created_at',
            ])
            ->with(['lines:id,journal_entry_id,debit,credit'])
            ->when($onlyOrderRefunds, fn ($sub) => $sub->where('reference_type', 'OrderRefund'))
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];

                if ($prefixType === 'JE') {
                    $sub->where('entry_number', 'LIKE', $ctx['prefix']);
                    return;
                }

                if ($prefixType === 'REF') {
                    $sub->where('reference_number', 'LIKE', $ctx['prefix']);
                    if (!empty($ctx['linked_order_ids'])) {
                        $sub->orWhere(fn ($rel) => $rel->whereIn('reference_type', ['Order', 'OrderRefund', 'OrderCancellation'])->whereIn('reference_id', $ctx['linked_order_ids']));
                    }
                    return;
                }

                if ($prefixType !== null) {
                    $hasBranch = false;
                    if (!empty($ctx['linked_order_ids'])) {
                        $sub->where(fn ($rel) => $rel->whereIn('reference_type', ['Order', 'OrderRefund', 'OrderCancellation'])->whereIn('reference_id', $ctx['linked_order_ids']));
                        $hasBranch = true;
                    }
                    if (!empty($ctx['linked_order_payment_ids'])) {
                        $method = $hasBranch ? 'orWhere' : 'where';
                        $sub->{$method}(fn ($rel) => $rel->where('reference_type', 'OrderPayment')->whereIn('reference_id', $ctx['linked_order_payment_ids']));
                        $hasBranch = true;
                    }
                    if (!empty($ctx['linked_order_return_ids'])) {
                        $method = $hasBranch ? 'orWhere' : 'where';
                        $sub->{$method}(fn ($rel) => $rel->where('reference_type', 'OrderReturn')->whereIn('reference_id', $ctx['linked_order_return_ids']));
                        $hasBranch = true;
                    }
                    if (!empty($ctx['linked_refund_adjustment_ids'])) {
                        $method = $hasBranch ? 'orWhere' : 'where';
                        $sub->{$method}(fn ($rel) => $rel->where('reference_type', 'RefundAdjustment')->whereIn('reference_id', $ctx['linked_refund_adjustment_ids']));
                        $hasBranch = true;
                    }
                    if (in_array($prefixType, ['PAY', 'CPAY', 'RET', 'RTO', 'ADJ', 'SET', 'PO', 'GRN', 'BILL', 'PRET', 'SADJ', 'EXP', 'SPAY', 'SADV', 'SPALLOC'], true)) {
                        $method = $hasBranch ? 'orWhere' : 'where';
                        $sub->{$method}('reference_number', 'LIKE', $ctx['prefix']);
                        $hasBranch = true;
                    }
                    if (!$hasBranch) {
                        $sub->whereRaw('1 = 0');
                    }
                    return;
                }

                $sub->where('entry_number', 'LIKE', $ctx['doc'])
                    ->orWhere('reference_number', 'LIKE', $ctx['doc'])
                    ->orWhere('narration', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhere(function ($rel) use ($ctx) {
                        $rel->whereIn('reference_type', ['Order', 'OrderRefund', 'OrderCancellation'])
                            ->whereIn('reference_id', $ctx['linked_order_ids']);
                    });
                }
                if (!empty($ctx['linked_order_payment_ids'])) {
                    $sub->orWhere(function ($rel) use ($ctx) {
                        $rel->where('reference_type', 'OrderPayment')
                            ->whereIn('reference_id', $ctx['linked_order_payment_ids']);
                    });
                }
                if (!empty($ctx['linked_order_return_ids'])) {
                    $sub->orWhere(function ($rel) use ($ctx) {
                        $rel->where('reference_type', 'OrderReturn')
                            ->whereIn('reference_id', $ctx['linked_order_return_ids']);
                    });
                }
                if (!empty($ctx['linked_refund_adjustment_ids'])) {
                    $sub->orWhere(function ($rel) use ($ctx) {
                        $rel->where('reference_type', 'RefundAdjustment')
                            ->whereIn('reference_id', $ctx['linked_refund_adjustment_ids']);
                    });
                }
            })
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'entry_date', $from, $to);
        return $q;
    }

    private function buildCourierSettlementQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = CourierSettlement::query()
            ->select([
                'id', 'settlement_number', 'provider', 'settlement_date',
                'actual_payout', 'expected_payout', 'status', 'journal_entry_id', 'created_at',
            ])
            ->with(['journalEntry:id,entry_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'SET') {
                    $sub->where('settlement_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('settlement_number', 'LIKE', $ctx['doc'])
                    ->orWhere('provider', 'LIKE', $ctx['contains'])
                    ->orWhere('notes', 'LIKE', $ctx['contains']);

                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('settlement_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'settlement_date', $from, $to);
        return $q;
    }

    private function buildPurchaseOrderQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = PurchaseOrder::query()
            ->select(['id', 'po_number', 'vendor_id', 'status', 'total_amount', 'order_date', 'created_at'])
            ->with(['vendor:id,name,company_name'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'PO') {
                    $sub->where('po_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('po_number', 'LIKE', $ctx['doc'])
                    ->orWhereHas('vendor', function ($vq) use ($ctx) {
                        $vq->where('name', 'LIKE', $ctx['contains'])
                           ->orWhere('company_name', 'LIKE', $ctx['contains']);
                    });
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('order_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'order_date', $from, $to);
        return $q;
    }

    private function buildGoodsReceiptQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = GoodsReceipt::query()
            ->select(['id', 'receipt_number', 'purchase_order_id', 'vendor_id', 'status', 'received_date', 'created_at'])
            ->with(['purchaseOrder:id,po_number', 'vendor:id,name,company_name'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'GRN') {
                    $sub->where('receipt_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'PO') {
                    $sub->whereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('receipt_number', 'LIKE', $ctx['doc'])
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['doc']))
                    ->orWhere('notes', 'LIKE', $ctx['contains'])
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'LIKE', $ctx['contains'])->orWhere('company_name', 'LIKE', $ctx['contains']));
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('received_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'received_date', $from, $to);
        return $q;
    }

    private function buildSupplierInvoiceQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = SupplierInvoice::query()
            ->select(['id', 'invoice_number', 'vendor_invoice_number', 'vendor_id', 'purchase_order_id', 'status', 'match_status', 'total_amount', 'invoice_date', 'created_at'])
            ->with(['vendor:id,name,company_name,vendor_code', 'purchaseOrder:id,po_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'BILL') {
                    $sub->where('invoice_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'PO') {
                    $sub->whereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['prefix']))
                        ->orWhereHas('items.purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'GRN') {
                    $sub->whereHas('items.goodsReceipt', fn ($gq) => $gq->where('receipt_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('invoice_number', 'LIKE', $ctx['doc'])
                    ->orWhere('vendor_invoice_number', 'LIKE', $ctx['contains'])
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('items.goodsReceipt', fn ($gq) => $gq->where('receipt_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('vendor', function ($vq) use ($ctx) {
                        $vq->where('name', 'LIKE', $ctx['contains'])
                            ->orWhere('company_name', 'LIKE', $ctx['contains'])
                            ->orWhere('vendor_code', 'LIKE', $ctx['contains']);
                    });
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'invoice_date', $from, $to);
        return $q;
    }

    private function buildSupplierPaymentQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = SupplierPayment::query()
            ->select(['id', 'payment_number', 'payment_type', 'status', 'purchase_order_id', 'vendor_id', 'amount', 'applied_amount', 'refunded_amount', 'payment_method', 'reference_number', 'payment_date', 'created_at'])
            ->with(['purchaseOrder:id,po_number', 'vendor:id,name,company_name,vendor_code'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if (in_array($prefixType, ['SPAY', 'SADV'], true)) {
                    $sub->where('payment_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'SPALLOC') {
                    $sub->whereHas('allocations', fn ($aq) => $aq->where('allocation_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'BILL') {
                    $sub->whereHas('allocations.supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'PO') {
                    $sub->whereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('payment_number', 'LIKE', $ctx['doc'])
                    ->orWhere('reference_number', 'LIKE', $ctx['contains'])
                    ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('allocations', fn ($aq) => $aq->where('allocation_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('allocations.supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['doc'])->orWhere('vendor_invoice_number', 'LIKE', $ctx['contains']))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'LIKE', $ctx['contains'])->orWhere('company_name', 'LIKE', $ctx['contains'])->orWhere('vendor_code', 'LIKE', $ctx['doc']));
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'payment_date', $from, $to);
        return $q;
    }

    private function buildPurchaseReturnQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = PurchaseReturn::query()
            ->select(['id', 'return_number', 'vendor_id', 'purchase_order_id', 'goods_receipt_id', 'supplier_invoice_id', 'status', 'return_date', 'reason_category', 'external_reference', 'total_vendor_credit', 'settlement_target', 'created_at'])
            ->with(['vendor:id,name,company_name,vendor_code', 'purchaseOrder:id,po_number', 'goodsReceipt:id,receipt_number', 'supplierInvoice:id,invoice_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'PRET') {
                    $sub->where('return_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'GRN') {
                    $sub->whereHas('goodsReceipt', fn ($gq) => $gq->where('receipt_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'PO') {
                    $sub->whereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'BILL') {
                    $sub->whereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('return_number', 'LIKE', $ctx['doc'])
                    ->orWhere('external_reference', 'LIKE', $ctx['contains'])
                    ->orWhereHas('goodsReceipt', fn ($gq) => $gq->where('receipt_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'LIKE', $ctx['contains'])->orWhere('company_name', 'LIKE', $ctx['contains'])->orWhere('vendor_code', 'LIKE', $ctx['doc']));
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('return_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'return_date', $from, $to);
        return $q;
    }

    private function buildSupplierAdjustmentQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = SupplierAdjustment::query()
            ->select(['id', 'adjustment_number', 'vendor_id', 'supplier_invoice_id', 'purchase_return_id', 'related_supplier_payment_id', 'adjustment_type', 'category', 'status', 'adjustment_date', 'amount', 'reference_number', 'created_at'])
            ->with(['vendor:id,name,company_name,vendor_code', 'supplierInvoice:id,invoice_number', 'purchaseReturn:id,return_number', 'relatedSupplierPayment:id,payment_number'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'SADJ') {
                    $sub->where('adjustment_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'BILL') {
                    $sub->whereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'PRET') {
                    $sub->whereHas('purchaseReturn', fn ($rq) => $rq->where('return_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType === 'SADV') {
                    $sub->whereHas('relatedSupplierPayment', fn ($pq) => $pq->where('payment_number', 'LIKE', $ctx['prefix']));
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('adjustment_number', 'LIKE', $ctx['doc'])
                    ->orWhere('reference_number', 'LIKE', $ctx['contains'])
                    ->orWhereHas('supplierInvoice', fn ($iq) => $iq->where('invoice_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('purchaseReturn', fn ($rq) => $rq->where('return_number', 'LIKE', $ctx['doc']))
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'LIKE', $ctx['contains'])->orWhere('company_name', 'LIKE', $ctx['contains'])->orWhere('vendor_code', 'LIKE', $ctx['doc']));
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('adjustment_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'adjustment_date', $from, $to);
        return $q;
    }

    private function buildExpenseQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = Expense::query()
            ->select(['id', 'expense_number', 'title', 'amount', 'payee_name', 'payment_method', 'reference_number', 'status', 'expense_date', 'created_at'])
            ->where(function ($sub) use ($ctx) {
                $prefixType = $ctx['doc_prefix_type'];
                if ($prefixType === 'EXP') {
                    $sub->where('expense_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType === 'REF') {
                    $sub->where('reference_number', 'LIKE', $ctx['prefix']);
                    return;
                }
                if ($prefixType !== null) {
                    $sub->whereRaw('1 = 0');
                    return;
                }

                $sub->where('expense_number', 'LIKE', $ctx['doc'])
                    ->orWhere('reference_number', 'LIKE', $ctx['contains'])
                    ->orWhere('title', 'LIKE', $ctx['contains'])
                    ->orWhere('payee_name', 'LIKE', $ctx['contains']);
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
            })
            ->orderByDesc('expense_date')
            ->orderByDesc('id');

        $this->applyBusinessDateRange($q, 'expense_date', $from, $to);
        return $q;
    }

    private function buildLeadQuery(array $ctx, ?Carbon $from, ?Carbon $to): Builder
    {
        $q = Lead::query()
            ->select(['id', 'name', 'status', 'city', 'total_amount', 'converted_order_id', 'created_at'])
            ->with(['convertedOrder:id,order_number'])
            ->where(function ($sub) use ($ctx) {
                if (!$ctx['has_doc_prefix']) {
                    $sub->where('name', 'LIKE', $ctx['contains'])
                        ->orWhere('phone', 'LIKE', $ctx['contains'])
                        ->orWhere('email', 'LIKE', $ctx['contains'])
                        ->orWhere('city', 'LIKE', $ctx['contains']);
                } else {
                    // Explicit placeholder false predicate unless numeric ID or linked converted order matches
                    $sub->whereRaw('1 = 0');
                }
                if ($ctx['is_numeric']) {
                    $sub->orWhere('id', (int) $ctx['raw']);
                }
                if (!empty($ctx['linked_order_ids'])) {
                    $sub->orWhereIn('converted_order_id', $ctx['linked_order_ids']);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $this->applyDateRange($q, 'created_at', $from, $to);
        return $q;
    }

    /**
     * Batch-resolve originating Order IDs and Order Numbers for JournalEntry records
     * spanning direct Order refs, OrderPayment refs, and OrderReturn refs.
     *
     * @return array{order_id_by_je: array<int, int>, order_numbers: array<int, string>}
     */
    private function resolveOrderNumbersForJournalEntries($entries): array
    {
        $entriesCol = collect($entries);
        if ($entriesCol->isEmpty()) {
            return ['order_id_by_je' => [], 'order_numbers' => []];
        }

        $orderIdByJe = [];
        $opayIds = [];
        $returnIds = [];
        $adjIds = [];

        foreach ($entriesCol as $je) {
            if (!$je->reference_id || !in_array($je->reference_type, self::ORDER_LINKED_JE_TYPES, true)) {
                continue;
            }
            if (in_array($je->reference_type, ['Order', 'OrderRefund', 'OrderCancellation'], true)) {
                $orderIdByJe[$je->id] = (int) $je->reference_id;
            } elseif ($je->reference_type === 'OrderPayment') {
                $opayIds[] = (int) $je->reference_id;
            } elseif ($je->reference_type === 'OrderReturn') {
                $returnIds[] = (int) $je->reference_id;
            } elseif ($je->reference_type === 'RefundAdjustment') {
                $adjIds[] = (int) $je->reference_id;
            }
        }

        $opayOrderMap = !empty($opayIds)
            ? OrderPayment::whereIn('id', array_unique($opayIds))->pluck('order_id', 'id')->all()
            : [];

        $returnOrderMap = !empty($returnIds)
            ? OrderReturn::whereIn('id', array_unique($returnIds))->pluck('order_id', 'id')->all()
            : [];

        $adjOrderMap = !empty($adjIds)
            ? RefundAdjustment::whereIn('id', array_unique($adjIds))->pluck('order_id', 'id')->all()
            : [];

        foreach ($entriesCol as $je) {
            if (!$je->reference_id) {
                continue;
            }
            if ($je->reference_type === 'OrderPayment' && isset($opayOrderMap[(int) $je->reference_id])) {
                $orderIdByJe[$je->id] = (int) $opayOrderMap[(int) $je->reference_id];
            } elseif ($je->reference_type === 'OrderReturn' && isset($returnOrderMap[(int) $je->reference_id])) {
                $orderIdByJe[$je->id] = (int) $returnOrderMap[(int) $je->reference_id];
            } elseif ($je->reference_type === 'RefundAdjustment' && isset($adjOrderMap[(int) $je->reference_id])) {
                $orderIdByJe[$je->id] = (int) $adjOrderMap[(int) $je->reference_id];
            }
        }

        $allOrderIds = array_values(array_unique(array_filter($orderIdByJe)));
        $orderNumbers = !empty($allOrderIds)
            ? Order::whereIn('id', $allOrderIds)->pluck('order_number', 'id')->all()
            : [];

        return [
            'order_id_by_je' => $orderIdByJe,
            'order_numbers' => $orderNumbers,
        ];
    }

    private function mapOrder(Order $o, array $ctx, bool $canSeeCustomerPii): array
    {
        $invoiceNumber = $o->salesInvoice?->invoice_number;
        $matchReason = strcasecmp($o->order_number, $ctx['raw']) === 0 || stripos($o->order_number, $ctx['raw']) !== false
            ? 'order_number'
            : ($o->tracking_code && stripos($o->tracking_code, $ctx['raw']) !== false
                ? 'tracking_code'
                : ($invoiceNumber && stripos($invoiceNumber, $ctx['raw']) !== false ? 'sales_invoice' : 'order_attribute'));

        return [
            'doc_type' => 'order',
            'doc_label' => strtoupper((string) ($o->order_source ?? 'online')) === 'POS' ? 'POS Order' : 'Order',
            'record_id' => $o->id,
            'document_number' => $o->order_number,
            'secondary_reference' => $invoiceNumber,
            'related_order_id' => $o->id,
            'related_order_number' => $o->order_number,
            'status' => $o->order_status,
            'secondary_status' => $o->payment_status,
            'entity_name' => $canSeeCustomerPii ? $o->customer_name : null,
            'entity_meta' => strtoupper((string) ($o->order_source ?? 'online')) . ' · ' . strtoupper(str_replace('_', ' ', (string) ($o->payment_method ?? 'cod'))),
            'amount' => (float) $o->total_amount,
            'currency' => 'BDT',
            'match_reason' => $matchReason,
            'created_at' => $o->created_at?->toIso8601String(),
            'destination_url' => "/admin/orders/{$o->id}",
        ];
    }

    private function mapSalesInvoice(SalesInvoice $inv, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        $orderNumber = $inv->order?->order_number ?: $inv->order_number_snapshot;
        $matchReason = stripos((string) $inv->invoice_number, $ctx['raw']) !== false
            ? 'invoice_number'
            : ($orderNumber && stripos((string) $orderNumber, $ctx['raw']) !== false ? 'order_number' : 'invoice_customer');

        return [
            'doc_type' => 'sales_invoice',
            'doc_label' => 'Sales Invoice',
            'record_id' => $inv->id,
            'document_number' => $inv->invoice_number,
            'secondary_reference' => $orderNumber,
            'related_order_id' => $canOpenOrder ? $inv->order_id : null,
            'related_order_number' => $orderNumber,
            'status' => $inv->status,
            'secondary_status' => $inv->payment_status_snapshot,
            'entity_name' => $canSeeCustomerPii ? $inv->customer_name : null,
            'entity_meta' => strtoupper((string) ($inv->order_source ?? 'online')) . ' INVOICE',
            'amount' => (float) $inv->total_amount,
            'currency' => $inv->currency ?: 'BDT',
            'match_reason' => $matchReason,
            'created_at' => ($inv->issued_at ?? $inv->created_at)?->toIso8601String(),
            'destination_url' => '/admin/orders/sales-invoices?search=' . urlencode((string) $inv->invoice_number) . '&invoiceOrderId=' . $inv->order_id,
        ];
    }

    private function mapOrderPayment(OrderPayment $p, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        $isRefund = $p->type === 'refund';
        $destination = $canOpenOrder
            ? ($p->order_id ? "/admin/orders/{$p->order_id}" : '/admin/orders')
            : '/admin/accounting/ledger?search=' . urlencode((string) $p->payment_number);

        return [
            'doc_type' => 'order_payment',
            'doc_label' => $isRefund ? 'Refund Payment' : 'Order Payment',
            'record_id' => $p->id,
            'document_number' => $p->payment_number,
            'secondary_reference' => $p->transaction_id,
            'related_order_id' => $canOpenOrder ? $p->order_id : null,
            'related_order_number' => $p->order?->order_number,
            'status' => $p->status,
            'secondary_status' => $p->type,
            'entity_name' => $canSeeCustomerPii ? $p->order?->customer_name : null,
            'entity_meta' => strtoupper(str_replace('_', ' ', (string) $p->payment_method)) . ' · ' . strtoupper((string) ($p->provider ?? 'manual')),
            'amount' => (float) $p->amount,
            'currency' => $p->currency ?: 'BDT',
            'match_reason' => stripos((string) $p->payment_number, $ctx['raw']) !== false ? 'payment_number' : ($p->transaction_id && stripos((string) $p->transaction_id, $ctx['raw']) !== false ? 'transaction_id' : 'related_order'),
            'created_at' => $p->created_at?->toIso8601String(),
            'destination_url' => $destination,
        ];
    }

    private function mapCustomerPayment(CustomerPayment $cp, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        $orderNum = $cp->order?->order_number;
        return [
            'doc_type' => 'customer_payment',
            'doc_label' => 'Customer Payment',
            'record_id' => $cp->id,
            'document_number' => $cp->payment_number,
            'secondary_reference' => $cp->reference_number,
            'related_order_id' => $canOpenOrder ? $cp->order_id : null,
            'related_order_number' => $orderNum,
            'status' => 'posted',
            'secondary_status' => $cp->payment_method,
            'entity_name' => $canSeeCustomerPii ? $cp->order?->customer_name : null,
            'entity_meta' => 'A/R SETTLEMENT · ' . strtoupper((string) $cp->payment_method),
            'amount' => (float) $cp->amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $cp->payment_number, $ctx['raw']) !== false ? 'payment_number' : ($cp->reference_number && stripos((string) $cp->reference_number, $ctx['raw']) !== false ? 'reference_number' : 'related_order'),
            'created_at' => ($cp->payment_date ?? $cp->created_at)?->toIso8601String(),
            'destination_url' => '/admin/accounting/receivables?tab=receipts&search=' . urlencode((string) $cp->payment_number),
        ];
    }

    private function mapOrderReturn(OrderReturn $r, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        return [
            'doc_type' => 'order_return',
            'doc_label' => strtoupper((string) $r->return_type) === 'RTO' ? 'RTO Return' : 'Order Return',
            'record_id' => $r->id,
            'document_number' => $r->return_number,
            'secondary_reference' => $r->courier_tracking_code,
            'related_order_id' => $canOpenOrder ? $r->order_id : null,
            'related_order_number' => $r->order?->order_number,
            'status' => $r->status,
            'secondary_status' => $r->refund_status,
            'entity_name' => $canSeeCustomerPii ? $r->order?->customer_name : null,
            'entity_meta' => strtoupper((string) ($r->return_type ?? 'return')) . ($r->refund_amount > 0 ? ' · REFUNDED' : ''),
            'amount' => (float) ($r->refund_amount > 0 ? $r->refund_amount : $r->order_total_snapshot),
            'currency' => 'BDT',
            'match_reason' => stripos((string) $r->return_number, $ctx['raw']) !== false ? 'return_number' : ($r->courier_tracking_code && stripos((string) $r->courier_tracking_code, $ctx['raw']) !== false ? 'courier_tracking_code' : 'related_order'),
            'created_at' => $r->created_at?->toIso8601String(),
            'destination_url' => '/admin/orders/returns?returnId=' . urlencode((string) $r->return_number),
        ];
    }

    private function mapRefundAdjustment(RefundAdjustment $adj, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        return [
            'doc_type' => 'refund_adjustment',
            'doc_label' => 'Adjustment',
            'record_id' => $adj->id,
            'document_number' => $adj->adjustment_number,
            'secondary_reference' => $adj->invoice_number_snapshot ?: $adj->order_number_snapshot,
            'related_order_id' => $canOpenOrder ? $adj->order_id : null,
            'related_order_number' => $adj->order?->order_number ?: $adj->order_number_snapshot,
            'status' => $adj->status,
            'secondary_status' => $adj->settlement_channel,
            'entity_name' => $canSeeCustomerPii ? $adj->order?->customer_name : null,
            'entity_meta' => strtoupper(str_replace('_', ' ', (string) $adj->category)),
            'amount' => (float) $adj->adjustment_amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $adj->adjustment_number, $ctx['raw']) !== false ? 'adjustment_number' : 'related_order',
            'created_at' => ($adj->issued_at ?? $adj->created_at)?->toIso8601String(),
            'destination_url' => $adj->order_id ? "/admin/orders/{$adj->order_id}?adjustment=" . urlencode((string) $adj->adjustment_number) : '/admin/orders',
        ];
    }

    private function mapShipment(Shipment $s, array $ctx, bool $canSeeCustomerPii, bool $canOpenOrder): array
    {
        return [
            'doc_type' => 'shipment',
            'doc_label' => 'Shipment',
            'record_id' => $s->id,
            'document_number' => $s->tracking_code ?: ($s->consignment_id ?: "SHP-{$s->id}"),
            'secondary_reference' => $s->consignment_id !== $s->tracking_code ? $s->consignment_id : null,
            'related_order_id' => $canOpenOrder ? $s->order_id : null,
            'related_order_number' => $s->order?->order_number,
            'status' => $s->status,
            'secondary_status' => $s->settlement_status,
            'entity_name' => $canSeeCustomerPii ? $s->recipient_name : null,
            'entity_meta' => strtoupper((string) ($s->provider ?? 'courier')),
            'amount' => (float) $s->cod_amount,
            'currency' => 'BDT',
            'match_reason' => $s->tracking_code && stripos((string) $s->tracking_code, $ctx['raw']) !== false ? 'tracking_code' : ($s->consignment_id && stripos((string) $s->consignment_id, $ctx['raw']) !== false ? 'consignment_id' : 'related_order'),
            'created_at' => $s->created_at?->toIso8601String(),
            'destination_url' => $s->order_id ? "/admin/orders/{$s->order_id}" : '/admin/orders',
        ];
    }

    private function mapJournalEntry(JournalEntry $je, array $ctx, array $jeResolution, bool $canOpenOrder): array
    {
        $resolvedOrderId = $jeResolution['order_id_by_je'][$je->id] ?? null;
        $relatedOrderNumber = $resolvedOrderId ? ($jeResolution['order_numbers'][$resolvedOrderId] ?? null) : null;
        $debitTotal = round((float) $je->lines->sum('debit'), 2);

        return [
            'doc_type' => 'journal_entry',
            'doc_label' => $je->reference_type === 'OrderRefund' ? 'Refund Journal Entry' : 'Journal Entry',
            'record_id' => $je->id,
            'document_number' => $je->entry_number,
            'secondary_reference' => $je->reference_number,
            'related_order_id' => ($canOpenOrder && $resolvedOrderId) ? $resolvedOrderId : null,
            'related_order_number' => $relatedOrderNumber,
            'status' => $je->is_reversed ? 'reversed' : $je->status,
            'secondary_status' => $je->reference_type,
            'entity_name' => $je->narration,
            'entity_meta' => $je->source_module ?: ($je->reference_type ?: 'GENERAL_LEDGER'),
            'amount' => $debitTotal,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $je->entry_number, $ctx['raw']) !== false ? 'entry_number' : ($je->reference_number && stripos((string) $je->reference_number, $ctx['raw']) !== false ? 'reference_number' : 'narration_or_order'),
            'created_at' => ($je->entry_date ?? $je->created_at)?->toIso8601String(),
            'destination_url' => '/admin/accounting/ledger?search=' . urlencode((string) $je->entry_number),
        ];
    }

    private function mapCourierSettlement(CourierSettlement $cs, array $ctx): array
    {
        return [
            'doc_type' => 'courier_settlement',
            'doc_label' => 'Courier Settlement',
            'record_id' => $cs->id,
            'document_number' => $cs->settlement_number,
            'secondary_reference' => $cs->journalEntry?->entry_number,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $cs->status,
            'secondary_status' => $cs->provider,
            'entity_name' => strtoupper((string) $cs->provider) . ' Settlement',
            'entity_meta' => 'PAYOUT RECONCILIATION',
            'amount' => (float) ($cs->actual_payout ?? $cs->expected_payout ?? 0),
            'currency' => 'BDT',
            'match_reason' => 'settlement_number',
            'created_at' => ($cs->settlement_date ?? $cs->created_at)?->toIso8601String(),
            'destination_url' => '/admin/accounting/settlements?search=' . urlencode((string) $cs->settlement_number),
        ];
    }

    private function mapPurchaseOrder(PurchaseOrder $po, array $ctx): array
    {
        return [
            'doc_type' => 'purchase_order',
            'doc_label' => 'Purchase Order',
            'record_id' => $po->id,
            'document_number' => $po->po_number,
            'secondary_reference' => null,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $po->status,
            'secondary_status' => null,
            'entity_name' => $po->vendor?->company_name ?: $po->vendor?->name,
            'entity_meta' => 'PROCUREMENT PO',
            'amount' => (float) $po->total_amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $po->po_number, $ctx['raw']) !== false ? 'po_number' : 'vendor',
            'created_at' => ($po->order_date ?? $po->created_at)?->toIso8601String(),
            'destination_url' => '/admin/purchase-orders?search=' . urlencode((string) $po->po_number),
        ];
    }

    private function mapGoodsReceipt(GoodsReceipt $grn, array $ctx): array
    {
        return [
            'doc_type' => 'goods_receipt',
            'doc_label' => 'Goods Receipt',
            'record_id' => $grn->id,
            'document_number' => $grn->receipt_number,
            'secondary_reference' => $grn->purchaseOrder?->po_number,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $grn->status ?: 'posted',
            'secondary_status' => null,
            'entity_name' => $grn->vendor?->company_name ?: $grn->vendor?->name,
            'entity_meta' => 'GRN RECEIVING',
            'amount' => null,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $grn->receipt_number, $ctx['raw']) !== false ? 'receipt_number' : 'po_or_vendor',
            'created_at' => ($grn->received_date ?? $grn->created_at)?->toIso8601String(),
            'destination_url' => '/admin/goods-receipts?search=' . urlencode((string) $grn->receipt_number),
        ];
    }

    private function mapSupplierInvoice(SupplierInvoice $bill, array $ctx): array
    {
        return [
            'doc_type' => 'supplier_invoice',
            'doc_label' => 'Supplier Bill',
            'record_id' => $bill->id,
            'document_number' => $bill->invoice_number,
            'secondary_reference' => $bill->vendor_invoice_number ?: $bill->purchaseOrder?->po_number,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $bill->status,
            'secondary_status' => $bill->match_status,
            'entity_name' => $bill->vendor?->company_name ?: $bill->vendor?->name,
            'entity_meta' => $bill->vendor?->vendor_code ? "BILL ({$bill->vendor->vendor_code})" : 'SUPPLIER BILL',
            'amount' => (float) $bill->total_amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $bill->invoice_number, $ctx['raw']) !== false
                ? 'invoice_number'
                : (stripos((string) $bill->vendor_invoice_number, $ctx['raw']) !== false ? 'vendor_invoice_number' : 'po_grn_or_vendor'),
            'created_at' => ($bill->invoice_date ?? $bill->created_at)?->toIso8601String(),
            'destination_url' => '/admin/supplier-invoices/' . $bill->id,
        ];
    }

    private function mapSupplierPayment(SupplierPayment $sp, array $ctx): array
    {
        $poNum = $sp->purchaseOrder?->po_number;
        $isAdvance = $sp->payment_type === 'advance';
        $tab = $isAdvance ? 'advances' : 'vouchers';

        return [
            'doc_type' => 'supplier_payment',
            'doc_label' => $isAdvance ? 'Supplier Advance' : 'Supplier Payment',
            'record_id' => $sp->id,
            'document_number' => $sp->payment_number,
            'secondary_reference' => $sp->reference_number ?: $poNum,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $sp->status ?: 'posted',
            'secondary_status' => $sp->payment_method,
            'entity_name' => $sp->vendor?->company_name ?: $sp->vendor?->name,
            'entity_meta' => $isAdvance ? 'SUPPLIER ADVANCE (1150)' : 'A/P SETTLEMENT',
            'amount' => (float) $sp->amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $sp->payment_number, $ctx['raw']) !== false ? 'payment_number' : 'reference_or_vendor',
            'created_at' => ($sp->payment_date ?? $sp->created_at)?->toIso8601String(),
            'destination_url' => "/admin/accounting/payables?tab={$tab}&search=" . urlencode((string) $sp->payment_number),
        ];
    }

    private function mapPurchaseReturn(PurchaseReturn $ret, array $ctx): array
    {
        return [
            'doc_type' => 'purchase_return',
            'doc_label' => 'Purchase Return',
            'record_id' => $ret->id,
            'document_number' => $ret->return_number,
            'secondary_reference' => $ret->goodsReceipt?->receipt_number ?: $ret->supplierInvoice?->invoice_number,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $ret->status ?: 'draft',
            'secondary_status' => $ret->settlement_target ?: $ret->reason_category,
            'entity_name' => $ret->vendor?->company_name ?: $ret->vendor?->name,
            'entity_meta' => $ret->vendor?->vendor_code ? "PRET ({$ret->vendor->vendor_code})" : 'PURCHASE RETURN',
            'amount' => (float) $ret->total_vendor_credit,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $ret->return_number, $ctx['raw']) !== false ? 'return_number' : 'grn_bill_or_vendor',
            'created_at' => ($ret->return_date ?? $ret->created_at)?->toIso8601String(),
            'destination_url' => '/admin/purchase-returns/' . $ret->id,
        ];
    }

    private function mapSupplierAdjustment(SupplierAdjustment $adj, array $ctx): array
    {
        return [
            'doc_type' => 'supplier_adjustment',
            'doc_label' => 'Supplier Adjustment',
            'record_id' => $adj->id,
            'document_number' => $adj->adjustment_number,
            'secondary_reference' => $adj->supplierInvoice?->invoice_number ?: ($adj->purchaseReturn?->return_number ?: $adj->relatedSupplierPayment?->payment_number),
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $adj->status ?: 'draft',
            'secondary_status' => $adj->adjustment_type,
            'entity_name' => $adj->vendor?->company_name ?: $adj->vendor?->name,
            'entity_meta' => strtoupper(str_replace('_', ' ', (string) $adj->adjustment_type)),
            'amount' => (float) $adj->amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $adj->adjustment_number, $ctx['raw']) !== false ? 'adjustment_number' : 'ref_or_vendor',
            'created_at' => ($adj->adjustment_date ?? $adj->created_at)?->toIso8601String(),
            'destination_url' => '/admin/supplier-adjustments/' . $adj->id,
        ];
    }

    private function mapExpense(Expense $ex, array $ctx): array
    {
        return [
            'doc_type' => 'expense',
            'doc_label' => 'Operating Expense',
            'record_id' => $ex->id,
            'document_number' => $ex->expense_number,
            'secondary_reference' => $ex->reference_number,
            'related_order_id' => null,
            'related_order_number' => null,
            'status' => $ex->status ?: 'posted',
            'secondary_status' => $ex->payment_method,
            'entity_name' => $ex->payee_name ?: $ex->title,
            'entity_meta' => $ex->title,
            'amount' => (float) $ex->amount,
            'currency' => 'BDT',
            'match_reason' => stripos((string) $ex->expense_number, $ctx['raw']) !== false ? 'expense_number' : 'title_or_payee',
            'created_at' => ($ex->expense_date ?? $ex->created_at)?->toIso8601String(),
            'destination_url' => '/admin/expenses?search=' . urlencode((string) $ex->expense_number),
        ];
    }

    private function mapLead(Lead $lead, array $ctx, bool $canOpenOrder): array
    {
        return [
            'doc_type' => 'lead',
            'doc_label' => 'Checkout Lead',
            'record_id' => $lead->id,
            'document_number' => "LEAD-{$lead->id}",
            'secondary_reference' => $lead->convertedOrder?->order_number,
            'related_order_id' => $canOpenOrder ? $lead->converted_order_id : null,
            'related_order_number' => $lead->convertedOrder?->order_number,
            'status' => $lead->status ?: 'new',
            'secondary_status' => null,
            'entity_name' => $lead->name,
            'entity_meta' => $lead->city ?: 'ABANDONED CHECKOUT',
            'amount' => (float) ($lead->total_amount ?? 0),
            'currency' => 'BDT',
            'match_reason' => $lead->converted_order_id ? 'converted_order_or_lead' : 'lead_contact',
            'created_at' => $lead->created_at?->toIso8601String(),
            'destination_url' => '/admin/leads?search=' . urlencode((string) ($lead->name ?: $lead->id)),
        ];
    }
}
