<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Closes forgotten clock-outs once their business day is over (also done lazily on every clock-in and read, so a stopped scheduler blocks nobody).
Schedule::command('attendance:auto-close')->hourly();

Schedule::command('notifications:prune')->dailyAt('03:30');
