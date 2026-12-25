<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OperatingCostCategory;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

pest()->group('fidelity')->in('Browser/Fidelity');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** Ingredient in pcs with a stock level (needs UnitSeeder). */
// Every staff screen reachable from the sidebar; add new routes here.
const STAFF_ROUTES = ['/dashboard', '/pos', '/kitchen', '/orders', '/shifts', '/reports/sales', '/reports/attendance', '/reports/insights', '/menu', '/ingredients', '/suppliers', '/users', '/customers', '/tables', '/access', '/parameters', '/goods-receipts', '/stock-opname', '/stock-history', '/settings'];

function stocked(string $name, float $stock): Ingredient
{
    $i = Ingredient::create(['name' => $name, 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'yield_pct' => 100]);

    $i->forceFill(['stock_qty' => $stock])->save();

    return $i;
}

function dish(string $name, array $recipe): MenuItem
{
    $item = MenuItem::create(['menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'name' => $name, 'price' => 35000, 'is_available' => true, 'show_in_qr' => true, 'allow_notes' => false]);
    foreach ($recipe as $ingredient => $qty) {
        $item->recipeLines()->create(['ingredient_id' => $ingredient, 'qty' => $qty, 'unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'base_qty' => $qty]);
    }

    return $item;
}

/** Staff orders and payments need an open cash shift. */
function openShift(User $by): Shift
{
    return ShiftService::open($by, 0, (string) Str::uuid());
}

function closeShift(): void
{
    $shift = ShiftService::current();
    ShiftService::close($shift, $shift->opener, ShiftService::expectedCash($shift), null);
}

/** Browser tests: every page visited from now on is seen as this demo user. */
function actingAsDemo(string $username): User
{
    test()->actingAs($user = User::firstWhere('username', $username));

    return $user;
}

/** The table QR menu only takes orders during opening hours; flows that place guest orders run round the clock so they do not depend on the time of day. */
function alwaysOpen(): void
{
    Setting::put('opens', '00:00');
    Setting::put('closes', '00:00');
    Setting::put('open_days', [1, 2, 3, 4, 5, 6, 7]);
}

/**
 * A paid order written straight to the tables, for long sales histories. $lines: menu item id => quantity, at the menu price.
 * Needs a shift and returns the order id.
 */
function soldOrder(string $at, array $lines, int $discount = 0, bool $refunded = false): int
{
    static $n = 0;
    $n++;
    $shift = Shift::value('id') ?? openShift(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->id;
    $prices = MenuItem::whereKey(array_keys($lines))->pluck('price', 'id');
    $subtotal = collect($lines)->map(fn ($qty, $id) => $qty * $prices[$id])->sum();
    $bill = DB::table('bills')->insertGetId(['number' => "SO-$n", 'type' => 'takeaway', 'guest_name' => 'G', 'status' => 'paid', 'business_date' => substr($at, 0, 10), 'opened_at' => $at]);
    $order = DB::table('orders')->insertGetId(['bill_id' => $bill, 'number' => "SO-$n", 'source' => 'cashier', 'status' => 'picked_up', 'created_at' => $at]);
    $payment = DB::table('payments')->insertGetId(['bill_id' => $bill, 'shift_id' => $shift, 'payment_method_id' => 1, 'user_id' => Shift::find($shift)->opened_by, 'idempotency_key' => (string) Str::uuid(),
        'subtotal' => $subtotal, 'bill_discount_amount' => $discount, 'tax' => 999, 'total' => $subtotal - $discount + 999, 'received' => $subtotal + 999, 'created_at' => $at, 'refunded_at' => $refunded ? $at : null]);
    foreach ($lines as $id => $qty) {
        DB::table('order_lines')->insert(['order_id' => $order, 'menu_item_id' => $id, 'name' => 'x', 'qty' => $qty, 'unit_price' => $prices[$id], 'options' => '[]', 'choice_ids' => '[]', 'payment_id' => $payment, 'created_at' => $at]);
    }

    return $order;
}

/** A finished insights run of $day with these stored net sales forecasts (date => value). */
function pastRun(string $day, array $sales, string $status = 'success'): int
{
    $run = DB::table('insight_runs')->insertGetId(['kind' => 'weekly', 'status' => $status, 'business_date' => $day, 'params' => '{}', 'result' => '{}', 'started_at' => "$day 05:00"]);
    foreach ($sales as $date => $v) {
        DB::table('insight_forecasts')->insert(['run_id' => $run, 'date' => $date, 'metric' => 'sales', 'value' => $v, 'low' => $v, 'high' => $v]);
    }

    return $run;
}

/** One of the operating cost categories the migration creates. */
function costCategory(string $name): int
{
    return OperatingCostCategory::where('name', $name)->value('id');
}
