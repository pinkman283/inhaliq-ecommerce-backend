<?php

namespace App\Jobs;

use App\Models\ConversionDispatch;
use App\Services\Tracking\ConversionDispatcherService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchServerConversionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Allow 4 total attempts (initial + 3 retries with backoff [30, 120, 600] seconds).
     */
    public int $tries = 4;

    /**
     * Exponential backoff intervals (seconds) for transient 429/5xx/network failures.
     *
     * @var array<int, int>
     */
    public array $backoff = [30, 120, 600];

    public int $timeout = 30;

    /**
     * @param array<string, mixed> $context Zero-PII numeric/item context only.
     */
    public function __construct(
        public int $dispatchId,
        public array $context = []
    ) {
        $this->onConnection((string) config('services.tracking.queue_connection', 'database'));
        $this->onQueue((string) config('services.tracking.queue_name', 'tracking'));
    }

    public function handle(ConversionDispatcherService $dispatcher): void
    {
        $result = $dispatcher->processDispatch($this->dispatchId, $this->context);
        if (!$result) {
            return;
        }

        if (
            $result->status === ConversionDispatch::STATUS_FAILED
            && $result->next_retry_at !== null
            && $result->attempts < $dispatcher->maxAttempts()
        ) {
            $delaySeconds = max(30, now()->diffInSeconds($result->next_retry_at, false));
            $this->release($delaySeconds);
        }
    }
}
