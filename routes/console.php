<?php

use App\Services\Insights\Run;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Closes forgotten clock-outs once their business day is over (also done lazily on every clock-in and read, so a stopped scheduler blocks nobody).
Schedule::command('attendance:auto-close')->hourly();

Schedule::command('notifications:prune')->dailyAt('03:30');

// withoutOverlapping(minutes): the lock of a killed run frees itself after that long (the default is 24 hours).
// Notices nobody's request causes. Every job is idempotent (dedupe keys) and only looks a short way back, so a missed run is harmless.
// Times are Asia/Jakarta; jobs that depend on opening hours or the business day check the moment themselves, so a changed setting needs no new schedule.
Schedule::command('notifications:run order-late')->everyMinute()->timezone('Asia/Jakarta')->withoutOverlapping(5);
Schedule::command('notifications:run staff')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(10);
Schedule::command('notifications:run suppliers')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(10);
Schedule::command('notifications:run summary')->everyFiveMinutes()->timezone('Asia/Jakarta')->withoutOverlapping(10);

// The day and time are parameters, read at every check, so a change needs no new schedule.
Schedule::command('insights:weekly')->everyFiveMinutes()->timezone('Asia/Jakarta')->when(fn () => Run::due())->withoutOverlapping(10);
