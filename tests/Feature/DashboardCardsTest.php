<?php

use App\Models\Bill;
use App\Models\Bundle;
use App\Models\MenuDiscount;
use App\Models\Order;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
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
        ->and($owner['profit'])->toBe(['gross' => null, 'net' => null, 'covered' => true, 'operating_today' => 0, 'sold' => 0, 'break_even' => null]);
});

// 3.100.000 a month in December: 100.000 a day. Today one Burger sells (HPP 0); earlier in the month, enough or not enough to cover the month.
it('stops charging today its share of operating costs once the month\'s gross covers them', function (int $earlier, bool $covered) {
    \App\Models\OperatingCost::create(['name' => 'Rent', 'category' => 'rent', 'monthly_amount' => 3_100_000, 'active_from' => '2026-01-01']);
    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    $earlier && soldOrder('2026-12-05 12:00:00', [$burger->id => $earlier]);
    soldOrder(now()->toDateTimeString(), [$burger->id => 1]);

    $p = ($this->cards)('Owner')['profit'];
    expect($p['covered'])->toBe($covered)->and($p['operating_today'])->toBe(100000)
        ->and($p['net'])->toBe($covered ? $p['gross'] : $p['gross'] - 100000);
})->with([[200, true], [0, false]]);
