<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reconcile current TV business day every 5 minutes (covers query-builder/child-table updates)
Schedule::command('tv:backfill --days=1')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();
