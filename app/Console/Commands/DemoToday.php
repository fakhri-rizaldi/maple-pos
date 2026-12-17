<?php

namespace App\Console\Commands;

use Database\Seeders\DemoHistorySeeder;
use Illuminate\Console\Command;

class DemoToday extends Command
{
    protected $signature = 'maple:demo-today {--check : Only show what would be deleted} {--until= : Fill the day up to this time, e.g. 16:00, even when it is still to come}';

    protected $description = "Replace today's sales with fake ones for a demo, on the menu that exists; other data stays untouched";

    public function handle(DemoHistorySeeder $seeder): int
    {
        $now = $seeder->todaysSales();
        $rp = fn (int $n) => 'Rp '.number_format($n, 0, ',', '.');
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this site';
        $this->line("Today's sales on {$host}, which this command DELETES:");
        $this->table(['Orders', 'Bills', 'Payments', 'Shifts', 'Paid'], [[$now['orders']->count(), $now['bills']->count(), $now['payments']->count(), $now['shifts']->count(), $rp($now['total'])]]);
        $this->line('Not touched: menu, stock levels, customers, attendance, staff, settings and every other day.');
        if ($this->option('check')) {
            return self::SUCCESS;
        }
        $until = $this->option('until');
        if ($until !== null && ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $until)) {
            $this->error('--until needs a time such as 16:00.');

            return self::FAILURE;
        }
        $until !== null && $this->line("The day is filled up to {$until}, also when that is later than now.");
        // Deleting sales must be deliberate, above all on a live outlet: the site has to be named.
        if (trim((string) $this->ask("Type {$host} to delete them and fill today with demo sales")) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }
        try {
            $made = $seeder->today($until);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' Nothing changed.');

            return self::FAILURE;
        }
        $this->info("Done: {$made['orders']} orders, {$rp($made['total'])} paid today. No shift is open.");

        return self::SUCCESS;
    }
}
