<?php

use App\Models\OperatingCost;
use App\Models\SharedReplacement;
use App\Models\User;
use App\Services\CostBreakdown;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->profit = fn (string $from, string $to) => CostBreakdown::forPeriod(Carbon::parse($from), Carbon::parse($to));
    Carbon::setTestNow('2026-12-20 12:00:00');
});

afterEach(fn () => Carbon::setTestNow());

it('prorates a cost by active days in each calendar month', function () {
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3000000, 'active_from' => '2026-11-16']);

    // Active from the 16th of a 30-day month: 15 of 30 days.
    expect(($this->profit)('2026-11-01', '2026-11-30')['operating'])->toBe(1500000)
        // 15 of 30 days in November + 15 of 31 days in December.
        ->and(($this->profit)('2026-11-16', '2026-12-15')['operating'])->toBe((int) round(1500000 + 3000000 * 15 / 31));
});

it('has no break-even without sales', function () {
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3000000, 'active_from' => '2026-12-01']);

    expect(($this->profit)('2026-12-01', '2026-12-31'))->toBe(['net_sales' => 0, 'hpp' => 0, 'operating' => 3000000, 'net_profit' => -3000000, 'portions' => 0, 'break_even_portions' => null]);
});

it('counts net sales before tax, HPP of live portions and the break-even', function () {
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3000000, 'active_from' => '2026-12-01']);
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

it('rounds break-even up with integer math', function () {
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 65, 'active_from' => '2026-12-01']);
    $latte = dish('Latte', []);
    $latte->forceFill(['price' => 5])->save();
    soldOrder('2026-12-10 12:00:00', [$latte->id => 3], discount: 2);

    // Gross 15 − 2 = 13 over 3 portions; 65 × 3 ÷ 13 = 15.
    expect(($this->profit)('2026-12-01', '2026-12-31')['break_even_portions'])->toBe(15);
});

it('answers break-even for the whole month from the month-to-date margin', function () {
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3100000, 'active_from' => '2026-12-01']);
    $latte = dish('Latte', []);
    soldOrder('2026-12-10 12:00:00', [$latte->id => 10]);

    // Month to date (10 of 31 days): 1.000.000; the whole month 3.100.000 ÷ 35.000 a portion = 88.57.
    expect(($this->profit)('2026-12-01', '2026-12-10'))->toMatchArray(['operating' => 1000000, 'break_even_portions' => 89]);
});

it('stops a cost at active_until mid-period', function () {
    OperatingCost::create(['name' => 'Promo', 'category_id' => costCategory('Other'), 'monthly_amount' => 3100000, 'active_from' => '2026-12-01', 'active_until' => '2026-12-10']);

    expect(($this->profit)('2026-12-01', '2026-12-31')['operating'])->toBe(1000000);
});

it('leaves an unpaid live order out of HPP and portions, and counts a paid one once', function () {
    $beans = stocked('Beans', 100);
    $beans->forceFill(['avg_cost' => 1000])->save();
    $latte = dish('Latte', [$beans->id => 2]);
    soldOrder('2026-12-10 12:00:00', [$latte->id => 4]);
    $bill = DB::table('bills')->insertGetId(['number' => 'U-1', 'type' => 'takeaway', 'guest_name' => 'G', 'status' => 'open', 'business_date' => '2026-12-10', 'opened_at' => '2026-12-10 13:00:00']);
    $order = DB::table('orders')->insertGetId(['bill_id' => $bill, 'number' => 'U-1', 'source' => 'cashier', 'status' => 'cooking', 'created_at' => '2026-12-10 13:00:00']);
    DB::table('order_lines')->insert(['order_id' => $order, 'menu_item_id' => $latte->id, 'name' => 'x', 'qty' => 7, 'unit_price' => 35000, 'options' => '[]', 'choice_ids' => '[]', 'created_at' => '2026-12-10 13:00:00']);

    expect(($this->profit)('2026-12-01', '2026-12-31'))->toMatchArray(['hpp' => 8000, 'portions' => 4]);
});

it('adds the shared per-portion cost to HPP', function () {
    $oil = stocked('Oil', 100);
    $oil->forceFill(['avg_cost' => 100, 'shared_batch_qty' => 10])->save();
    $latte = dish('Latte', []);
    $latte->sharedIngredients()->attach($oil->id);
    $user = User::factory()->create()->assignRole('Owner');
    // One completed cycle: 10 × 100 = 1.000 over the 4 portions sold between the two replacements.
    foreach (['2026-12-01 08:00:00', '2026-12-05 08:00:00'] as $at) {
        SharedReplacement::create(['ingredient_id' => $oil->id, 'batch_qty' => 10, 'unit_cost' => 1000, 'user_id' => $user->id, 'replaced_at' => $at]);
    }
    soldOrder('2026-12-03 12:00:00', [$latte->id => 4]);
    soldOrder('2026-12-10 12:00:00', [$latte->id => 2]);

    // 250 a portion × 6 sold in the period.
    expect(($this->profit)('2026-12-01', '2026-12-31')['hpp'])->toBe(1500);
});
