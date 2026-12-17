<?php

namespace App\Console\Commands;

use App\Models\Bill;
use App\Models\Shift;
use Database\Seeders\DemoHistorySeeder;
use Database\Seeders\DemoInsightsSeeder;
use Illuminate\Console\Command;

class DemoInsights extends Command
{
    protected $signature = 'maple:demo-insights {--until= : Fill today up to this time, e.g. 16:00} {--site= : The site name, instead of typing it when asked (to run in the background)}';

    protected $description = 'Rebuild the demo sales (12 weeks and today) so that every card of Insights & Forecast shows';

    public function handle(DemoInsightsSeeder $seeder): int
    {
        $until = $this->option('until');
        if ($until !== null && ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $until)) {
            $this->error('--until needs a time such as 16:00.');

            return self::FAILURE;
        }
        // Left open by an earlier run that was cut off: this run deletes them.
        $real = fn ($q) => $q->whereRaw('idempotency_key::text not like ?', [DemoHistorySeeder::TAG.'%'])->orWhereNull('idempotency_key');
        if (Bill::where('status', 'open')->whereHas('orders', $real)->exists() || Shift::whereNull('closed_at')->where($real)->exists()) {
            $this->error('Close all open bills and the open shift first. Nothing changed.');

            return self::FAILURE;
        }
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this site';
        $this->line("On {$host} this command:");
        $this->line(' - deletes the demo sales of all days and ALL sales of today, then makes 12 weeks and today again;');
        $this->line(' - deletes the earlier Insights runs;');
        $this->line(' - changes the stock of recipe ingredients, makes one nearly run out and buys one at a higher price.');
        $this->line('Sales that staff entered on earlier days, the menu, customers, attendance and settings stay. It takes about 5 minutes: keep this window open.');
        if (trim((string) ($this->option('site') ?? $this->ask("Type {$host} to continue"))) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }
        try {
            $cards = $seeder->run($until, fn (string $m) => $this->line($m));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $text = $cards['text'];
        unset($cards['text']);
        foreach (['opportunity', 'warning', 'risk', 'info'] as $type) {
            $this->line(sprintf('%-12s %s', ucfirst($type), $cards[$type] ?? '(not shown)'));
        }
        $this->info('Done. Text by '.($text === 'gemini' ? 'Gemini' : 'Maple').'.');

        return self::SUCCESS;
    }
}
