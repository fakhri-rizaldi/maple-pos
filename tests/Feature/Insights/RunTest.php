<?php

use App\Jobs\RunInsights;
use App\Models\InsightRun;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\User;
use App\Services\Insights\Forecast;
use App\Services\Insights\Params;
use App\Services\Insights\Run;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta'))); // Monday

it('runs end to end on seeded history', function () {
    $this->seed(DemoSeeder::class);
    // Four weeks of the demo menu, written straight to the tables: the demo-history command takes minutes for as much.
    mt_srand(20261214);
    $items = MenuItem::orderBy('id')->pluck('id', 'name');
    foreach (range(1, 28) as $d) {
        $day = CarbonImmutable::parse('2026-12-14')->subDays($d);
        foreach (range(1, $day->isWeekend() ? 9 : 5) as $n) {
            soldOrder($day->toDateString().sprintf(' %02d:15', [12, 18, 19, 13, 20, 11, 18, 19, 12][$n - 1]), [$items['Cheese Burger'] => 1, $items->except('Cheese Burger')->values()[($d + $n) % 7] => mt_rand(1, 2)], discount: $n === 1 ? 1000 : 0, refunded: $n === 2 && $d % 9 === 0);
        }
    }
    foreach (['tazrin' => ['10:00', '18:00'], 'budi' => ['16:00', '23:00']] as $name => [$start, $end]) {
        User::firstWhere('username', $name)->schedules()->create(['effective_from' => '2026-01-01', 'start' => $start, 'end' => $end, 'days_off' => []]);
    }
    DB::table('ingredients')->where('name', 'Beef patty')->update(['stock_qty' => 3]);

    $this->artisan('insights:weekly')->assertSuccessful(); // the queue is sync in tests

    $run = InsightRun::lastGood();
    expect($run)->kind->toBe('weekly')->status->toBe('success')->error->toBeNull()->text_source->toBe('template')->and($run->params)->toEqual(Params::current()->all())
        ->and($run->business_date->toDateString())->toBe('2026-12-14')->and($run->result)->toMatchArray(['missing' => null, 'history_weeks' => 4, 'accuracy_pct' => null, 'confidence' => 'low']);

    // 14 days from tomorrow for sales, orders and every item sold.
    $rows = DB::table('insight_forecasts')->where('run_id', $run->id)->get();
    expect($rows->where('metric', 'sales')->pluck('date')->all())->toBe(array_map(fn ($i) => CarbonImmutable::parse('2026-12-14')->addDays($i)->toDateString(), range(1, 14)))
        ->and($rows->where('metric', 'orders'))->toHaveCount(14)->and($rows->where('metric', 'portions')->pluck('menu_item_id')->unique())->toHaveCount(8)
        ->and($rows->where('metric', '!=', 'portions')->every(fn ($r) => $r->value > 0 && $r->low <= $r->value && $r->value <= $r->high))->toBeTrue();
    // With 4 weeks of one weight a Saturday is the plain average of the four Saturdays.
    $saturdays = collect([21, 28])->map(fn ($d) => "2026-11-$d")->merge(['2026-12-05', '2026-12-12']);
    $average = DB::table('payments')->whereNull('refunded_at')->whereIn(DB::raw("(created_at - interval '4 hours')::date"), $saturdays)->sum(DB::raw('subtotal - bill_discount_amount')) / 4;
    expect((float) $rows->where('metric', 'sales')->firstWhere('date', '2026-12-19')->value)->toEqualWithDelta($average, 0.01);

    $heatmap = $run->result['heatmap'];
    expect($heatmap['hours'])->toBe(range(10, 22))->and($heatmap['rows'])->toHaveCount(7)->and(collect($heatmap['rows'])->flatMap(fn ($r) => array_column($r['cells'], 'level'))->max())->toBe(4);
    expect($run->result['staffing'][0])->date->toBe('2026-12-14')->scheduled->toBe(['cashier' => 1, 'kitchen' => 0])
        ->and(json_encode($run->result))->not->toContain('Tazrin');

    $cards = $run->cards;
    expect($cards->pluck('type'))->toContain('warning', 'info')->and($cards->count())->toBeLessThanOrEqual(4)->and($cards->firstWhere('type', 'warning')->title)->toBe('Beef patty runs out today')
        ->and($cards->every(fn ($c) => ! preg_match('/:[a-z_]+/', $c->title.$c->body)))->toBeTrue();

    // A week later the stored forecasts are there to be measured.
    $overview = Forecast::overview($run, CarbonImmutable::parse('2026-12-17', 'Asia/Jakarta'));
    expect($overview['forecast'])->toHaveCount(7)->and($overview['busiest']['value'])->toBeGreaterThan($overview['quietest']['value']);
});

it('gives a run with reasons, not an error, on an empty outlet', function () {
    $run = Run::execute('manual');

    expect($run->status)->toBe('success')->and($run->result['missing'])->toBe(['reason' => 'not_enough_history', 'weeks_needed' => 4])->and($run->result['heatmap']['missing']['weeks_needed'])->toBe(1)
        ->and($run->cards)->toBeEmpty()->and(DB::table('insight_forecasts')->count())->toBe(0)->and(Forecast::overview($run)['missing']['weeks_needed'])->toBe(4);
});

it('keeps the last good run when the next one fails, and stores why', function () {
    $good = Run::execute('weekly');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    soldOrder('2026-11-01 12:00', [dish('Tea', [])->id => 1]);
    Setting::put('insights', ['forecast' => ['weight_bands' => 'broken']]); // a hand-edited row
    $bad = Run::execute('manual');

    expect($bad->status)->toBe('failed')->and($bad->error)->not->toBeEmpty()->and($bad->finished_at)->not->toBeNull()->and(InsightRun::lastGood()->id)->toBe($good->id);
});

it('never runs twice at once, and frees a run that was killed', function () {
    $id = DB::table('insight_runs')->insertGetId(['kind' => 'weekly', 'status' => 'running', 'business_date' => '2026-12-14', 'params' => '{}', 'started_at' => '2026-12-14 04:55']);
    expect(Run::execute('manual'))->toBeNull()->and(InsightRun::count())->toBe(1);

    DB::table('insight_runs')->where('id', $id)->update(['started_at' => '2026-12-14 04:40']);
    expect(Run::execute('manual')->status)->toBe('success')->and(InsightRun::find($id))->status->toBe('failed')->error->toBe('Interrupted');

    DB::table('insight_runs')->where('id', $id)->update(['status' => 'running']);
    (new RunInsights)->failed(new Exception('timed out'));
    expect(InsightRun::find($id))->status->toBe('failed')->error->toBe('timed out');
});

it('queues one job whatever asked for it', function () {
    Queue::fake();
    $this->artisan('insights:weekly');
    RunInsights::dispatch('manual');

    Queue::assertPushed(RunInsights::class, 1);
});

it('skips weekly jobs that piled up once this week has its run, never a Refresh', function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $owner = tap(User::factory()->create())->assignRole('Owner');
    soldOrder('2026-11-16 12:00', [dish('Tea', [])->id => 1]);
    $notices = fn () => DB::table('notifications')->where('event', 'weekly_insights')->where('notifiable_id', $owner->id)->count();
    pastRun('2026-12-14', [], 'failed'); // a failed run does not count

    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00', 'Asia/Jakarta')); // the worker is back on Wednesday
    foreach (range(1, 3) as $i) {
        (new RunInsights)->handle();
    }
    expect(InsightRun::where('status', 'success')->count())->toBe(1)->and($notices())->toBe(1);
    (new RunInsights('manual'))->handle();
    expect(InsightRun::where('status', 'success')->count())->toBe(2);

    // A second weekly run in one week (the day was moved in Settings) is made, but not announced again.
    Params::save(['schedule' => ['weekly_day' => 'wednesday', 'weekly_time' => '10:00']]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Asia/Jakarta'));
    (new RunInsights)->handle();
    expect(InsightRun::where('kind', 'weekly')->where('status', 'success')->count())->toBe(2)->and($notices())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00', 'Asia/Jakarta'));
    (new RunInsights)->handle();
    expect(InsightRun::where('kind', 'weekly')->where('status', 'success')->count())->toBe(3)->and($notices())->toBe(2);
});

it('is due once a week at the time of the parameters', function () {
    expect(Run::due())->toBeTrue();
    Run::execute('manual');
    expect(Run::due())->toBeTrue(); // Refresh does not replace the weekly run
    Run::execute('weekly');
    expect(Run::due())->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2026-12-21 04:59', 'Asia/Jakarta'));
    expect(Run::due())->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2026-12-21 09:00', 'Asia/Jakarta')); // the scheduler was down for four hours
    expect(Run::due())->toBeTrue();
    $this->travelTo(CarbonImmutable::parse('2026-12-22 05:00', 'Asia/Jakarta'));
    expect(Run::due())->toBeFalse();

    Params::save(['schedule' => ['weekly_day' => 'tuesday', 'weekly_time' => '04:30']]);
    expect(Run::due())->toBeTrue();
});

it('handles 12 weeks and 150 items in a fixed number of queries', function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    soldOrder('2026-09-21 12:00', [dish('First', [])->id => 1]); // 12 weeks ago
    bigHistory();
    DB::statement('analyze');

    DB::enableQueryLog();
    $start = microtime(true);
    $run = Run::execute('weekly');
    $seconds = microtime(true) - $start;
    $queries = count(DB::getQueryLog());
    getenv('INSIGHTS_TIMING') && fwrite(STDERR, sprintf("\n%.2f s, %d queries, %d MB, %d lines, %d forecasts\n", $seconds, $queries, memory_get_peak_usage(true) / 1048576, DB::table('order_lines')->count(), DB::table('insight_forecasts')->count()));

    expect($run->error)->toBeNull()->and($run->result['history_weeks'])->toBe(12)->and(DB::table('insight_forecasts')->where('metric', 'portions')->distinct()->count('menu_item_id'))->toBeGreaterThanOrEqual(150)
        ->and($queries)->toBeLessThan(50);
});

/** 84 days × 120 orders × 3 lines over 150 items with 5 ingredients each, written in SQL. */
function bigHistory(): void
{
    $shift = DB::table('shifts')->value('id');
    $user = DB::table('users')->value('id');
    $category = DB::table('menu_categories')->value('id');
    $unit = DB::table('units')->where('symbol', 'pcs')->value('id');
    DB::statement("insert into ingredients (name, base_unit_id, stock_qty, avg_cost, created_at) select 'I' || n, $unit, 500 * (n % 7), 100 + n, '2026-01-01' from generate_series(1, 100) n");
    DB::statement("insert into menu_items (menu_category_id, name, price, created_at) select $category, 'M' || n, 10000 + n * 100, '2026-01-01' from generate_series(1, 150) n");
    DB::statement("insert into recipe_lines (menu_item_id, ingredient_id, qty, unit_id, base_qty) select m.id, i.id, 1, $unit, 1 from (select id, row_number() over (order by id) r from menu_items where name like 'M%') m
        join (select id, row_number() over (order by id) r from ingredients where name like 'I%') i on (i.r - m.r * 3) % 20 = 0");
    DB::statement("insert into bills (number, type, guest_name, status, business_date, opened_at) select 'BH' || n, 'takeaway', 'G', 'paid', date '2026-09-21' + n / 120, date '2026-09-21' + n / 120 + interval '10 hours' + (n % 120) * interval '6 minutes' from generate_series(0, 84 * 120 - 1) n");
    DB::statement("insert into orders (bill_id, number, source, status, created_at) select id, number, 'cashier', 'picked_up', opened_at from bills where number like 'BH%'");
    DB::statement("insert into payments (bill_id, shift_id, payment_method_id, user_id, idempotency_key, subtotal, total, received, created_at) select id, $shift, 1, $user, gen_random_uuid(), 60000, 66000, 66000, opened_at from bills where number like 'BH%'");
    DB::statement("insert into order_lines (order_id, menu_item_id, name, qty, unit_price, options, choice_ids, payment_id, created_at)
        select o.id, m.id, 'x', 1 + k % 2, 20000, '[]', '[]', p.id, o.created_at from orders o join payments p on p.bill_id = o.bill_id cross join generate_series(0, 2) k
        join (select id, row_number() over (order by id) - 1 r from menu_items where name like 'M%') m on m.r = (o.id * 7 + k * 53) % 150 where o.number like 'BH%'");
    DB::statement("insert into stock_movements (ingredient_id, type, qty_change, balance_after, unit_cost, created_at) select i.id, 'sale', -1, 100, 50, date '2026-09-21' + n from ingredients i cross join generate_series(0, 83) n where i.name like 'I%'");
}
