<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase 15 (P15.6): Daily automated PostgreSQL backup + GFS retention pruning (02:00 WIB)
Schedule::command('maarif:db:backup --prune')
    ->dailyAt('02:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();

// Phase 15 (P15.5): Weekly pruning of expired failed_jobs entries older than 7 days (Sunday 03:00 WIB)
Schedule::command('maarif:queue:prune-failed --hours=168')
    ->weeklyOn(0, '03:00')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
