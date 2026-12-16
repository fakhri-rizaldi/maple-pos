<?php

use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\User;
use App\Services\Insights\Forecast;
use App\Services\Insights\Heatmap;
use App\Services\Insights\Params;
use App\Services\Insights\Staffing;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta')); // Monday
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->today = CarbonImmutable::parse('2026-12-14', 'Asia/Jakarta');
    $this->tea = dish('Tea', []);
    openShift(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

/** Every Monday for $weeks weeks: $orders orders of $qty teas at $hour. The first sale is on a Monday. */
function mondays(int $weeks, int $orders, string $hour, int $qty = 1): void
{
    for ($w = 1; $w <= $weeks; $w++) {
        for ($i = 0; $i < $orders; $i++) {
            soldOrder(test()->today->subWeeks($w)->addDays($hour < '04:00' ? 1 : 0)->toDateString()." $hour", [test()->tea->id => $qty]);
        }
    }
}

function scheduled(string $role, string $start, string $end, array $off = []): User
{
    $u = tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    $u->schedules()->create(['effective_from' => '2026-01-01', 'start' => $start, 'end' => $end, 'days_off' => $off]);

    return $u;
}

function figures(array $params = []): Forecast
{
    return new Forecast(new Params($params), test()->today);
}

it('groups cells by quantile', function () {
    // 5 cells, 5 levels: each value its own group. Empty cells stay 0 but still count as the quietest part.
    expect(Heatmap::levels(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5], 5))->toBe(['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3, 'e' => 4])
        // of 5 cells: 2 ≤ covers 4 → ceil(5 × 4/5) − 1 = 3; 7 covers all → 4
        ->and(Heatmap::levels(['a' => 0, 'b' => 0, 'c' => 2, 'd' => 2, 'e' => 7], 5))->toBe(['a' => 0, 'b' => 0, 'c' => 3, 'd' => 3, 'e' => 4]);
});

it('averages orders per weekday and opening hour, night hours with the day they continue', function () {
    Setting::put('opens', '18:00');
    Setting::put('closes', '02:00');
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]);
    mondays(4, 3, '18:30');
    mondays(2, 1, '01:15'); // after midnight: still Monday; 2 of 4 Mondays
    $grid = Heatmap::grid(figures());

    expect($grid['hours'])->toBe([18, 19, 20, 21, 22, 23, 0, 1])->and($grid['weeks'])->toBe(4)->and($grid['missing'])->toBeNull()
        ->and(array_column($grid['rows'][0]['cells'], 'orders'))->toEqual([3, 0, 0, 0, 0, 0, 0, 0.5])
        ->and($grid['rows'][0]['cells'][0]['level'])->toBe(4)->and($grid['rows'][1]['cells'][0])->toEqual(['orders' => 0, 'level' => 0])
        ->and($grid['rows'][6])->toBe(['weekday' => 7, 'open' => false, 'cells' => []]);
});

it('needs a week of history', function () {
    expect(Heatmap::grid(figures()))->missing->toBe(['reason' => 'not_enough_history', 'weeks_needed' => 1])->rows->toBe([])->and(Staffing::rows(figures()))->toBe([]);
});

it('rounds people up', function () {
    expect([Staffing::people(0, 20), Staffing::people(20, 20), Staffing::people(20.0000000001, 20), Staffing::people(20.1, 20)])->toBe([0, 1, 1, 2]);
});

it('compares the peak hour of each block with who is scheduled, by permission', function () {
    ParameterValue::where('group', 'shift_template')->whereNotIn('name', ['16:00–23:00', '08:00–16:00'])->delete();
    mondays(4, 5, '18:00', 2);
    Role::create(['name' => 'Barista'])->givePermissionTo('kitchen.update');
    scheduled('Kasir', '16:00', '23:00');
    scheduled('Kasir', '08:00', '18:00'); // gone at the peak
    scheduled('Barista', '17:00', '19:00');
    scheduled('Dapur', '16:00', '23:00', off: [1]);
    $rows = collect(Staffing::rows(figures(['staff' => ['cashier_capacity_per_hour' => 2, 'kitchen_capacity_per_hour' => 3]])));

    // 5 orders at 18:00 → 5 ÷ 2 = 3 cashiers; 10 portions ÷ 3 = 4 in the kitchen.
    expect($rows->firstWhere('start', '16:00'))->toEqual(['date' => '2026-12-14', 'start' => '16:00', 'end' => '23:00', 'orders_per_hour' => 5.0,
        'needed' => ['cashier' => 3, 'kitchen' => 4], 'scheduled' => ['cashier' => 1, 'kitchen' => 1], 'diff' => ['cashier' => 2, 'kitchen' => 3]])
        // Morning: no orders, so the minimum of 1 each in the opening hours; nobody in the kitchen.
        ->and($rows->firstWhere('start', '08:00'))->needed->toBe(['cashier' => 1, 'kitchen' => 1])->scheduled->toBe(['cashier' => 1, 'kitchen' => 0])->diff->toBe(['cashier' => 0, 'kitchen' => 1]);
});

it('shows a surplus only from the limit on', function () {
    ParameterValue::where('group', 'shift_template')->where('name', '!=', '16:00–23:00')->delete();
    mondays(4, 1, '18:00');
    scheduled('Kasir', '16:00', '23:00');
    scheduled('Kasir', '16:00', '23:00');
    scheduled('Dapur', '16:00', '23:00');

    expect(Staffing::rows(figures())[0]['diff'])->toBe(['cashier' => -1, 'kitchen' => 0])
        ->and(Staffing::rows(figures(['staff' => ['min_surplus_to_flag' => 2]]))[0]['diff'])->toBe(['cashier' => 0, 'kitchen' => 0]);
});

it('gives only the need when nobody has a schedule, and skips closed days', function () {
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]);
    mondays(4, 1, '18:00');
    $rows = Staffing::rows(figures());

    expect($rows[0]['scheduled'])->toBeNull()->and($rows[0]['diff'])->toBeNull()->and(array_column($rows, 'date'))->not->toContain('2026-12-20');
});

it('picks the nearest blocks that are off plus the busiest day', function () {
    $row = fn (string $date, int $diff, int $need = 1) => ['date' => $date, 'start' => '16:00', 'end' => '23:00', 'needed' => ['cashier' => $need, 'kitchen' => 1], 'diff' => ['cashier' => $diff, 'kitchen' => 0]];
    $rows = [$row('2026-12-14', 1), $row('2026-12-15', 0), $row('2026-12-16', -1), $row('2026-12-17', 2), $row('2026-12-19', 0, 1), $row('2026-12-19', 0, 3)];

    $picked = Staffing::pick($rows, CarbonImmutable::parse('2026-12-15', 'Asia/Jakarta'), '2026-12-19', 1);
    expect($picked)->toBe([$rows[2], $rows[5]])->and(Staffing::pick([], $this->today, null, 4))->toBe([]);
});
