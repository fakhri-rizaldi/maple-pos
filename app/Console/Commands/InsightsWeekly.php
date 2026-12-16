<?php

namespace App\Console\Commands;

use App\Jobs\RunInsights;
use Illuminate\Console\Command;

class InsightsWeekly extends Command
{
    protected $signature = 'insights:weekly';

    protected $description = 'Queue the weekly Insights & Forecast run (forecasts, busy hours, staffing, cards)';

    public function handle(): int
    {
        RunInsights::dispatch();
        $this->info('Insights run queued.');

        return self::SUCCESS;
    }
}
