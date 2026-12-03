<?php

use App\Services\AccountingExceptionMonitorService;
use App\Services\HistoricalInventoryRemediationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('erp:scan-exceptions {--notify}', function (AccountingExceptionMonitorService $monitor) {
    $notify = (bool) $this->option('notify');
    $health = $monitor->runHealthScan($notify);
    $this->info("ERP Health: {$health['overall_status']} | Exceptions: {$health['summary']['total_exceptions']} | Notifications: {$health['summary']['notifications_dispatched']}");
})->purpose('Scan ERP ledgers, subledgers, reconciliations, and fiscal periods for exceptions');

Artisan::command('erp:remediate-historical-inventory {--approve} {--cutover-date=} {--actor-id=}', function (HistoricalInventoryRemediationService $service) {
    $approve = (bool) $this->option('approve');
    $cutoverDate = $this->option('cutover-date') ?: date('Y-m-d');
    if (!$approve) {
        $preview = $service->preview();
        $this->line(json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        return 0;
    }
    $actorId = $this->option('actor-id');
    $actor = $actorId
        ? \App\Models\User::findOrFail((int) $actorId)
        : \App\Models\User::whereIn('role', ['super_admin', 'admin'])->where('status', 'active')->firstOrFail();
    $res = $service->execute($actor, (string) $cutoverDate, true);
    $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    return 0;
})->purpose('Preview or execute approved HIR-4 historical inventory layer & GL 1200 cutover remediation');

Artisan::command('analytics:retry-conversions {--limit=50}', function (\App\Services\Tracking\ConversionDispatcherService $dispatcher) {
    $limit = max(1, min(500, (int) $this->option('limit')));
    $stats = $dispatcher->recoverPendingAndRetryable($limit);
    $this->info("Conversion recovery: scanned={$stats['scanned']} sent={$stats['sent']} failed={$stats['failed']} skipped={$stats['skipped']}");
    return 0;
})->purpose('Recover stale pending or retryable failed server-side conversion dispatches');

Schedule::command('erp:scan-exceptions --notify')->dailyAt('02:00');
Schedule::command('analytics:retry-conversions')->everyFiveMinutes();
