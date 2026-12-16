<?php

namespace App\Console\Commands;

use Database\Seeders\DemoHistorySeeder;
use Illuminate\Console\Command;

class DemoToday extends Command
{
    protected $signature = 'maple:demo-today {--check : Only show what would be deleted}';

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
        // Deleting sales must be deliberate, above all on a live outlet: the site has to be named.
        if (trim((string) $this->ask("Type {$host} to delete them and fill today with demo sales")) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }
        try {
            $made = $seeder->today();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' Nothing changed.');

            return self::FAILURE;
        }
        $this->info("Done: {$made['orders']} orders, {$rp($made['total'])} paid today. No shift is open.");

        return self::SUCCESS;
    }
}
