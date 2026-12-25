<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Restock;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    CarbonImmutable::setTestNow($this->now = CarbonImmutable::parse('2026-12-12 12:00', 'Asia/Jakarta'));
    $this->g = Unit::where('symbol', 'g')->value('id');
});
afterEach(fn () => CarbonImmutable::setTestNow());

/** An ingredient with $stock on hand, one purchase unit of $pack base units, and $used consumed (one sale) at $when. */
function usedIngredient(string $name, float $stock, float $used, array $over = [], float $pack = 1000, string $when = '2026-12-10 10:00'): Ingredient
{
    $i = Ingredient::create($over + ['name' => $name, 'base_unit_id' => test()->g, 'min_stock' => 0, 'lead_time_days' => 1, 'buy_every_days' => 7]);
    $i->forceFill(['stock_qty' => $stock])->save();
    $i->purchaseUnits()->where('name', '!=', 'Pack')->delete();
    $i->purchaseUnits()->create(['name' => 'Pack', 'contains_qty' => $pack]);
    if ($used) {
        consume($i, $used, 'sale', $when);
    }

    return $i;
}

function consume(Ingredient $i, float $qty, string $type, string $when): void
{
    StockMovement::forceCreate(['ingredient_id' => $i->id, 'type' => $type, 'qty_change' => -$qty, 'balance_after' => 0, 'unit_cost' => 0, 'created_at' => CarbonImmutable::parse($when, 'Asia/Jakarta')]);
}

it('applies need = daily x (lead + buy every) + min stock, minus stock', function () {
    // 1400 g used in 14 days = 100 g/day; need = 100 x (2 + 7) + 500 = 1400; stock 300 -> buy 1100 -> 2 packs of 1000.
    usedIngredient('Cheese', 300, 1400, ['lead_time_days' => 2, 'min_stock' => 500]);

    expect(Restock::suggestions()[0])->daily_usage->toBe(100.0)->buy_units->toBe(2)->base_qty->toBe(2000.0)->unit_name->toBe('Pack');
});

it('counts sale, void waste and spoiled waste but not receipts or adjustments', function () {
    $i = usedIngredient('Beef', 0, 0);
    consume($i, 700, 'sale', '2026-12-11 10:00');
    consume($i, 140, 'waste_void', '2026-12-11 10:00');
    consume($i, 140, 'waste_spoiled', '2026-12-11 10:00');
    consume($i, -5000, 'goods_receipt', '2026-12-11 10:00');
    consume($i, -5000, 'adjustment', '2026-12-11 10:00');
    consume($i, 5000, 'adjustment', '2026-12-11 10:00');

    expect(Restock::suggestions()[0]['daily_usage'])->toBe(70.0);
});

it('counts a shared replacement as usage on top of the recipes, and nets out an undone one', function () {
    // 600 ml/day in recipes (14 days) plus five 5000 ml replacements, 3 days apart.
    $oil = usedIngredient('Oil', 25000, 8400, ['base_unit_id' => Unit::where('symbol', 'ml')->value('id')]);
    foreach (['2026-11-29', '2026-12-02', '2026-12-05', '2026-12-08', '2026-12-11'] as $day) {
        consume($oil, 5000, 'shared_replace', "$day 21:00");
    }
    consume($oil, 5000, 'shared_replace', '2026-12-12 09:00');
    consume($oil, -5000, 'shared_replace', '2026-12-12 09:05'); // undone

    $row = Restock::suggestions()[0];
    expect($row['daily_usage'])->toBe(33400 / 14)->and(round($row['days_left'], 1))->toBe(10.5);
});

it('rounds the buy quantity up to whole purchase units and never goes negative', function () {
    // 14 g/day, lead 1 + 7 days, no min: need 112; stock 0 -> 112 g -> 1 pack of 1000 (not 0.112).
    usedIngredient('Salt', 0, 196);
    // Plenty of stock: need 112, stock 5000 -> buy 0, never negative.
    usedIngredient('Sugar', 5000, 196);
    // Exactly one pack needed: need 8 x 125 = 1000, stock 0 -> exactly 1 pack, not 2.
    usedIngredient('Rice', 0, 1750);

    $by = collect(Restock::suggestions())->keyBy('name');
    expect($by['Salt']['buy_units'])->toBe(1)->and($by['Salt']['base_qty'])->toBe(1000.0)
        ->and($by['Sugar']['buy_units'])->toBe(0)->and($by['Sugar']['enough_until'])->not->toBeNull()
        ->and($by['Rice']['buy_units'])->toBe(1);
});

it('says enough until stock lasts and sets the order-by date from lead time', function () {
    // 100 g/day, stock 1000 -> 10 days; buy 0 (need 100 x 8 = 800); lead 1 -> order by today + 9.
    usedIngredient('Flour', 1000, 1400);

    expect(Restock::suggestions()[0])->enough_until->toBe('2026-12-22')->order_by->toBe('2026-12-21')->buy_units->toBe(0);
});

it('colours by days left with the edges at 2 and 4', function (float $stock, string $tone) {
    usedIngredient('X', $stock, 1400); // 100 g/day

    expect(Restock::suggestions()[0]['tone'])->toBe($tone);
})->with([[0, 'danger'], [200, 'danger'], [201, 'warning'], [400, 'warning'], [401, 'success']]);

it('sorts by days left and shows the top five', function () {
    foreach ([700, 100, 600, 300, 500, 200, 400] as $stock) {
        usedIngredient("Item $stock", $stock, 1400);
    }

    expect(collect(Restock::suggestions())->pluck('name')->all())->toBe(['Item 100', 'Item 200', 'Item 300', 'Item 400', 'Item 500']);
});

it('hides ingredients without usage, inactive ones and net returns', function () {
    usedIngredient('Unused', 100, 0);
    usedIngredient('Gone', 100, 1400)->update(['is_active' => false]);
    $net = usedIngredient('Net', 100, 0);
    consume($net, -50, 'sale', '2026-12-10 10:00');

    expect(Restock::suggestions())->toBe([]);
});

it('reads the 14 business-day window with the 04:00 day start', function () {
    // At 2026-12-12 12:00 today is 12 Dec; the window opens 29 Nov 04:00.
    usedIngredient('Inside', 0, 140, when: '2026-11-29 04:00');
    usedIngredient('Outside', 0, 140, when: '2026-11-29 03:59');
    $early = usedIngredient('Late night', 0, 0);
    consume($early, 140, 'sale', '2026-12-12 02:00'); // still the 11 Dec business day

    expect(collect(Restock::suggestions())->pluck('name')->sort()->values()->all())->toBe(['Inside', 'Late night']);
});

it('uses the last received purchase unit of the supplier, else the first', function () {
    $supplier = Supplier::create(['name' => 'Pasar', 'lead_time_days' => 1]);
    $other = Supplier::create(['name' => 'Other', 'lead_time_days' => 1]);
    $i = usedIngredient('Beef', 0, 1400, ['supplier_id' => $supplier->id], pack: 1000);
    $bag = $i->purchaseUnits()->create(['name' => 'Bag', 'contains_qty' => 5000]);
    $user = User::factory()->create();
    $receive = fn (Supplier $s, $unit, string $at) => GoodsReceipt::forceCreate(['number' => 'GR-'.$at, 'supplier_id' => $s->id, 'received_on' => '2026-12-01', 'status' => 'posted', 'user_id' => $user->id, 'posted_at' => $at])
        ->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $unit->id, 'qty' => 1, 'price' => 1, 'line_total' => 1, 'base_qty' => $unit->contains_qty]);

    expect(Restock::suggestions()[0]['unit_name'])->toBe('Pack');
    $receive($supplier, $bag, '2026-12-05');
    $receive($other, $i->purchaseUnits()->where('name', 'Pack')->first(), '2026-12-09'); // another supplier's receipt doesn't count
    $row = Restock::suggestions()[0];
    expect($row['unit_name'])->toBe('Bag')->and($row['buy_units'])->toBe(1); // need 800 of a 5000 g bag
});

it('shows the card only to users who can receive goods, in a bounded number of queries', function () {
    foreach (range(1, 8) as $n) {
        usedIngredient("Item $n", $n * 100, 1400);
    }
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));

    \Illuminate\Support\Facades\DB::flushQueryLog();
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $this->get('/goods-receipts')->assertOk()->assertInertia(fn ($p) => $p->has('restock', 5)->where('restock.0.name', 'Item 1'));
    expect(count(\Illuminate\Support\Facades\DB::getQueryLog()))->toBeLessThan(30);

    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')));
    $this->get('/goods-receipts')->assertForbidden();
});

it('saves buy every within 1 to 90 days', function () {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $i = usedIngredient('Lettuce', 0, 0);
    $put = fn (int $days) => $this->put("/ingredients/{$i->id}", ['name' => 'Lettuce', 'base_unit_id' => $this->g, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'buy_every_days' => $days,
        'purchase_units' => [['id' => $i->purchaseUnits->first()->id, 'name' => 'Pack', 'contains_qty' => 1000, 'unit_id' => $this->g]]]);

    $put(3)->assertSessionHasNoErrors();
    expect($i->fresh()->buy_every_days)->toBe(3);
    $put(0)->assertSessionHasErrors('buy_every_days');
    $put(91)->assertSessionHasErrors('buy_every_days');
    expect($i->fresh()->buy_every_days)->toBe(3);
});

it('nets a voided sale out of usage', function () {
    $i = usedIngredient('Beef', 100, 50);
    StockMovement::forceCreate(['ingredient_id' => $i->id, 'type' => 'return_void', 'qty_change' => 50, 'balance_after' => 0, 'unit_cost' => 0, 'created_at' => CarbonImmutable::parse('2026-12-10 10:05', 'Asia/Jakarta')]);

    expect(Restock::suggestions())->toBe([]);
});

it('gives users without stock.history the buy quantity but no stock figures', function () {
    usedIngredient('Beef', 100, 1400);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));
    $json = json_encode($this->get('/goods-receipts')->assertOk()->assertInertia(fn ($p) => $p->has('restock.0.buy_units')->has('restock.0.order_by')->missing('restock.0.stock')->missing('restock.0.days_left'))->viewData('page')['props']['restock']);
    expect($json)->not->toContain('stock')->not->toContain('days_left');

    // Exactly these keys, so a new field cannot leak stock by accident; a row with nothing to buy (enough_until) is dropped.
    usedIngredient('Plenty', 100000, 1400);
    $rows = $this->get('/goods-receipts')->viewData('page')['props']['restock'];
    expect(collect($rows)->pluck('name')->all())->toBe(['Beef'])
        ->and(array_keys($rows[0]))->toEqualCanonicalizing(['id', 'name', 'buy_units', 'unit_name', 'base_qty', 'base_unit', 'order_by']);

    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $this->get('/goods-receipts')->assertInertia(fn ($p) => $p->has('restock.0.stock')->has('restock.0.days_left'));
});

it('sends no stock_qty to the waste dialog on Kitchen or Stock History for users without stock.history', function () {
    usedIngredient('Beef', 100, 0);
    $this->actingAs($dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));
    foreach (['/kitchen'] as $url) {
        expect(json_encode($this->get($url)->assertOk()->viewData('page')['props']))->not->toContain('stock_qty');
    }
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    expect(json_encode($this->get('/stock-history')->assertOk()->viewData('page')['props']['waste']))->not->toContain('stock_qty');
});
