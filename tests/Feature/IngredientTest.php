<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ParameterValue;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockLedger;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($this->owner);
    ParameterValue::ensure('ingredient_category', 'Vegetables');
    $this->g = Unit::where('symbol', 'g')->first();
    $this->kg = Unit::where('symbol', 'kg')->first();
    $this->ml = Unit::where('symbol', 'ml')->first();
});

function ingredientPayload(array $over = []): array
{
    return $over + [
        'name' => 'Lettuce', 'category' => 'Vegetables', 'base_unit_id' => test()->g->id,
        'yield_pct' => 80, 'min_stock' => 1000, 'supplier_id' => null, 'lead_time_days' => null, 'is_active' => true,
        'purchase_units' => [['name' => 'Bag 5 kg', 'contains_qty' => 5, 'unit_id' => test()->kg->id]],
    ];
}

it('lists ingredients and creates one with purchase units in base units', function () {
    $this->post('/ingredients', ingredientPayload())->assertRedirect();
    $this->get('/ingredients')->assertOk();

    $i = Ingredient::firstOrFail();
    expect($i->purchaseUnits->first()->contains_qty)->toBe(5000.0);
});

it('refuses a unit of another type for an ingredient line', function () {
    $this->post('/ingredients', ingredientPayload([
        'purchase_units' => [['name' => 'Bottle', 'contains_qty' => 1, 'unit_id' => $this->ml->id]],
    ]))->assertSessionHasErrors(['purchase_units.0.unit_id' => 'Unit must be a weight unit']);

    expect(Ingredient::count())->toBe(0);
});

it('rejects a non-base unit as the base unit', function () {
    $this->post('/ingredients', ingredientPayload(['base_unit_id' => $this->kg->id]))->assertSessionHasErrors('base_unit_id');
});

it('never accepts stock_qty or avg_cost from the form', function () {
    $this->post('/ingredients', ingredientPayload(['stock_qty' => 999, 'avg_cost' => 999]))->assertRedirect();
    $i = Ingredient::firstOrFail();
    expect($i->stock_qty)->toBe(0.0)->and($i->avg_cost)->toBe(0.0);

    $this->put("/ingredients/{$i->id}", ingredientPayload(['stock_qty' => 999, 'avg_cost' => 999]))->assertRedirect();
    expect($i->fresh()->stock_qty)->toBe(0.0)->and($i->fresh()->avg_cost)->toBe(0.0);
});

it('updates purchase units keeping the last price and archives a used ingredient instead of deleting', function () {
    $this->post('/ingredients', ingredientPayload());
    $i = Ingredient::firstOrFail();
    $pu = $i->purchaseUnits->first();
    $pu->forceFill(['last_price' => 75000])->save();

    $this->put("/ingredients/{$i->id}", ingredientPayload([
        'purchase_units' => [['id' => $pu->id, 'name' => 'Sack', 'contains_qty' => 6, 'unit_id' => $this->kg->id]],
    ]))->assertRedirect();
    expect($pu->fresh())->name->toBe('Sack')->last_price->toBe(75000);

    // A stock movement makes it used, so Delete archives it.
    DB::table('stock_movements')->insert(['ingredient_id' => $i->id, 'type' => 'adjustment', 'qty_change' => 1, 'balance_after' => 1, 'unit_cost' => 0]);
    $this->delete("/ingredients/{$i->id}")->assertRedirect();
    expect($i->fresh())->is_active->toBeFalse()->archived_at->not->toBeNull();
});

it('blocks ingredient pages without master.ingredients', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));

    $this->actingAs($kasir)->get('/ingredients')->assertForbidden();
    $this->actingAs($kasir)->post('/ingredients', ingredientPayload())->assertForbidden();
});

it('blocks a base unit change while the ingredient has stock', function () {
    $this->post('/ingredients', ingredientPayload());
    $i = Ingredient::firstOrFail();
    $ml = ['purchase_units' => [['name' => 'Bottle', 'contains_qty' => 1, 'unit_id' => $this->ml->id]], 'base_unit_id' => $this->ml->id];

    $i->forceFill(['stock_qty' => 3000])->save();
    $this->put("/ingredients/{$i->id}", ingredientPayload($ml))
        ->assertSessionHasErrors(['base_unit_id' => 'The base unit cannot change while the ingredient has stock.']);
    expect($i->fresh()->base_unit_id)->toBe($this->g->id);

    $i->forceFill(['stock_qty' => 0])->save();
    $this->put("/ingredients/{$i->id}", ingredientPayload($ml))->assertSessionHasNoErrors();
    expect($i->fresh()->base_unit_id)->toBe($this->ml->id);
});

it('refuses to remove a purchase unit used by goods receipts', function () {
    $this->post('/ingredients', ingredientPayload(['purchase_units' => [['name' => 'Kg', 'contains_qty' => 1, 'unit_id' => $this->kg->id]]]));
    $i = Ingredient::firstOrFail();
    $pu = $i->purchaseUnits->first();
    $gr = GoodsReceipt::create(['number' => 'GR-9999', 'received_on' => '2026-12-12', 'user_id' => $this->owner->id]);
    $gr->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $pu->id, 'qty' => 1, 'price' => 1000, 'line_total' => 1000, 'base_qty' => 1000]);

    $this->put("/ingredients/{$i->id}", ingredientPayload(['purchase_units' => []]))
        ->assertSessionHasErrors(['purchase_units' => "Purchase unit 'Kg' is used by goods receipts."]);
    expect($pu->fresh())->not->toBeNull();
});

it('blocks a base unit change once the ingredient has stock movements', function () {
    $this->post('/ingredients', ingredientPayload());
    $i = Ingredient::firstOrFail();
    DB::transaction(fn () => StockLedger::move($i, 100, 'adjustment'));
    DB::transaction(fn () => StockLedger::move($i, -100, 'adjustment'));

    $this->put("/ingredients/{$i->id}", ingredientPayload([
        'base_unit_id' => $this->ml->id, 'purchase_units' => [['name' => 'Bottle', 'contains_qty' => 1, 'unit_id' => $this->ml->id]],
    ]))->assertSessionHasErrors(['base_unit_id' => 'The base unit cannot change once the ingredient has stock movements.']);
});

it('counts the menu items whose recipe uses an ingredient, once each, and lists in creation order', function () {
    $cat = MenuCategory::create(['name' => 'Food']);
    $lettuce = Ingredient::create(['name' => 'Lettuce', 'base_unit_id' => $this->g->id]);
    $beef = Ingredient::create(['name' => 'Beef', 'base_unit_id' => $this->g->id]);
    foreach (['Burger', 'Salad'] as $name) {
        $item = MenuItem::create(['name' => $name, 'menu_category_id' => $cat->id, 'price' => 1000]);
        $item->recipeLines()->create(['ingredient_id' => $lettuce->id, 'qty' => 10, 'unit_id' => $this->g->id, 'base_qty' => 10]);
        $item->recipeLines()->create(['ingredient_id' => $lettuce->id, 'qty' => 5, 'unit_id' => $this->g->id, 'base_qty' => 5]); // twice in one recipe still counts one menu item
    }

    $rows = $this->get('/ingredients')->assertOk()->viewData('page')['props']['ingredients'];

    expect(collect($rows)->pluck('menu_items_count', 'name')->all())->toBe(['Lettuce' => 2, 'Beef' => 0]);
});

it('gives an ingredient saved without purchase units a base-unit one, so it can be received', function () {
    $this->post('/ingredients', ingredientPayload(['purchase_units' => []]))->assertRedirect();

    $units = Ingredient::firstOrFail()->purchaseUnits;
    expect($units)->toHaveCount(1)
        ->and($units->first()->name)->toBe('g')
        ->and($units->first()->contains_qty)->toBe(1.0);
});

it('backfills a base-unit purchase unit for existing ingredients that have none', function () {
    $bare = Ingredient::create(['name' => 'Salt', 'category' => 'Dry', 'base_unit_id' => $this->g->id]);
    $migration = require database_path('migrations/2026_12_15_000001_backfill_base_purchase_units.php');
    $migration->up();
    $migration->up(); // idempotent

    expect($bare->purchaseUnits()->pluck('contains_qty')->all())->toBe([1.0]);
});

it('adds a purchase unit from the goods receipt line, once per name', function () {
    $i = Ingredient::create(['name' => 'Flour', 'base_unit_id' => $this->g->id]);

    $this->post("/ingredients/{$i->id}/purchase-units", ['name' => 'Box', 'contains_qty' => 12])->assertRedirect();
    expect($i->purchaseUnits()->where('name', 'Box')->sole()->contains_qty)->toBe(12.0);

    $this->post("/ingredients/{$i->id}/purchase-units", ['name' => 'box', 'contains_qty' => 5])
        ->assertSessionHasErrors(['name' => 'This ingredient already has a unit called box.']);
    $this->post("/ingredients/{$i->id}/purchase-units", ['name' => 'Sack', 'contains_qty' => 0])->assertSessionHasErrors('contains_qty');
    expect($i->purchaseUnits()->count())->toBe(1);
});

it('keeps adding a purchase unit from the receipt line to people who can edit ingredients', function () {
    $i = Ingredient::create(['name' => 'Flour', 'base_unit_id' => $this->g->id]);
    $gr = GoodsReceipt::create(['number' => 'GR-1', 'received_on' => now()->toDateString(), 'user_id' => $this->owner->id]);
    $this->get("/goods-receipts/{$gr->id}")->assertInertia(fn ($p) => $p->where('can_add_unit', true));

    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));
    $this->post("/ingredients/{$i->id}/purchase-units", ['name' => 'Box', 'contains_qty' => 12])->assertForbidden();
    $this->get("/goods-receipts/{$gr->id}")->assertInertia(fn ($p) => $p->where('can_add_unit', false));
});
