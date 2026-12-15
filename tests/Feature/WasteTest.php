<?php

use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    ParameterValue::seedFromData();
    $this->dapur = tap(User::factory()->create(['name' => 'Budi']), fn ($u) => $u->assignRole('Dapur'));
    $this->beef = stocked('Beef patty', 5000); // grams
    $this->beef->forceFill(['base_unit_id' => Unit::where('symbol', 'g')->value('id'), 'avg_cost' => 120])->save();
    $this->actingAs($this->dapur);
});

function waste(array $over = [])
{
    return test()->post('/stock-waste', $over + [
        'idempotency_key' => (string) Str::uuid(), 'ingredient_id' => test()->beef->id, 'qty' => 200,
        'unit_id' => Unit::where('symbol', 'g')->value('id'), 'reason' => 'Spoiled', 'note' => null,
    ]);
}

it('logs waste as a ledger movement at average cost for the user, avg cost unchanged', function () {
    waste(['note' => 'Fridge off'])->assertSessionHasNoErrors();

    $m = StockMovement::where('type', 'waste_spoiled')->sole();
    expect($m->qty_change)->toBe(-200.0)->and($m->balance_after)->toBe(4800.0)->and($m->unit_cost)->toBe(120.0)
        ->and($m->user_id)->toBe($this->dapur->id)->and($m->waste_reason)->toBe('Spoiled')->and($m->note)->toBe('Spoiled · Fridge off');
    $beef = $this->beef->fresh();
    expect($beef->stock_qty)->toBe(4800.0)->and($beef->avg_cost)->toBe(120.0);
});

it('converts the quantity to base units', function () {
    waste(['qty' => 1.5, 'unit_id' => Unit::where('symbol', 'kg')->value('id')])->assertSessionHasNoErrors();

    expect(StockMovement::where('type', 'waste_spoiled')->sole()->qty_change)->toBe(-1500.0)
        ->and($this->beef->fresh()->stock_qty)->toBe(3500.0);
    // A unit of another type is refused.
    waste(['unit_id' => Unit::where('symbol', 'ml')->value('id')])->assertSessionHasErrors('unit_id');
});

it('refuses more than is in stock, and non-positive or vanishing quantities', function () {
    waste(['qty' => 5000.001])->assertSessionHasErrors('qty');
    waste(['qty' => 0])->assertSessionHasErrors('qty');
    waste(['qty' => 0.0001])->assertSessionHasErrors('qty');
    expect(StockMovement::count())->toBe(0)->and($this->beef->fresh()->stock_qty)->toBe(5000.0);

    waste(['qty' => 5000])->assertSessionHasNoErrors(); // the exact stock is allowed
    expect($this->beef->fresh()->stock_qty)->toBe(0.0);
});

it('refuses an inactive or unknown reason and an inactive ingredient', function () {
    ParameterValue::where(['group' => 'waste_reason', 'name' => 'Expired'])->update(['is_active' => false]);
    waste(['reason' => 'Expired'])->assertSessionHasErrors('reason');
    waste(['reason' => 'Made up'])->assertSessionHasErrors('reason');
    $this->beef->forceFill(['is_active' => false])->save();
    waste()->assertSessionHasErrors('ingredient_id');
    expect(StockMovement::count())->toBe(0);
});

it('logs a double submit once', function () {
    $key = (string) Str::uuid();
    waste(['idempotency_key' => $key])->assertSessionHasNoErrors();
    waste(['idempotency_key' => $key])->assertSessionHasNoErrors();

    expect(StockMovement::where('type', 'waste_spoiled')->count())->toBe(1)->and($this->beef->fresh()->stock_qty)->toBe(4800.0);
    // The same key on another ingredient is a conflict, not a second entry.
    waste(['idempotency_key' => $key, 'ingredient_id' => stocked('Lettuce', 100)->id, 'unit_id' => Unit::where('symbol', 'pcs')->value('id')])->assertConflict();
    waste(['idempotency_key' => 'not-a-uuid'])->assertSessionHasErrors('idempotency_key');
});

it('allows Dapur and Owner, refuses Kasir and guests', function () {
    waste()->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')));
    waste()->assertForbidden();
    expect(StockMovement::count())->toBe(1);
    auth()->logout();
    waste()->assertRedirect('/login');
});

it('hands the dialog data only to users who may log waste', function () {
    $this->get('/kitchen')->assertInertia(fn (Assert $p) => $p->has('waste.ingredients', 1)->where('waste.reasons', ['Spoiled', 'Expired', 'Dropped or spilled', 'Cooking mistake'])->has('waste.units'));
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $this->get('/stock-history')->assertInertia(fn (Assert $p) => $p->has('waste.ingredients'));
    $this->get('/kitchen')->assertInertia(fn (Assert $p) => $p->has('waste.ingredients'));
    $viewer = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('stock.history'));
    $this->actingAs($viewer)->get('/stock-history')->assertInertia(fn (Assert $p) => $p->where('waste', null));
    // A kitchen-only role without stock.waste gets no dialog data.
    $cook = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('kitchen.view'));
    $this->actingAs($cook)->get('/kitchen')->assertInertia(fn (Assert $p) => $p->where('waste', null));
});

it('revokes stock.history from an existing Dapur role in the migration', function () {
    $role = Spatie\Permission\Models\Role::findByName('Dapur')->givePermissionTo('stock.history');
    (require database_path('migrations/2026_12_16_000009_revoke_stock_history_from_dapur.php'))->up();
    expect($role->fresh()->hasPermissionTo('stock.history'))->toBeFalse()->and($role->fresh()->hasPermissionTo('stock.waste'))->toBeTrue();
});

it('shows the entry in Stock History with sign, value, user and the reason as reference', function () {
    waste(['qty' => 250, 'reason' => 'Dropped or spilled'])->assertSessionHasNoErrors();
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'))); // Dapur no longer sees Stock History

    $this->get('/stock-history?type=waste&from=2020-01-01&to=2099-01-01')->assertInertia(fn (Assert $p) => $p
        ->where('movements.data.0', fn ($r) => $r['type'] === 'waste_spoiled' && $r['qty_change'] == -250 && $r['balance_after'] == 4750
            && $r['value'] == -30000 && $r['user'] === 'Budi' && $r['reference'] === 'Dropped or spilled' && $r['unit'] === 'g')
        ->where('stats.waste_spoiled.value', -30000));
});

it('counts the reason as in use, so it cannot be deleted', function () {
    waste()->assertSessionHasNoErrors();
    $id = ParameterValue::where(['group' => 'waste_reason', 'name' => 'Spoiled'])->value('id');
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->delete("/parameters/waste_reason/{$id}")->assertStatus(409);
    expect(ParameterValue::usage('waste_reason'))->toBe(['Spoiled' => 1]);
});

it('hides the stock count in the too-much message from users without stock.history', function () {
    waste(['qty' => 6000])->assertSessionHasErrors(['qty' => 'More than the stock on hand.']);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    waste(['qty' => 6000])->assertSessionHasErrors(['qty' => 'Only 5000 g in stock.']);
});
