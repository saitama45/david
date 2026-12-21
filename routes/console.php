<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Reconciliation is an explicit operator action; idle schedules must not create POS jobs.

Schedule::command('pos:sync-sales --scheduled')
    ->everyTenSeconds()
    ->withoutOverlapping(10);

// Fallback when a persistent dedicated POS worker is not installed.
Schedule::command('queue:work database --queue=pos-sales --once --tries=1 --timeout=3600')
    ->everyTenSeconds()
    ->withoutOverlapping(70)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/pos-sales-worker.log'));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('imports:requeue-stuck --apply')
    ->everyFifteenMinutes()
    ->withoutOverlapping(20);

// Consume the 'imports' queue from the scheduler so environments without a
// long-lived worker (IIS / shared hosting, where startup.sh never runs) still
// process uploads. --once matches the one-import-at-a-time design in
// ImportQueueService: each run takes a single job, and SAPMasterfileImportJob /
// StoreTransactionImportJob chain the next pending import when they finish.
// Safe to run alongside the persistent worker in startup.sh — dispatchNextPending()
// keeps at most one imports job in flight, so the extra worker just idles.
Schedule::command('queue:work database --queue=imports --once --tries=1 --timeout=3600')
    ->everyMinute()
    ->withoutOverlapping(70)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/queue-worker.log'));

// Expire approved business-rule exception grants that were never used in time.
Schedule::command('rule-exceptions:expire')
    ->everyFifteenMinutes()
    ->withoutOverlapping(15);

// Commit the orders CS missed by their commit cutoff, and remind approvers of orders still waiting.
// startup.sh runs both on Azure, where no scheduler does; each is safe to run twice.
Schedule::command('orders:auto-commit')
    ->everyTwoMinutes()
    ->withoutOverlapping(15);
Schedule::command('orders:remind-approvers')
    ->everyTwoMinutes()
    ->withoutOverlapping(15);

// Clear orphaned 'processing' rows and dispatch the next pending import, so a
// crashed worker cannot leave the queue blocked indefinitely.
Schedule::command('imports:reconcile --apply')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/import-reconciler.log'));
