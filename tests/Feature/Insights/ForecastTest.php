<?php

use App\Models\InsightRun;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Services\Insights\Forecast;
use App\Services\Insights\Params;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta')); // a Monday, one hour into the business day
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->today = CarbonImmutable::parse('2026-12-14', 'Asia/Jakarta');
    $this->tea = tap(dish('Tea', []))->update(['price' => 1000]);
});

/** One order a day at noon for $weeks weeks back, $qty(week, weekday) teas of Rp 1.000. */
function teaHistory(int $weeks, Closure $qty, array $closed = []): void
{
    for ($i = 1; $i <= $weeks * 7; $i++) {
        $day = test()->today->subDays($i);
        $n = $qty(intdiv($i - 1, 7) + 1, $day->dayOfWeekIso);
        $n && ! in_array($day->dayOfWeekIso, $closed) && soldOrder($day->toDateString().' 12:00', [test()->tea->id => $n]);
    }
}

function forecast(array $params = []): Forecast
{
    return new Forecast(new Params($params), test()->today);
}

it('weighs recent weeks more', function () {
    $bands = [[1, 4, 3], [5, 8, 2], [9, 12, 1]];
    expect(array_map(fn ($w) => Forecast::weight($w, $bands), [1, 4, 5, 8, 9, 12, 13]))->toBe([3, 3, 2, 2, 1, 1, 0]);
    // (10×3 + 20×2 + 40×1) ÷ 6 = 110 ÷ 6
    expect(Forecast::weightedAverage([[10, 3], [20, 2], [40, 1]]))->toEqualWithDelta(18.3333, 0.0001)->and(Forecast::weightedAverage([]))->toBe(0.0);
});

it('limits the trend and takes 1 when there was nothing before', function () {
    expect(Forecast::trend(110, 100, 0.8, 1.2))->toBe(1.1)
        ->and(Forecast::trend(300, 100, 0.8, 1.2))->toBe(1.2)
        ->and(Forecast::trend(10, 100, 0.8, 1.2))->toBe(0.8)
        ->and(Forecast::trend(100, 0, 0.8, 1.2))->toBe(1.0);
});

it('interpolates percentiles', function () {
    // Sorted -20, -10, 0, 10, 20: p10 has rank 0.4 = -20 + 0.4 × 10 = -16; p90 has rank 3.6 = 10 + 0.6 × 10 = 16.
    expect(Forecast::percentile([10, -20, 0, 20, -10], 10))->toEqualWithDelta(-16, 1e-9)
        ->and(Forecast::percentile([10, -20, 0, 20, -10], 90))->toEqualWithDelta(16, 1e-9)
        ->and(Forecast::percentile([7], 90))->toEqualWithDelta(7, 1e-9);
});

it('skips days without sales in MAPE', function () {
    // |100−90|/100 = 10%, |200−240|/200 = 20%, actual 0 skipped: 15%.
    expect(Forecast::mape([[100, 90], [200, 240], [0, 50]]))->toEqualWithDelta(15, 1e-9)->and(Forecast::mape([[0, 50]]))->toBeNull();
});

it('forecasts 12 weeks: weighted baseline times trend', function () {
    // Every day: 12 teas in weeks 1-4, 10 in weeks 5-8, 6 in weeks 9-12.
    teaHistory(12, fn ($w) => $w <= 4 ? 12 : ($w <= 8 ? 10 : 6));
    $f = forecast();
    $model = $f->model($f->sales, 'sales:');

    // Baseline = (4×12×3 + 4×10×2 + 4×6×1) ÷ (4×3 + 4×2 + 4×1) = 248 ÷ 24 = 10.3333 teas. Trend = 336 ÷ 280 = 1.2. Forecast = 12.4 teas = Rp 12.400.
    expect($f->weeks)->toBe(12)->and($f->missing())->toBeNull()->and($model['trend'])->toEqualWithDelta(1.2, 1e-9)
        ->and(Forecast::on($model, $this->today->addDay())['value'])->toEqualWithDelta(12400, 0.01);
    // No stored forecasts: the range is the spread of the history around its baseline. Per weekday 4×(12−b)/b = +16.1%, 4×−3.2%, 4×−41.9%.
    $on = Forecast::on($model, $this->today->addDay());
    expect($on['low'])->toEqualWithDelta(12400 * 6 / (248 / 24), 1)->and($on['high'])->toEqualWithDelta(12400 * 12 / (248 / 24), 1)
        ->and($f->accuracy())->toBeNull()->and($f->confidence())->toBe('low');
});

it('says how many weeks are missing', function (int $weeks, ?array $missing) {
    teaHistory($weeks, fn () => 10);
    $f = forecast();
    $model = $f->model($f->sales, 'sales:'); // never throws

    expect($f->weeks)->toBe($weeks)->and($f->missing())->toBe($missing)->and($f->confidence())->toBe('low')->and($model['trend'])->toBe(1.0)
        ->and(Forecast::on($model, $this->today->addDay())['value'] ?? null)->toBe($weeks ? 10000.0 : null);
})->with([
    [0, ['reason' => 'not_enough_history', 'weeks_needed' => 4]],
    [3, ['reason' => 'not_enough_history', 'weeks_needed' => 1]],
    [4, null],
]);

it('leaves closed weekdays and days before the first sale out, but counts an open day without sales as 0', function () {
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]);
    // Sundays closed. 8 weeks of 10 teas, except no sale at all on the latest Tuesday (8 Dec).
    teaHistory(8, fn ($w, $dow) => $w === 1 && $dow === 2 ? 0 : 10, closed: [7]);
    $f = forecast();
    $model = $f->model($f->sales, 'sales:');

    expect(array_keys($model['baseline']))->toEqualCanonicalizing([1, 2, 3, 4, 5, 6])->and($f->days)->toHaveCount(8 * 6)
        ->and(Forecast::on($model, CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta')))->toBeNull() // Sunday
        ->and($model['baseline'][1])->toEqualWithDelta(10000, 1e-6)
        // Tuesday: (0×3 + 3×10×3 + 4×10×2) ÷ 20 = 170 ÷ 20 = 8.5 teas
        ->and($model['baseline'][2])->toEqualWithDelta(8500, 1e-6);
});

it('takes trend 1 when the earlier month had no sales', function () {
    // One sale ten weeks ago, then nothing until the last 4 weeks: weeks 5-8 are 0.
    teaHistory(4, fn () => 10);
    soldOrder($this->today->subDays(70)->toDateString().' 12:00', [$this->tea->id => 5]);
    $f = forecast();

    expect($f->weeks)->toBe(10)->and($f->model($f->sales, 'sales:')['trend'])->toBe(1.0);
});

it('counts net sales after discounts by business day, without tax, refunds or unpaid orders', function () {
    soldOrder('2026-12-12 12:00', [$this->tea->id => 10], discount: 2000); // 8.000
    soldOrder('2026-12-13 02:00', [$this->tea->id => 3]); // still Saturday the 12th
    soldOrder('2026-12-13 12:00', [$this->tea->id => 50], refunded: true);
    DB::table('order_lines')->where('order_id', soldOrder('2026-12-13 12:00', [$this->tea->id => 1]))->update(['payment_id' => null]);
    $f = forecast();

    expect($f->sales)->toBe(['2026-12-12' => 11000, '2026-12-13' => 1000])->and($f->orders)->toBe(['2026-12-12' => 2])->and($f->portions[$this->tea->id])->toBe(['2026-12-12' => 13]);
});

it('measures itself against what was stored, from the latest run made before each day', function () {
    teaHistory(12, fn () => 10); // Rp 10.000 every day
    $old = ['2026-12-07' => 5000, '2026-12-08' => 5000, '2026-12-09' => 5000, '2026-12-10' => 5000];
    pastRun('2026-11-30', $old);
    pastRun('2026-12-06', ['2026-12-07' => 8000, '2026-12-08' => 12500, '2026-12-09' => 10000]);
    pastRun('2026-12-08', ['2026-12-08' => 1]); // made on the day itself: does not count
    pastRun('2026-12-07', ['2026-12-09' => 1], status: 'failed');
    $f = forecast();

    // Used: 8.000, 12.500, 10.000 and, only in the old run, 5.000. MAPE = (20 + 25 + 0 + 50) ÷ 4 = 23.75%.
    expect($f->accuracy())->toEqualWithDelta(23.75, 1e-6)->and($f->confidence())->toBe('low')
        ->and($f->lastWeek())->toBeNull(); // 3 of the last 7 days had no forecast
    // Errors (actual − forecast) ÷ forecast: +25%, −20%, 0, +100%. Fewer than 4 per weekday, so all together: p10 = −20 + 0.3×20 = −14%, p90 = 25 + 0.7×75 = 77.5%.
    $on = Forecast::on($f->model($f->sales, 'sales:'), $this->today->addDay());
    expect($on['low'])->toEqualWithDelta(8600, 1e-6)->and($on['high'])->toEqualWithDelta(17750, 1e-6);

    pastRun('2026-12-06', ['2026-12-11' => 10000, '2026-12-12' => 10000]);
    expect(forecast()->lastWeek())->toBeNull();
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]); // closed on Sunday the 13th: that day needs none
    expect(forecast()->lastWeek())->toBe(['actual' => 60000, 'forecast' => 55500.0]);
});

it('grades confidence by history and error', function (int $weeks, int $forecast, string $grade) {
    teaHistory($weeks, fn () => 10);
    pastRun('2026-12-06', array_fill_keys(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'], $forecast));

    expect(forecast()->confidence())->toBe($grade);
})->with([[12, 9000, 'high'], [12, 8500, 'medium'], [12, 7000, 'low'], [11, 9000, 'low']]);

it('forecasts a new item by its own average and waits a week for the first one', function () {
    teaHistory(5, fn () => 10);
    $cake = dish('Cake', []);
    $bun = dish('Bun', []);
    $cake->forceFill(['created_at' => '2026-12-04 09:00'])->save(); // 10 days old
    $bun->forceFill(['created_at' => '2026-12-09 09:00'])->save(); // 5 days old
    soldOrder('2026-12-05 12:00', [$cake->id => 12]);
    soldOrder('2026-12-12 12:00', [$cake->id => 8]);
    soldOrder('2026-12-12 12:00', [$bun->id => 8]);
    $items = forecast()->items();

    // 20 portions in the 10 open days since its release (4–13 Dec), the same for every weekday.
    expect(array_keys($items))->toBe([$this->tea->id, $cake->id])->and($items[$cake->id]['new'])->toBeTrue()->and($items[$this->tea->id]['new'])->toBeFalse()
        ->and(Forecast::on($items[$cake->id]['model'], $this->today->addDays(3))['value'])->toEqualWithDelta(2, 1e-9);

    MenuItem::whereKey($this->tea->id)->update(['archived_at' => now()]);
    expect(forecast()->items())->toHaveKeys([$cake->id])->not->toHaveKey($this->tea->id);
});

it('follows a changed parameter', function () {
    teaHistory(12, fn ($w) => $w <= 4 ? 12 : 6);
    $value = fn (array $p) => Forecast::on(($f = forecast($p))->model($f->sales, 'sales:'), $this->today->addDay())['value'];

    // Last 4 weeks only: 12 teas; trend 336 ÷ 168 = 2, limited to 1.2, then to 1.5.
    expect($value(['forecast' => ['history_weeks' => 4]]))->toEqualWithDelta(14400, 1e-6)->and($value(['forecast' => ['history_weeks' => 4, 'trend_max' => 1.5]]))->toEqualWithDelta(18000, 1e-6);
});

it('gives the page its figures on any day of the week', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00', 'Asia/Jakarta')); // Thursday
    foreach (['11' => 9, '14' => 10, '15' => 8, '16' => 12, '17' => 2] as $d => $n) {
        soldOrder("2026-12-$d 11:00", [$this->tea->id => $n]);
    }
    pastRun('2026-12-13', ['2026-12-14' => 10000]);
    $run = InsightRun::find(pastRun('2026-12-14', collect(range(15, 28))->mapWithKeys(fn ($d) => ["2026-12-$d" => $d * 1000])->all()));
    $o = Forecast::overview($run);

    expect(array_column($o['actual'], 'value', 'date'))->toBe(['2026-12-11' => 9000, '2026-12-12' => 0, '2026-12-13' => 0, '2026-12-14' => 10000, '2026-12-15' => 8000, '2026-12-16' => 12000, '2026-12-17' => 2000])
        ->and(array_column($o['forecast'], 'date'))->toBe(['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24'])
        ->and($o['total']['value'])->toBe(147000)->and($o['busiest']['date'])->toBe('2026-12-24')->and($o['quietest']['date'])->toBe('2026-12-18')->and($o['missing'])->toBeNull()
        // Monday to Wednesday: 30.000 against 10.000 + 15.000 + 16.000 = 41.000 → −26.8%
        ->and($o['this_week'])->toBe(['from' => '2026-12-14', 'to' => '2026-12-16', 'actual' => 30000, 'forecast' => 41000, 'diff_pct' => -26.8]);

    // Three weeks later the same run has nothing to show any more.
    expect(Forecast::overview($run, CarbonImmutable::parse('2027-01-07', 'Asia/Jakarta')))->missing->toBe(['reason' => 'stale', 'weeks_needed' => 0])->busiest->toBeNull()->this_week->toBeNull();
});
