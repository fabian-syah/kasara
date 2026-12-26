<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reconcile recent 2 TV business days every 5 minutes (covers query-builder/bulk updates)
Schedule::command('tv:backfill --days=2')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Deep nightly reconciliation covering 62 days (current + previous full month) after 05:00 WIB rollover
Schedule::command('tv:backfill --days=62')
    ->dailyAt('05:10')
    ->withoutOverlapping()
    ->runInBackground();
