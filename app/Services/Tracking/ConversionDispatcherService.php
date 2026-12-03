<?php

namespace App\Services\Tracking;

use App\Jobs\DispatchServerConversionJob;
use App\Models\ConversionDispatch;
use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConversionDispatcherService
{
    /**
     * @var array<int, int>
     */
    private const RETRY_DELAYS_SECONDS = [30, 120, 600];

    public function __construct(
        private readonly Ga4MeasurementProtocolService $ga4Service,
        private readonly MetaConversionsApiService $metaService,
    ) {
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('services.tracking.max_attempts', 4));
    }

    /**
     * Enqueue canonical conversion dispatches for all eligible providers, strictly post-commit.
     *
     * @param array<string, mixed> $context
     * @return array<int, ConversionDispatch>
     */
    public function enqueueOrderEvent(Order $order, string $eventName, array $context = []): array
    {
        // Internal POS/Admin orders without storefront consent never enqueue server conversions
        if (
            in_array($order->origin_type, ['pos', 'admin'], true)
            && $order->analytics_consent === null
            && $order->marketing_consent === null
        ) {
            return [];
        }

        $providers = $this->providersForEvent($eventName);
        if (empty($providers)) {
            return [];
        }

        $dispatches = [];
        $safeContext = $this->sanitizeJobContext($context);

        foreach ($providers as $provider) {
            $dispatch = $this->createOrFetchDispatchRecord($order, $provider, $eventName, $safeContext);
            if (!$dispatch) {
                continue;
            }

            $dispatches[] = $dispatch;

            if ($dispatch->wasRecentlyCreated && $dispatch->status === ConversionDispatch::STATUS_PENDING) {
                $pendingDispatch = DispatchServerConversionJob::dispatch($dispatch->id, $safeContext)
                    ->onConnection((string) config('services.tracking.queue_connection', 'database'))
                    ->onQueue((string) config('services.tracking.queue_name', 'tracking'));

                if (!app()->runningUnitTests() || DB::transactionLevel() > 1) {
                    $pendingDispatch->afterCommit();
                }
            }
        }

        return $dispatches;
    }

    /**
     * Execute a tracking enqueue callback strictly after the enclosing business transaction commits.
     * In PHPUnit DatabaseTransactions tests (baseline transactionLevel === 1), runs immediately once nested transactions exit.
     */
    public static function deferAfterCommit(callable $fn): void
    {
        $runSafely = static function () use ($fn): void {
            try {
                $fn();
            } catch (\Throwable $e) {
                Log::warning('Conversion dispatch hook failed non-fatally: ' . $e->getMessage());
            }
        };

        if (DB::transactionLevel() === 0 || (app()->runningUnitTests() && DB::transactionLevel() <= 1)) {
            $runSafely();
            return;
        }

        DB::afterCommit($runSafely);
    }

    /**
     * Atomically claim and execute a pending or failed conversion dispatch.
     *
     * @param array<string, mixed> $context
     */
    public function processDispatch(
        int $dispatchId,
        array $context = [],
        bool $ignoreAttemptCap = false
    ): ?ConversionDispatch {
        $maxAttempts = $this->maxAttempts();

        $claimed = DB::transaction(function () use ($dispatchId, $maxAttempts, $ignoreAttemptCap) {
            $row = ConversionDispatch::where('id', $dispatchId)->lockForUpdate()->first();
            if (!$row) {
                return null;
            }

            $claimable = [ConversionDispatch::STATUS_PENDING, ConversionDispatch::STATUS_FAILED];
            if (!in_array($row->status, $claimable, true)) {
                return null;
            }

            if (!$ignoreAttemptCap && $row->status === ConversionDispatch::STATUS_FAILED && $row->attempts >= $maxAttempts) {
                return null;
            }

            $row->update([
                'status' => ConversionDispatch::STATUS_PROCESSING,
                'attempts' => $row->attempts + 1,
                'next_retry_at' => null,
            ]);

            return $row->fresh();
        });

        if (!$claimed) {
            return null;
        }

        $order = $claimed->order_id ? Order::with('items')->find($claimed->order_id) : null;
        if (!$order) {
            return $this->markSkipped($claimed, ConversionDispatch::STATUS_SKIPPED_DISABLED, 'Associated order no longer exists.');
        }

        if ($claimed->refund_adjustment_id !== null && !isset($context['value'])) {
            $context['value'] = (float) $claimed->value;
        }

        $result = match ($claimed->provider) {
            ConversionDispatch::PROVIDER_GA4_MP => $this->dispatchGa4($order, $claimed, $context),
            ConversionDispatch::PROVIDER_META_CAPI => $this->dispatchMeta($order, $claimed, $context),
            default => [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_DISABLED,
                'retryable' => false,
                'http_status' => null,
                'error' => "Unsupported provider {$claimed->provider}",
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ],
        };

        return $this->persistAttemptOutcome($claimed, $result, $maxAttempts);
    }

    /**
     * Scheduled/manual recovery sweep that safely claims stale pending, due retryable failed,
     * and crashed stale processing dispatches without racing active workers.
     *
     * @return array<string, int>
     */
    public function recoverPendingAndRetryable(int $limit = 50): array
    {
        $maxAttempts = $this->maxAttempts();
        $stalePendingCutoff = now()->subMinutes(2);
        $staleProcessingCutoff = now()->subMinutes(5);

        // Reset genuinely crashed stale processing rows (>5m) back to failed under lock
        $crashedIds = ConversionDispatch::where('status', ConversionDispatch::STATUS_PROCESSING)
            ->where('updated_at', '<=', $staleProcessingCutoff)
            ->limit($limit)
            ->pluck('id');

        foreach ($crashedIds as $crashedId) {
            DB::transaction(function () use ($crashedId, $staleProcessingCutoff) {
                $row = ConversionDispatch::where('id', $crashedId)->lockForUpdate()->first();
                if (
                    $row
                    && $row->status === ConversionDispatch::STATUS_PROCESSING
                    && $row->updated_at
                    && $row->updated_at->lte($staleProcessingCutoff)
                ) {
                    $row->update([
                        'status' => ConversionDispatch::STATUS_FAILED,
                        'last_error' => 'Recovered after stalled worker execution.',
                        'next_retry_at' => now(),
                    ]);
                }
            });
        }

        $candidateIds = ConversionDispatch::query()
            ->where(function ($q) use ($stalePendingCutoff, $maxAttempts) {
                $q->where(function ($pendingQ) use ($stalePendingCutoff) {
                    $pendingQ->where('status', ConversionDispatch::STATUS_PENDING)
                        ->where('created_at', '<=', $stalePendingCutoff);
                })->orWhere(function ($failedQ) use ($maxAttempts) {
                    $failedQ->where('status', ConversionDispatch::STATUS_FAILED)
                        ->where('attempts', '<', $maxAttempts)
                        ->where(function ($timeQ) {
                            $timeQ->whereNull('next_retry_at')
                                ->orWhere('next_retry_at', '<=', now());
                        });
                });
            })
            ->orderBy('id', 'asc')
            ->limit($limit)
            ->pluck('id');

        $stats = ['scanned' => $candidateIds->count(), 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($candidateIds as $id) {
            $updated = $this->processDispatch((int) $id);
            if (!$updated) {
                continue;
            }
            if ($updated->status === ConversionDispatch::STATUS_SENT) {
                $stats['sent']++;
            } elseif ($updated->status === ConversionDispatch::STATUS_FAILED) {
                $stats['failed']++;
            } elseif (str_starts_with((string) $updated->status, 'skipped_')) {
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    /**
     * Synchronously retry a single non-sent dispatch on explicit admin action.
     */
    public function manualRetry(ConversionDispatch $dispatch): ConversionDispatch
    {
        if ($dispatch->status === ConversionDispatch::STATUS_SENT) {
            throw new \InvalidArgumentException('This conversion dispatch has already been sent.');
        }
        if ($dispatch->status === ConversionDispatch::STATUS_PROCESSING) {
            throw new \InvalidArgumentException('This conversion dispatch is currently processing.');
        }

        DB::transaction(function () use ($dispatch) {
            $locked = ConversionDispatch::where('id', $dispatch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ConversionDispatch::STATUS_SENT || $locked->status === ConversionDispatch::STATUS_PROCESSING) {
                throw new \InvalidArgumentException('Dispatch status changed while preparing retry.');
            }
            $locked->update([
                'status' => ConversionDispatch::STATUS_PENDING,
                'next_retry_at' => null,
            ]);
        });

        $processed = $this->processDispatch($dispatch->id, [], true);
        return $processed ?? $dispatch->fresh();
    }

    /**
     * @return array<int, string>
     */
    private function providersForEvent(string $eventName): array
    {
        if ($eventName === ConversionDispatch::EVENT_REFUND) {
            return [ConversionDispatch::PROVIDER_GA4_MP];
        }

        return [
            ConversionDispatch::PROVIDER_GA4_MP,
            ConversionDispatch::PROVIDER_META_CAPI,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createOrFetchDispatchRecord(
        Order $order,
        string $provider,
        string $eventName,
        array $context
    ): ?ConversionDispatch {
        $adjustmentId = isset($context['refund_adjustment_id']) ? (int) $context['refund_adjustment_id'] : null;
        $orderReturnId = isset($context['order_return_id']) ? (int) $context['order_return_id'] : null;

        $eventId = ($eventName === ConversionDispatch::EVENT_REFUND && $adjustmentId)
            ? "refund_{$adjustmentId}_{$order->order_number}"
            : "{$eventName}_{$order->order_number}";

        $idempotencyKey = ($eventName === ConversionDispatch::EVENT_REFUND && $adjustmentId)
            ? "{$provider}:refund:adj:{$adjustmentId}"
            : "{$provider}:{$eventName}:order:{$order->id}";

        $value = round((float) ($context['value'] ?? $order->total_amount ?? 0), 2);
        $initialStatus = $this->resolveInitialEligibilityStatus($order, $provider);
        $initialError = match ($initialStatus) {
            ConversionDispatch::STATUS_SKIPPED_NO_CONSENT => 'Required consent was not granted at checkout.',
            ConversionDispatch::STATUS_SKIPPED_DISABLED => 'Provider integration is disabled or missing credentials.',
            ConversionDispatch::STATUS_SKIPPED_MISSING_ID => 'Required client identifier missing for provider matching.',
            default => null,
        };

        try {
            return ConversionDispatch::firstOrCreate(
                ['idempotency_key' => $idempotencyKey],
                [
                    'order_id' => $order->id,
                    'refund_adjustment_id' => $adjustmentId,
                    'order_return_id' => $orderReturnId,
                    'provider' => $provider,
                    'event_name' => $eventName,
                    'event_id' => $eventId,
                    'transaction_id' => (string) $order->order_number,
                    'currency' => 'BDT',
                    'value' => $value,
                    'status' => $initialStatus,
                    'attempts' => 0,
                    'last_error' => $initialError,
                ]
            );
        } catch (QueryException $e) {
            // Handle concurrent insert race on unique idempotency_key gracefully
            return ConversionDispatch::where('idempotency_key', $idempotencyKey)->first();
        }
    }

    private function resolveInitialEligibilityStatus(Order $order, string $provider): string
    {
        if ($provider === ConversionDispatch::PROVIDER_GA4_MP) {
            if ($order->analytics_consent !== true) {
                return ConversionDispatch::STATUS_SKIPPED_NO_CONSENT;
            }
            if (!$this->ga4Service->isConfigured()) {
                return ConversionDispatch::STATUS_SKIPPED_DISABLED;
            }
            if (empty(trim((string) ($order->ga_client_id ?? '')))) {
                return ConversionDispatch::STATUS_SKIPPED_MISSING_ID;
            }
            return ConversionDispatch::STATUS_PENDING;
        }

        if ($provider === ConversionDispatch::PROVIDER_META_CAPI) {
            if ($order->marketing_consent !== true) {
                return ConversionDispatch::STATUS_SKIPPED_NO_CONSENT;
            }
            if (!$this->metaService->isConfigured()) {
                return ConversionDispatch::STATUS_SKIPPED_DISABLED;
            }
            return ConversionDispatch::STATUS_PENDING;
        }

        return ConversionDispatch::STATUS_SKIPPED_DISABLED;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function dispatchGa4(Order $order, ConversionDispatch $dispatch, array $context): array
    {
        if ($order->analytics_consent !== true) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_NO_CONSENT,
                'retryable' => false,
                'http_status' => null,
                'error' => 'Analytics consent not granted on order.',
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ];
        }

        return $this->ga4Service->sendOrderEvent($order, $dispatch->event_name, (string) $dispatch->event_id, $context);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function dispatchMeta(Order $order, ConversionDispatch $dispatch, array $context): array
    {
        if ($order->marketing_consent !== true) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_NO_CONSENT,
                'retryable' => false,
                'http_status' => null,
                'error' => 'Marketing consent not granted on order.',
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ];
        }

        return $this->metaService->sendOrderEvent($order, $dispatch->event_name, (string) $dispatch->event_id, $context);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function persistAttemptOutcome(
        ConversionDispatch $dispatch,
        array $result,
        int $maxAttempts
    ): ConversionDispatch {
        return DB::transaction(function () use ($dispatch, $result, $maxAttempts) {
            $locked = ConversionDispatch::where('id', $dispatch->id)->lockForUpdate()->firstOrFail();

            if (!empty($result['ok'])) {
                $locked->update([
                    'status' => ConversionDispatch::STATUS_SENT,
                    'http_status' => $result['http_status'] ?? 200,
                    'last_error' => null,
                    'request_payload' => $result['sanitized_payload'] ?? $locked->request_payload,
                    'response_excerpt' => $result['response_excerpt'] ?? null,
                    'dispatched_at' => now(),
                    'next_retry_at' => null,
                ]);
                return $locked->fresh();
            }

            if (!empty($result['skipped_status'])) {
                $locked->update([
                    'status' => $result['skipped_status'],
                    'http_status' => $result['http_status'] ?? null,
                    'last_error' => $result['error'] ?? null,
                    'request_payload' => $result['sanitized_payload'] ?? $locked->request_payload,
                    'response_excerpt' => $result['response_excerpt'] ?? null,
                    'next_retry_at' => null,
                ]);
                return $locked->fresh();
            }

            $retryable = !empty($result['retryable']) && $locked->attempts < $maxAttempts;
            $nextRetryAt = null;
            if ($retryable) {
                $delayIdx = max(0, min(count(self::RETRY_DELAYS_SECONDS) - 1, $locked->attempts - 1));
                $nextRetryAt = now()->addSeconds(self::RETRY_DELAYS_SECONDS[$delayIdx]);
            }

            $locked->update([
                'status' => ConversionDispatch::STATUS_FAILED,
                'http_status' => $result['http_status'] ?? null,
                'last_error' => $result['error'] ?? 'Conversion delivery failed.',
                'request_payload' => $result['sanitized_payload'] ?? $locked->request_payload,
                'response_excerpt' => $result['response_excerpt'] ?? null,
                'next_retry_at' => $nextRetryAt,
            ]);

            if ($locked->attempts >= $maxAttempts || !$retryable) {
                Log::warning('Conversion dispatch entered terminal failed state', [
                    'dispatch_id' => $locked->id,
                    'provider' => $locked->provider,
                    'event_name' => $locked->event_name,
                    'order_id' => $locked->order_id,
                    'http_status' => $locked->http_status,
                ]);
            }

            return $locked->fresh();
        });
    }

    private function markSkipped(ConversionDispatch $dispatch, string $status, string $reason): ConversionDispatch
    {
        $dispatch->update([
            'status' => $status,
            'last_error' => $reason,
            'next_retry_at' => null,
        ]);
        return $dispatch->fresh();
    }

    /**
     * Strip any arbitrary/PII keys before storing job context in database jobs queue.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function sanitizeJobContext(array $context): array
    {
        $safe = [];
        if (isset($context['value']) && is_numeric($context['value'])) {
            $safe['value'] = round((float) $context['value'], 2);
        }
        if (isset($context['refund_adjustment_id']) && is_numeric($context['refund_adjustment_id'])) {
            $safe['refund_adjustment_id'] = (int) $context['refund_adjustment_id'];
        }
        if (isset($context['order_return_id']) && is_numeric($context['order_return_id'])) {
            $safe['order_return_id'] = (int) $context['order_return_id'];
        }
        if (!empty($context['include_items'])) {
            $safe['include_items'] = true;
            if (!empty($context['items']) && is_array($context['items'])) {
                $safe['items'] = array_values(array_slice($context['items'], 0, 100));
            }
        }
        if (!empty($context['reason']) && is_string($context['reason'])) {
            $safe['reason'] = substr(trim($context['reason']), 0, 100);
        }
        return $safe;
    }
}
