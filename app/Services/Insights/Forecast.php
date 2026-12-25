<?php

namespace App\Services\Insights;

use App\Models\InsightRun;
use App\Models\Setting;
use App\Services\BusinessDay;
use App\Services\SalesFigures;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The daily forecast (INSIGHTS-FORMULAS §4) for net sales, orders and portions per menu item, and the sales history it is made of.
 * All dates are business days (Y-m-d). History ends yesterday: the running day is not complete. A forecast is baseline × trend; the event
 * factor is 1 until there is an Event Calendar.
 */
class Forecast
{
    /** Completed weeks since the outlet's first sale. */
    public readonly int $weeks;

    /** @var array<string, array{week: int, dow: int}> the days that count: open weekdays since the first sale; week 1 = the last 7 days */
    public readonly array $days;

    /** @var array<string, int> */
    public readonly array $sales;

    /** @var list<object{day: string, hour: int, orders: int, portions: int}> */
    public readonly array $hourly;

    /** @var array<string, int> */
    public readonly array $orders;

    /** @var array<int, array<string, int>> menu item id => day => portions sold, today included */
    public readonly array $portions;

    /** @var array<string, array<string, float>> "metric:item" => day => what was forecast for it before that day */
    private readonly array $past;

    public function __construct(public readonly Params $p, public readonly CarbonImmutable $today)
    {
        $first = DB::table('payments')->whereNull('refunded_at')->min('created_at');
        $age = $first ? max(0, (int) BusinessDay::date(CarbonImmutable::parse($first))->diffInDays($today)) : 0;
        $this->weeks = intdiv($age, 7);

        $span = 7 * max($p->get('forecast.history_weeks'), 2 * $p->get('forecast.trend_window_weeks'), $p->get('forecast.accuracy_weeks'), $p->get('heatmap.weeks'));
        $days = [];
        for ($i = 1; $i <= min($span, $age); $i++) {
            $day = $today->subDays($i);
            self::isOpen($day) && $days[$day->toDateString()] = ['week' => intdiv($i - 1, 7) + 1, 'dow' => $day->dayOfWeekIso];
        }
        $this->days = $days;

        [$from, $to] = [$today->subDays($span), $today->subDay()];
        $this->sales = self::salesByDay($from, $to);
        $date = self::dayOf('orders.created_at');
        $this->hourly = self::soldLines($from, $to)->groupByRaw('1, 2')
            ->selectRaw("$date as day, extract(hour from orders.created_at)::int as hour, count(distinct orders.id) as orders, sum(order_lines.qty) as portions")->get()->all();
        $orders = [];
        foreach ($this->hourly as $h) {
            $orders[$h->day] = ($orders[$h->day] ?? 0) + $h->orders;
        }
        $this->orders = $orders;
        $portions = [];
        foreach (self::soldLines($from, $today)->groupByRaw("order_lines.menu_item_id, $date")->selectRaw("order_lines.menu_item_id as id, $date as day, sum(order_lines.qty) as n")->get() as $r) {
            $portions[$r->id][$r->day] = (int) $r->n;
        }
        $this->portions = $portions;
        $this->past = self::pastForecasts($today->subDays(7 * $p->get('forecast.accuracy_weeks')), $to);
    }

    /** Whether there is enough history to forecast at all (§4.6). */
    public function enough(): bool
    {
        return $this->weeks >= $this->p->get('forecast.min_history_weeks');
    }

    /** Null when there is enough; otherwise why there is no forecast and how many more weeks it takes. */
    public function missing(): ?array
    {
        return $this->enough() ? null : ['reason' => 'not_enough_history', 'weeks_needed' => $this->p->get('forecast.min_history_weeks') - $this->weeks];
    }

    /**
     * Baseline per weekday, trend and range of one daily series.
     *
     * @param  array<string, int>  $series  day => value; a missing day is 0
     * @param  string|null  $since  the first day that counts (a menu item's release)
     * @param  bool  $average  one average for every weekday and no trend (§8: an item too new for a baseline)
     * @return array{baseline: array<int, float>, trend: float, range: array<int, array{float, float}>}
     */
    public function model(array $series, string $key, ?string $since = null, bool $average = false): array
    {
        $days = $since ? array_filter($this->days, fn ($d) => $d >= $since, ARRAY_FILTER_USE_KEY) : $this->days;
        $history = array_filter($days, fn ($d) => $d['week'] <= $this->p->get('forecast.history_weeks'));
        $byDow = [];
        foreach ($history as $date => $d) {
            $byDow[$average ? 0 : $d['dow']][] = [$series[$date] ?? 0, $average ? 1 : self::weight($d['week'], $this->p->get('forecast.weight_bands'))];
        }
        $baseline = array_map(self::weightedAverage(...), $byDow);
        if ($average && $baseline) {
            $baseline = array_fill_keys(Setting::get('open_days'), $baseline[0]);
        }

        $window = $this->p->get('forecast.trend_window_weeks');
        $sum = [0, 0];
        foreach ($days as $date => $d) {
            $d['week'] <= 2 * $window && $sum[$d['week'] <= $window ? 0 : 1] += $series[$date] ?? 0;
        }
        $age = min($this->weeks, $since ? intdiv((int) CarbonImmutable::parse($since)->diffInDays($this->today), 7) : $this->weeks); // an item can be older than the first sale
        $trend = $average || $age < 2 * $window ? 1.0 : self::trend($sum[0], $sum[1], $this->p->get('forecast.trend_min'), $this->p->get('forecast.trend_max'));

        // Errors of the forecasts really made back then. Until there are enough of them: how far the days of the history lie from their own baseline.
        $errors = [];
        foreach ($this->compared($series, $key) as [$date, $actual, $forecast]) {
            $forecast > 0 && $errors[$this->days[$date]['dow']][] = ($actual - $forecast) / $forecast;
        }
        $min = $this->p->get('forecast.range_min_samples');
        if (array_sum(array_map('count', $errors)) < $min) {
            $errors = [];
            foreach ($history as $date => $d) {
                $b = $baseline[$d['dow']] ?? 0;
                $b > 0 && $errors[$d['dow']][] = (($series[$date] ?? 0) - $b) / $b;
            }
        }
        $range = [];
        foreach (array_keys($baseline) as $dow) {
            $sample = count($errors[$dow] ?? []) >= $min ? $errors[$dow] : array_merge(...$errors);
            $range[$dow] = $sample ? [self::percentile($sample, $this->p->get('forecast.range_low_pct')), self::percentile($sample, $this->p->get('forecast.range_high_pct'))] : [0.0, 0.0];
        }

        return ['baseline' => $baseline, 'trend' => $trend, 'range' => $range];
    }

    /** The forecast of a model for a day, or null when the outlet is closed on that weekday. @return array{value: float, low: float, high: float}|null */
    public static function on(array $model, CarbonImmutable $day): ?array
    {
        $dow = $day->dayOfWeekIso;
        if (! isset($model['baseline'][$dow]) || ! self::isOpen($day)) {
            return null;
        }
        $value = $model['baseline'][$dow] * $model['trend'];

        return ['value' => $value, 'low' => max(0.0, $value * (1 + $model['range'][$dow][0])), 'high' => max(0.0, $value * (1 + $model['range'][$dow][1]))];
    }

    /**
     * The menu items that can be forecast: not archived, sold in the history, and old enough.
     * Nothing is rounded up here (§8 does that for the list it shows): rounding every rare item up each day would inflate ingredient usage.
     *
     * @return array<int, array{name: string, price: int, new: bool, model: array}>
     */
    public function items(): array
    {
        $items = [];
        foreach (DB::table('menu_items')->whereNull('archived_at')->whereIn('id', array_keys($this->portions))->orderBy('id')->get(['id', 'name', 'price', 'created_at']) as $i) {
            $series = $this->portions[$i->id];
            $created = $i->created_at ? BusinessDay::date(CarbonImmutable::parse($i->created_at))->toDateString() : min(array_keys($series));
            $since = min($created, ...array_keys($series));
            $age = (int) CarbonImmutable::parse($since)->diffInDays($this->today);
            if ($age < $this->p->get('prep.min_days_new_menu')) {
                continue;
            }
            $new = intdiv($age, 7) < $this->p->get('forecast.min_history_weeks');
            $items[$i->id] = ['name' => $i->name, 'price' => $i->price, 'new' => $new, 'model' => $this->model($series, "portions:{$i->id}", $since, $new)];
        }

        return $items;
    }

    /** MAPE of the stored sales forecasts, in percent; null while there are too few of them. */
    public function accuracy(): ?float
    {
        $pairs = array_map(fn ($c) => [$c[1], $c[2]], $this->compared($this->sales, 'sales:'));

        return count(array_filter($pairs, fn ($c) => $c[0] > 0)) < $this->p->get('forecast.range_min_samples') ? null : self::mape($pairs);
    }

    /** high | medium | low (§10.5); less than the full history is always low (§4.6). */
    public function confidence(): string
    {
        $error = $this->accuracy();

        return match (true) {
            $error === null || $this->weeks < $this->p->get('forecast.history_weeks') => 'low',
            $this->weeks >= $this->p->get('confidence.high_min_weeks') && $error <= $this->p->get('confidence.high_max_error_pct') => 'high',
            $error <= $this->p->get('confidence.medium_max_error_pct') => 'medium',
            default => 'low',
        };
    }

    /** Actual and forecast net sales of the last 7 completed days; null unless every open day of them had a forecast. @return array{actual: int, forecast: float}|null */
    public function lastWeek(): ?array
    {
        $from = $this->today->subDays(7)->toDateString();
        $days = array_filter($this->compared($this->sales, 'sales:'), fn ($c) => $c[0] >= $from);

        return $days && count($days) === count(array_filter($this->days, fn ($d) => $d['week'] === 1)) ? ['actual' => array_sum(array_column($days, 1)), 'forecast' => array_sum(array_column($days, 2))] : null;
    }

    /**
     * Section 5, for the page: read when it opens, because the days move on after the weekly run. Today's actual is still running.
     * A day without a row in `forecast` is a closed day (or lies beyond the run).
     */
    public static function overview(InsightRun $run, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessDay::date();
        $monday = $today->startOfWeek();
        $from = $today->subDays(6)->min($monday);
        $sales = self::salesByDay($from, $today);
        $actual = [];
        for ($d = $today->subDays(6); $d <= $today; $d = $d->addDay()) {
            $actual[] = ['date' => $d->toDateString(), 'value' => $sales[$d->toDateString()] ?? 0, 'open' => self::isOpen($d)];
        }
        $next = DB::table('insight_forecasts')->where(['run_id' => $run->id, 'metric' => 'sales'])->where('date', '>', $today->toDateString())->where('date', '<=', $today->addDays(7)->toDateString())
            ->orderBy('date')->get(['date', 'value', 'low', 'high'])->map(fn ($r) => ['date' => $r->date, 'value' => (int) round($r->value), 'low' => (int) round($r->low), 'high' => (int) round($r->high)]);

        $past = self::pastForecasts($monday, $today->subDay(), 'sales')['sales:'] ?? [];
        $past = array_filter($past, fn ($d) => self::isOpen(CarbonImmutable::parse($d)), ARRAY_FILTER_USE_KEY);
        $done = array_sum(array_map(fn ($d) => $sales[$d] ?? 0, array_keys($past)));
        $expected = array_sum($past);

        return [
            'missing' => $run->result['missing'] ?? ($next->isEmpty() ? ['reason' => 'stale', 'weeks_needed' => 0] : null),
            'actual' => $actual,
            'forecast' => $next->all(),
            'total' => ['value' => $next->sum('value'), 'low' => $next->sum('low'), 'high' => $next->sum('high')],
            'busiest' => $next->sortByDesc('value')->first(),
            'quietest' => $next->sortBy('value')->first(),
            'this_week' => $expected > 0 ? ['from' => min(array_keys($past)), 'to' => max(array_keys($past)), 'actual' => $done, 'forecast' => (int) round($expected), 'diff_pct' => round(($done - $expected) / $expected * 100, 1)] : null,
            'accuracy_pct' => $run->result['accuracy_pct'] ?? null,
        ];
    }

    public static function isOpen(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeekIso, Setting::get('open_days'));
    }

    /** @param  list<array{0: int|float, 1: int|float}>  $values  [value, weight] */
    public static function weightedAverage(array $values): float
    {
        $weight = array_sum(array_column($values, 1));

        return $weight > 0 ? array_sum(array_map(fn ($v) => $v[0] * $v[1], $values)) / $weight : 0.0;
    }

    /** @param  list<array{int, int, int|float}>  $bands  [from week, to week, weight] */
    public static function weight(int $week, array $bands): int|float
    {
        foreach ($bands as [$from, $to, $weight]) {
            if ($week >= $from && $week <= $to) {
                return $weight;
            }
        }

        return 0;
    }

    public static function trend(int|float $recent, int|float $before, float $min, float $max): float
    {
        return $before > 0 ? max($min, min($max, $recent / $before)) : 1.0;
    }

    /** Linear interpolation between the two nearest values, as percentile_cont in SQL. @param  list<float>  $values  not empty */
    public static function percentile(array $values, int|float $pct): float
    {
        sort($values);
        $rank = $pct / 100 * (count($values) - 1);
        $low = $values[(int) floor($rank)];

        return $low + ($values[(int) ceil($rank)] - $low) * ($rank - floor($rank));
    }

    /** Mean of |actual − forecast| ÷ actual, in percent; days without sales are skipped. @param  list<array{int|float, int|float}>  $pairs  [actual, forecast] */
    public static function mape(array $pairs): ?float
    {
        $errors = array_map(fn ($c) => abs($c[0] - $c[1]) / $c[0] * 100, array_filter($pairs, fn ($c) => $c[0] > 0));

        return $errors ? array_sum($errors) / count($errors) : null;
    }

    /** @return list<array{string, int, float}> [day, actual, forecast] for every counted day in the accuracy window that had a forecast */
    private function compared(array $series, string $key): array
    {
        $out = [];
        foreach ($this->past[$key] ?? [] as $date => $forecast) {
            isset($this->days[$date]) && $out[] = [$date, $series[$date] ?? 0, $forecast];
        }

        return $out;
    }

    /** What was forecast for each past day: always a stored value, from the latest run made before that day. @return array<string, array<string, float>> */
    private static function pastForecasts(CarbonImmutable $from, CarbonImmutable $to, ?string $metric = null): array
    {
        $out = [];
        $rows = DB::table('insight_forecasts as f')->join('insight_runs as r', 'r.id', '=', 'f.run_id')->where('r.status', 'success')->whereColumn('r.business_date', '<', 'f.date')
            ->whereBetween('f.date', [$from->toDateString(), $to->toDateString()])->when($metric, fn ($q) => $q->where('f.metric', $metric))
            ->orderBy('f.metric')->orderBy('f.menu_item_id')->orderBy('f.date')->orderByDesc('r.business_date')->orderByDesc('f.run_id')
            ->selectRaw('distinct on (f.metric, f.menu_item_id, f.date) f.metric, f.menu_item_id, f.date, f.value')->get();
        foreach ($rows as $r) {
            $out["{$r->metric}:{$r->menu_item_id}"][$r->date] = (float) $r->value;
        }

        return $out;
    }

    /**
     * Net sales per business day of payment: subtotal − discounts, before tax (the PPN inside included prices is taken off too), service and rounding, and a refunded payment counts for nothing.
     * SalesFigures (the Sales Report) differs: its net includes tax, service and rounding, and takes a refund off the day it is paid out.
     *
     * @return array<string, int>
     */
    public static function salesByDay(CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$start, $end] = SalesFigures::window($from, $to);
        $date = self::dayOf('created_at');

        // payments.subtotal is already after line discounts.
        return DB::table('payments')->whereNull('refunded_at')->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->groupByRaw($date)->selectRaw("$date as day, sum(payments.subtotal - payments.bill_discount_amount - ".SalesFigures::GOODS_TAX.') as total')->pluck('total', 'day')->map(fn ($v) => (int) $v)->all();
    }

    /** Lines that were really sold (paid, not refunded, not voided) of the orders made in these business days. */
    public static function soldLines(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        [$start, $end] = SalesFigures::window($from, $to);

        return DB::table('order_lines')->join('orders', 'orders.id', '=', 'order_lines.order_id')->join('payments', 'payments.id', '=', 'order_lines.payment_id')
            ->whereNull('order_lines.voided_at')->whereNull('payments.refunded_at')->whereNotIn('orders.status', ['rejected', 'voided'])
            ->where('orders.created_at', '>=', $start)->where('orders.created_at', '<', $end);
    }

    /** SQL for the business day of a timestamp column. */
    private static function dayOf(string $column): string
    {
        [$h, $m] = array_map('intval', explode(':', Setting::get('business_day_start')));

        return sprintf("(%s - interval '%d minutes')::date", $column, $h * 60 + $m);
    }
}
