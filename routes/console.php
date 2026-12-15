<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automated Scheduled Website & Database Backups (Daily / Weekly / Monthly / Custom Days)
Schedule::command('backup:run-scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Server-side Auto Submission for expired online exams
Schedule::command('exams:auto-submit-expired')
    ->everyMinute()
    ->withoutOverlapping();

// Prune expired Sanctum personal access tokens daily to keep table lean at scale
Schedule::command('sanctum:prune-expired --hours=24')
    ->daily();
