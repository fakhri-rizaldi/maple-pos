<?php

namespace App\Console\Commands;

use App\Services\AttendanceService;
use Illuminate\Console\Command;

class AttendanceAutoClose extends Command
{
    protected $signature = 'attendance:auto-close';

    protected $description = 'Close forgotten clock-outs whose business day is over (flagged "No clock-out")';

    public function handle(): int
    {
        $this->info('Closed '.AttendanceService::autoClose().' record(s).');

        return self::SUCCESS;
    }
}
