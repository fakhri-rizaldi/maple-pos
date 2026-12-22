<?php

use App\Models\Bundle;
use App\Models\Ingredient;
use App\Models\OrderLine;
use App\Models\Unit;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\CostBreakdown;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    alwaysOpen();
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    openShift($this->kasir);
    $this->bun = stocked('Bun', 100);
    $this->bun->forceFill(['avg_cost' => 2000])->save();
    $this->cheese = stocked('Cheese', 100);
    $this->cheese->forceFill(['avg_cost' => 3000])->save();
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1]);
    $group = $this->burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 2, 'sort' => 0]);
    $this->extra = $group->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $this->extra->recipeLines()->create(['ingredient_id' => $this->cheese->id, 'base_qty' => 1]);
    $this->noBun = $group->choices()->create(['name' => 'No bun', 'price_delta' => 0, 'sort' => 1, 'is_active' => true]);
    $this->noBun->recipeLines()->create(['ingredient_id' => $this->bun->id, 'base_qty' => -1]);
});

/** A takeaway at the cashier with one line per [choice ids, qty]. */
function costOrder(array $lines)
{
    return OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi',
        'lines' => array_map(fn ($l) => ['menu_item_id' => test()->burger->id, 'qty' => $l[1], 'choice_ids' => $l[0]], $lines)], test()->kasir, (string) Str::uuid());
}

it('stores the cost of the recipe and the chosen options on each line', function () {
    $order = costOrder([[[$this->extra->id], 2], [[], 1], [[$this->noBun->id], 1]]);

    expect($order->lines()->orderBy('id')->pluck('unit_cost')->all())->toBe([5000, 2000, 0]);
});

it('stores it on bundle component lines too', function () {
    $b = Bundle::create(['name' => 'Duo', 'price' => 60000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $this->burger->id, 'qty' => 1]);
    $g = $b->groups()->create(['name' => 'Second', 'pick' => 1, 'sort' => 0]);
    $opt = $g->options()->create(['menu_item_id' => $this->burger->id, 'upcharge' => 0, 'sort' => 0]);
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'bundles' => [[
        'bundle_id' => $b->id, 'qty' => 1,
        'picks' => ['groups' => [$g->id => [['option_id' => $opt->id]]], 'choices' => [$b->items()->value('id') => []]],
    ]]], $this->kasir, (string) Str::uuid());

    expect($order->lines)->toHaveCount(2)->and($order->lines->pluck('unit_cost')->unique()->all())->toBe([2000]);
});

it('keeps the per-unit cost on a split copy', function () {
    $line = costOrder([[[], 3]])->lines[0];
    OrderService::splitLine($line, 1);

    expect(OrderLine::orderBy('id')->get()->map(fn ($l) => [$l->qty, $l->unit_cost])->all())->toBe([[2, 2000], [1, 2000]]);
});

it('keeps the stored cost when the ingredient cost changes later', function () {
    $line = costOrder([[[], 1]])->lines[0];
    $this->bun->forceFill(['avg_cost' => 9000])->save();

    expect($line->fresh()->unit_cost)->toBe(2000);
});

/** A paid takeaway of these [choice ids, qty] lines; returns forPeriod(today, today)['hpp']. */
function paidHpp(array $lines): int
{
    $order = costOrder($lines);
    PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 1_000_000, (string) Str::uuid(), test()->kasir);

    return CostBreakdown::forPeriod(BusinessDay::date(), BusinessDay::date())['hpp'];
}

it('counts chosen extras in the HPP of the day', function () {
    expect(paidHpp([[[$this->extra->id], 1]]))->toBe(5000);
});

it('keeps the HPP of a past sale when the ingredient\'s cost changes later', function () {
    paidHpp([[[], 2]]);
    $this->bun->forceFill(['avg_cost' => 9000])->save();

    expect(CostBreakdown::forPeriod(BusinessDay::date(), BusinessDay::date())['hpp'])->toBe(4000);
});

it('prices a line without a stored cost at today\'s recipe cost', function () {
    soldOrder(now()->toDateTimeString(), [$this->burger->id => 2]);

    expect(CostBreakdown::forPeriod(BusinessDay::date(), BusinessDay::date())['hpp'])->toBe(4000);
});

it('still adds shared ingredients per portion', function () {
    $oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => Unit::where('symbol', 'ml')->value('id'), 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
    $oil->sharedMenuItems()->attach($this->burger->id);
    DB::table('shared_replacements')->insert([
        ['ingredient_id' => $oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->kasir->id, 'replaced_at' => now()->subDays(3)],
        ['ingredient_id' => $oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->kasir->id, 'replaced_at' => now()->subDay()],
    ]);
    soldOrder(now()->subDays(2)->toDateTimeString(), [$this->burger->id => 125]); // 100.000 over 125 portions: 800 each

    expect(paidHpp([[[$this->extra->id], 1]]))->toBe(5000 + 800);
});

it('backfills lines that have no cost yet, once', function () {
    $order = costOrder([[[], 1], [[$this->extra->id], 1]]);
    OrderLine::query()->update(['unit_cost' => null]);
    $migration = require database_path('migrations/2026_12_22_000004_backfill_order_line_unit_cost.php');

    $migration->up();
    expect($order->lines()->orderBy('id')->pluck('unit_cost')->all())->toBe([2000, 5000]);

    $order->lines()->orderBy('id')->first()->forceFill(['unit_cost' => 1234])->save();
    $migration->up();
    expect($order->lines()->orderBy('id')->pluck('unit_cost')->all())->toBe([1234, 5000]);
});
