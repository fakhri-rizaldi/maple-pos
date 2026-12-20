<?php

use App\Models\OperatingCost;
use App\Models\User;
use App\Services\CostBreakdown;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->profit = fn (string $from, string $to) => CostBreakdown::forPeriod(Carbon::parse($from), Carbon::parse($to));
    Carbon::setTestNow('2026-12-20 12:00:00');
});

afterEach(fn () => Carbon::setTestNow());

it('prorates a cost by active days in each calendar month', function () {
    OperatingCost::create(['name' => 'Rent', 'category' => 'rent', 'monthly_amount' => 3000000, 'active_from' => '2026-11-16']);

    // Active from the 16th of a 30-day month: 15 of 30 days.
    expect(($this->profit)('2026-11-01', '2026-11-30')['operating'])->toBe(1500000)
        // 15 of 30 days in November + 15 of 31 days in December.
        ->and(($this->profit)('2026-11-16', '2026-12-15')['operating'])->toBe((int) round(1500000 + 3000000 * 15 / 31));
});

it('has no break-even without sales', function () {
    OperatingCost::create(['name' => 'Rent', 'category' => 'rent', 'monthly_amount' => 3000000, 'active_from' => '2026-12-01']);

    expect(($this->profit)('2026-12-01', '2026-12-31'))->toBe(['net_sales' => 0, 'hpp' => 0, 'operating' => 3000000, 'net_profit' => -3000000, 'portions' => 0, 'break_even_portions' => null]);
});

it('counts net sales before tax, HPP of live portions and the break-even', function () {
    OperatingCost::create(['name' => 'Rent', 'category' => 'rent', 'monthly_amount' => 3000000, 'active_from' => '2026-12-01']);
    $beans = stocked('Beans', 100);
    $beans->forceFill(['avg_cost' => 1000])->save();
    $latte = dish('Latte', [$beans->id => 2]);
    soldOrder('2026-12-10 12:00:00', [$latte->id => 10], discount: 50000);
    soldOrder('2026-12-11 12:00:00', [$latte->id => 5], refunded: true);
    soldOrder('2026-11-30 12:00:00', [$latte->id => 5]);

    // Net sales 10 × 35.000 − 50.000 (tax and the refunded order stay out); HPP 10 × 2 × 1.000; margin 28.000 a portion; 3.000.000 ÷ 28.000 = 107.1.
    expect(($this->profit)('2026-12-01', '2026-12-31'))->toBe(['net_sales' => 300000, 'hpp' => 20000, 'operating' => 3000000, 'net_profit' => -2720000, 'portions' => 10, 'break_even_portions' => 108]);
});

it('gives the panel to costs.manage only', function () {
    $kasir = User::factory()->create()->assignRole('Kasir')->givePermissionTo('reports.insights');
    $this->actingAs($kasir)->get('/reports/insights')->assertOk()->assertInertia(fn ($p) => $p->where('profit', null));

    $this->actingAs(User::factory()->create()->assignRole('Owner'))->get('/reports/insights')->assertInertia(fn ($p) => $p->where('profit.from', '2026-12-01')->where('profit.to', '2026-12-20')->has('profit.net_profit'));
});
