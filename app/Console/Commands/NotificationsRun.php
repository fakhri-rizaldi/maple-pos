<?php

namespace App\Console\Commands;

use App\Services\ScheduledNotices;
use Illuminate\Console\Command;

class NotificationsRun extends Command
{
    protected $signature = 'notifications:run {job : order-late | staff | suppliers | summary}';

    protected $description = 'Send the notices nobody\'s request causes (late orders, staff late/absent, deliveries and payments due, daily summary)';

    public function handle(): int
    {
        if (! in_array($job = $this->argument('job'), ScheduledNotices::JOBS, true)) {
            $this->error('Unknown job. Use one of: '.implode(', ', ScheduledNotices::JOBS));

            return self::FAILURE;
        }
        ScheduledNotices::run($job);

        return self::SUCCESS;
    }
}
