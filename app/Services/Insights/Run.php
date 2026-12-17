<?php

namespace App\Services\Insights;

use App\Models\InsightCard;
use App\Models\InsightRun;
use App\Services\BusinessDay;
use App\Services\Notify;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** One run of Insights & Forecast: calculate, then store everything at once. A run that fails leaves only its error, so the last good run stays on the page. */
class Run
{
    /** A run still `running` after this long was killed (the job itself stops far earlier). */
    private const DEAD_MINUTES = 10;

    /** A weekly run is made up to this long after its time, so a scheduler that was down does not skip a week. */
    private const LOOKBACK_HOURS = 24;

    /** @param  string  $kind  weekly | manual. Returns null when another run is going on. */
    public static function execute(string $kind): ?InsightRun
    {
        InsightRun::where('status', 'running')->where('started_at', '<', now()->subMinutes(self::DEAD_MINUTES))->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'Interrupted']);
        $params = Params::current();
        $today = BusinessDay::date();
        try {
            $run = DB::transaction(fn () => InsightRun::forceCreate(['kind' => $kind, 'status' => 'running', 'business_date' => $today->toDateString(), 'params' => $params->all(), 'started_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        try {
            $forecast = new Forecast($params, $today);
            $items = $forecast->items();
            $cards = Narrator::write(Cards::build($forecast, $items), $params); // a slow call: outside the transaction below
            $result = [
                'missing' => $forecast->missing(),
                'history_weeks' => $forecast->weeks,
                'accuracy_pct' => ($error = $forecast->accuracy()) === null ? null : round($error, 1),
                'confidence' => $forecast->confidence(),
                'heatmap' => Heatmap::grid($forecast),
                'staffing' => Staffing::rows($forecast),
                'gemini_asked' => Narrator::on($params),
            ];
            $rows = self::forecasts($run, $forecast, $items);

            DB::transaction(function () use ($run, $rows, $cards, $result) {
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('insight_forecasts')->insert($chunk);
                }
                foreach ($cards as $n => $card) {
                    InsightCard::forceCreate(['run_id' => $run->id, 'sort' => $n] + $card);
                }
                $run->forceFill(['status' => 'success', 'result' => $result, 'text_source' => in_array('gemini', array_column($cards, 'source')) ? 'gemini' : 'template', 'finished_at' => now()])->save();
            });
            // Refresh is watched on the page itself; a first week without enough history has nothing to read yet.
            $kind === 'weekly' && $forecast->enough() && Notify::event('weekly_insights', ['title' => 'Weekly insights are ready', 'detail' => "This week's summary · ".$today->startOfWeek()->format('j M').' – '.$today->endOfWeek()->format('j M'),
                'action' => ['label' => 'Open', 'url' => '/reports/insights']], 'week:'.self::weeklyAt()->startOfWeek()->toDateString());
        } catch (Throwable $e) {
            report($e);
            self::fail($e->getMessage());
        }

        return $run->refresh();
    }

    /** Marks the run going on as failed; also called by the job when the worker stopped it. */
    public static function fail(?string $error): void
    {
        InsightRun::where('status', 'running')->update(['status' => 'failed', 'finished_at' => now(), 'error' => Str::limit($error ?? 'Unknown error', 1000)]);
    }

    /** Whether this week's run is due: its moment (parameters, Asia/Jakarta) has passed and no weekly run started since. */
    public static function due(): bool
    {
        $at = self::weeklyAt();

        return now() < $at->addHours(self::LOOKBACK_HOURS) && ! InsightRun::where('kind', 'weekly')->where('started_at', '>=', $at)->exists();
    }

    /** Whether a weekly run succeeded since this week's moment. */
    public static function doneThisWeek(): bool
    {
        return InsightRun::where('kind', 'weekly')->where('status', 'success')->where('started_at', '>=', self::weeklyAt())->exists();
    }

    /** The latest moment a weekly run was due (parameters, Asia/Jakarta). */
    private static function weeklyAt(): CarbonImmutable
    {
        $now = CarbonImmutable::now('Asia/Jakarta');
        $p = Params::current();
        $at = $now->startOfWeek()->addDays(array_search($p->get('schedule.weekly_day'), Params::DAYS, true))->setTimeFromTimeString($p->get('schedule.weekly_time'));

        return $at > $now ? $at->subWeek() : $at;
    }

    /** Rows for insight_forecasts, from tomorrow on: every stored forecast was made before its day. Closed days have no row. */
    private static function forecasts(InsightRun $run, Forecast $f, array $items): array
    {
        if (! $f->enough()) {
            return [];
        }
        $series = [['sales', null, $f->model($f->sales, 'sales:')], ['orders', null, $f->model($f->orders, 'orders:')]];
        foreach ($items as $id => $i) {
            $series[] = ['portions', $id, $i['model']];
        }
        $rows = [];
        foreach ($series as [$metric, $item, $model]) {
            for ($n = 1; $n <= $f->p->get('forecast.horizon_days'); $n++) {
                $day = $f->today->addDays($n);
                if ($on = Forecast::on($model, $day)) {
                    $rows[] = ['run_id' => $run->id, 'date' => $day->toDateString(), 'metric' => $metric, 'menu_item_id' => $item] + array_map(fn ($v) => round($v, 2), $on);
                }
            }
        }

        return $rows;
    }
}
