<?php

namespace App\Console\Commands;

use Database\Seeders\DemoAttendanceSeeder;
use Illuminate\Console\Command;

class DemoAttendance extends Command
{
    protected $signature = 'maple:demo-attendance {--remove : Take back everything this command added}';

    protected $description = 'Fill this month\'s attendance for the existing staff, for a demo; days that already have something are left alone';

    public function handle(DemoAttendanceSeeder $seeder): int
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this site';
        $this->line($this->option('remove')
            ? 'This removes the demo attendance, leave and schedules this command added. Real records stay.'
            : 'This adds attendance for every active staff member (not the Owner) for this month, up to now, and a schedule for those without one. Existing records and schedules are not changed. Undo with --remove.');
        if (trim((string) $this->ask("Type {$host} to continue")) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }
        if ($this->option('remove')) {
            $this->info("Done: {$seeder->remove()} demo attendance records removed.");

            return self::SUCCESS;
        }
        $made = $seeder->run();
        $this->info("Done: {$made['days']} attendance records for {$made['staff']} staff, {$made['schedules']} schedules added.");

        return self::SUCCESS;
    }
}
