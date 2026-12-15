<?php

namespace App\Console\Commands;

use Database\Seeders\DemoHistorySeeder;
use Illuminate\Console\Command;

class DemoHistory extends Command
{
    protected $signature = 'maple:demo-history {--days=14 : Business days back from today} {--fresh : Delete earlier demo history first}';

    protected $description = 'Fill Order History, Shift Logs and Sales Report with fake history for demos (needs MAPLE_DEMO_DATA=true)';

    public function handle(DemoHistorySeeder $seeder): int
    {
        if (! config('maple.demo_data')) {
            $this->error('Refused: set MAPLE_DEMO_DATA=true to allow demo data.');

            return self::FAILURE;
        }
        if ($this->option('fresh')) {
            $seeder->fresh();
        } elseif ($seeder->exists()) {
            $this->warn('Demo history already exists. Use --fresh to rebuild it.');

            return self::SUCCESS;
        }
        $seeder->run((int) $this->option('days'));
        $this->info('Demo history created.');

        return self::SUCCESS;
    }
}
