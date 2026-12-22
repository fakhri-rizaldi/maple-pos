<?php

namespace App\Http\Controllers;

use App\Jobs\RunInsights;
use App\Models\InsightCard;
use App\Models\InsightRun;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\CostBreakdown;
use App\Services\Insights\Forecast;
use App\Services\Insights\Params;
use App\Services\Insights\Staffing;
use App\Services\Restock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/** Reports > Insights & Forecast: the last good run. Every figure was calculated by App\Services\Insights\Run; only the days on screen are picked here. */
class InsightController extends Controller
{
    /** A Refresh that no worker has started yet: ['after' => last run id, 'at' => timestamp]. The run's own row only appears when it starts. */
    private const QUEUED = 'insights:queued';

    /** Longer than this in the queue means nobody is working on it. */
    private const SLOW_SECONDS = 60;

    /** The weekly run missed its turn when the last good one is older than this. */
    private const STALE_DAYS = 8;

    /** Where a card can be acted on, in order of preference: card template => [[permission, url, screen]]. */
    private const ACTIONS = [
        'opportunity' => [['master.bundles', '/menu?view=bundles', 'Bundles']],
        'warning' => [['stock.receive', '/goods-receipts', 'Goods Receipt'], ['master.ingredients', '/ingredients', 'Master Ingredients']],
        'risk_cost' => [['master.menu', '/menu', 'Menu List']],
        'risk_price' => [['master.menu', '/menu', 'Menu List']],
        'busiest' => [['staff.attendance', '/reports/attendance', 'Attendance']],
        'above' => [['reports.sales', '/reports/sales', 'Sales Report']],
        'below' => [['reports.sales', '/reports/sales', 'Sales Report']],
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $run = InsightRun::lastGood();
        $today = BusinessDay::date();
        $overview = $run ? Forecast::overview($run, $today) : null;
        $params = Params::current();

        return Inertia::render('reports/insights', [
            'today' => $today->toDateString(),
            'run' => $run ? [
                'at' => $run->finished_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'),
                'date' => $run->business_date->toDateString(),
                'weeks' => min($run->result['history_weeks'], $run->params['forecast']['history_weeks']),
                'accuracy_weeks' => $run->params['forecast']['accuracy_weeks'],
                'gemini' => $run->text_source === 'gemini',
                // Gemini was asked and some cards still have the template text.
                'gemini_missing' => ($run->result['gemini_asked'] ?? false) ? $run->cards->where('source', 'template')->count() : 0,
                'stale' => $run->finished_at < now()->subDays(self::STALE_DAYS),
                'missing' => $run->result['missing'],
                // The card text is written once per run with the numbers in it: stock cards say how much is left, margin cards the HPP.
                'cards' => $run->cards->filter(fn (InsightCard $c) => match (true) {
                    str_starts_with($c->payload['template'], 'warning') => $user->can('stock.history'),
                    str_starts_with($c->payload['template'], 'risk_') => $user->can('costs.manage'),
                    default => true,
                })->values()->map(fn (InsightCard $c) => $c->only('id', 'type', 'title', 'body', 'confidence') + ['orders' => $c->payload['numbers']['orders_a'] ?? null, 'action' => self::action($user, $c->payload['template'])])->all(),
                'heatmap' => $run->result['heatmap'],
                'staffing' => Staffing::pick($run->result['staffing'], $today, $overview['busiest']['date'] ?? null, $run->params['staff']['max_rows']),
            ] : null,
            'overview' => $overview,
            // Live, not from the run: the same rows as Goods Receipt. Days left give the stock away, so they need stock.history.
            'ingredients' => $user->can('stock.history') ? Restock::suggestions() : null,
            'refresh' => self::refreshState() + ['can' => $user->can('reports.insights_refresh')],
            // Owner only; the page has no period picker, so it is this month so far.
            'profit' => fn () => $user->can('costs.manage') ? ['from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString()] + CostBreakdown::forPeriod($today->startOfMonth(), $today) : null,
            'schedule' => ucfirst($params->get('schedule.weekly_day')).' '.$params->get('schedule.weekly_time'),
            'can' => ['schedule' => $user->can('staff.attendance'), 'receive' => $user->can('stock.receive')],
        ]);
    }

    public function refresh(): RedirectResponse
    {
        if (! in_array(self::refreshState()['state'], ['queued', 'running'], true) && Cache::add(self::QUEUED, ['after' => (int) InsightRun::max('id'), 'at' => now()->timestamp], (new RunInsights)->uniqueFor)) {
            RunInsights::dispatch('manual');
        }

        return back();
    }

    /** @return array{state: string, slow: bool} state: idle | queued | running | failed (the last run failed, whoever started it) */
    private static function refreshState(): array
    {
        $last = InsightRun::latest('id')->first(['id', 'status', 'started_at']);
        $queued = Cache::get(self::QUEUED);
        if ($queued && $last && $last->id > $queued['after']) {
            Cache::forget(self::QUEUED);
            $queued = null;
        }
        // A run still "running" after the job's lock ran out was killed; the next run marks it as failed.
        $alive = $last?->status === 'running' && $last->started_at > now()->subSeconds((new RunInsights)->uniqueFor);

        return [
            'state' => match (true) {
                $alive => 'running',
                $queued !== null => 'queued',
                in_array($last?->status, ['failed', 'running'], true) => 'failed',
                default => 'idle',
            },
            'slow' => ! $alive && $queued !== null && now()->timestamp - $queued['at'] >= self::SLOW_SECONDS,
        ];
    }

    private static function action(User $user, string $template): ?array
    {
        foreach (self::ACTIONS[$template] ?? [] as [$permission, $url, $label]) {
            if ($user->can($permission)) {
                return ['url' => $url, 'label' => $label];
            }
        }

        return null;
    }
}
