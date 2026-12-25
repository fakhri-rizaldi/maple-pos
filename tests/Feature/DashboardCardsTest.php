<?php

use App\Models\Bill;
use App\Models\Bundle;
use App\Models\MenuDiscount;
use App\Models\OperatingCost;
use App\Models\Order;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->cards = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)))->get('/dashboard')->viewData('page')['props']['cards'];
});

it('lists running promos (with or without an end time) and sellable bundles, and says nothing else when none run', function () {
    expect(($this->cards)('Dapur'))->toMatchArray(['promos' => [], 'bundles' => []]);

    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    MenuDiscount::create(['name' => 'Happy Hour', 'type' => 'percent', 'value' => 20, 'days' => [1, 2, 3, 4, 5, 6, 7], 'starts_at' => '10:00', 'ends_at' => '16:00', 'is_active' => true])->items()->attach($burger);
    MenuDiscount::create(['name' => 'All day', 'type' => 'percent', 'value' => 5, 'days' => [1, 2, 3, 4, 5, 6, 7], 'is_active' => true])->items()->attach($burger);
    Bundle::create(['name' => 'Combo', 'price' => 40000, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->create(['menu_item_id' => $burger->id, 'qty' => 1]);

    $c = ($this->cards)('Dapur');
    expect($c['promos'])->toBe([['name' => 'Happy Hour', 'type' => 'percent', 'value' => 20, 'until' => '16:00'], ['name' => 'All day', 'type' => 'percent', 'value' => 5, 'until' => null]])
        ->and($c['bundles'])->toBe([['name' => 'Combo', 'price' => 40000]]);
});

it('counts what needs attention for those who can act, and the profit only for costs.manage', function () {
    $table = Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 4]);
    alwaysOpen();
    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    $this->postJson("/t/{$table->qr_token}/orders", ['idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]]])->assertRedirect();
    $this->postJson("/t/{$table->qr_token}/orders", ['idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]]])->assertRedirect();
    expect(Order::where('status', 'waiting')->where('source', 'qr')->count())->toBe(2);
    Bill::query()->update(['opened_at' => now()->subHours(3)]);
    $low = stocked('Beans', 1);
    $low->update(['min_stock' => 5]);

    // Kasir acts on orders and bills, not on stock, and sees no profit.
    expect(($this->cards)('Kasir'))->toMatchArray(['attention' => ['incoming' => 2, 'long_open' => 1, 'low_stock' => null], 'profit' => null]);
    // The kitchen has nothing to act on.
    expect(($this->cards)('Dapur'))->toMatchArray(['attention' => null, 'profit' => null]);
    $owner = ($this->cards)('Owner');
    expect($owner['attention'])->toBe(['incoming' => 2, 'long_open' => 1, 'low_stock' => 1])
        ->and($owner['profit'])->toBe(['gross' => 0, 'net' => 0, 'operating_today' => 0, 'need_portions' => null, 'per_portion' => null, 'sold' => 0, 'break_even' => null]);
});

// 3.100.000 a month in December: 100.000 a day. A Burger sells at 20.000 with HPP 0.
function burgerAgainstRent(int $history, int $today, string $on = '2026-11-20', int $monthly = 3_100_000): void
{
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => $monthly, 'active_from' => '2026-01-01']);
    $burger = tap(dish('Burger', [stocked('Bun', 10)->id => 1]))->update(['price' => 20000]);
    $history && soldOrder("$on 12:00:00", [$burger->id => $history]);
    $today && soldOrder(now()->toDateTimeString(), [$burger->id => $today]);
}

it('shows today\'s gross and net, and the portions still needed', function () {
    burgerAgainstRent(300, 1);

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 20000, 'net' => -80000, 'operating_today' => 100000, 'per_portion' => 20000, 'need_portions' => 4]);
});

it('says today\'s costs are covered once gross passes the share', function () {
    burgerAgainstRent(300, 6);

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 120000, 'net' => 20000, 'need_portions' => 0]);
});

it('keeps charging today its share after the month is already covered', function () {
    burgerAgainstRent(200, 1, '2026-12-05');

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['net' => -80000, 'sold' => 201, 'break_even' => 155]);
});

it('does not estimate portions without sales history', function () {
    burgerAgainstRent(300, 0, '2026-11-10'); // the 30 business days start on 11 November

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 0, 'net' => -100000, 'per_portion' => null, 'need_portions' => null]);
});

it('charges today\'s share before the first sale of the day', function () {
    burgerAgainstRent(300, 0);

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 0, 'net' => -100000, 'need_portions' => 5]);
});

it('rounds the portions needed up', function () {
    burgerAgainstRent(300, 0, monthly: 2_790_000); // 90.000 a day, 4,5 portions of 20.000

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['operating_today' => 90000, 'per_portion' => 20000, 'need_portions' => 5]);
});

it('counts a sale before the day start for the previous business day', function () {
    burgerAgainstRent(1, 0, '2026-12-10'); // sold at 12:00, moved to 03:00
    DB::table('payments')->update(['created_at' => '2026-12-10 03:00:00']);

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 0, 'net' => -100000]);
    Carbon::setTestNow('2026-12-10 03:30:00 Asia/Jakarta');
    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => 20000, 'net' => -80000]);
});

it('does not estimate portions when they sell at a loss', function () {
    burgerAgainstRent(300, 1);
    DB::table('order_lines')->update(['unit_cost' => 30000]);

    expect(($this->cards)('Owner')['profit'])->toMatchArray(['gross' => -10000, 'net' => -110000, 'per_portion' => -10000, 'need_portions' => null]);
});
