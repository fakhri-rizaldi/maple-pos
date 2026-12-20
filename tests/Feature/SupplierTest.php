<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\PurchaseUnit;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

it('creates, updates and deactivates a supplier', function () {
    $this->post('/suppliers', ['name' => 'Pasar Induk', 'contact_name' => 'Darto', 'phone' => '0812', 'payment_terms' => 'Cash', 'lead_time_days' => 1, 'delivery_days' => ['mon', 'thu'], 'note' => 'Bring crates', 'is_active' => true])->assertRedirect();
    $s = Supplier::firstOrFail();
    expect($s->delivery_days)->toBe(['mon', 'thu']);
    $this->get('/suppliers')->assertOk();

    $this->put("/suppliers/{$s->id}", ['name' => 'Pasar Induk 2', 'lead_time_days' => 3, 'delivery_days' => [], 'is_active' => true])->assertRedirect();
    expect($s->fresh())->name->toBe('Pasar Induk 2')->lead_time_days->toBe(3);

    $this->delete("/suppliers/{$s->id}")->assertRedirect();
    expect($s->fresh()->is_active)->toBeFalse();
});

it('validates the supplier', function () {
    $this->post('/suppliers', ['name' => '', 'lead_time_days' => -1, 'delivery_days' => ['xyz']])
        ->assertSessionHasErrors(['name', 'lead_time_days', 'delivery_days.0']);
});

it('blocks supplier pages without master.suppliers', function () {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')))->get('/suppliers')->assertForbidden();
});

it('lists each supplier\'s ingredients with the last price from its newest posted receipt, scoped to that supplier', function () {
    $this->seed(UnitSeeder::class);
    $g = Unit::where('symbol', 'g')->first();
    $other = Supplier::create(['name' => 'Other', 'lead_time_days' => 1]);
    $supplier = Supplier::create(['name' => 'Pasar', 'lead_time_days' => 1]);
    $beef = Ingredient::create(['name' => 'Beef', 'base_unit_id' => $g->id]);
    $lettuce = Ingredient::create(['name' => 'Lettuce', 'base_unit_id' => $g->id]);
    $kg = fn (Ingredient $i) => $i->purchaseUnits()->create(['name' => 'Kg', 'contains_qty' => 1000]);
    [$beefKg, $lettuceKg] = [$kg($beef), $kg($lettuce)];

    $receipt = function (Supplier $s, string $day, string $status, Ingredient $i, PurchaseUnit $u, int $price) {
        $gr = GoodsReceipt::create(['number' => 'GR-'.GoodsReceipt::count(), 'supplier_id' => $s->id, 'received_on' => $day, 'user_id' => User::first()->id]);
        $gr->forceFill(['status' => $status, 'total' => $price])->save();
        $gr->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $u->id, 'qty' => 1, 'price' => $price, 'line_total' => $price, 'base_qty' => 1000]);
    };
    $receipt($supplier, '2026-12-01', 'posted', $beef, $beefKg, 100000);
    $receipt($supplier, '2026-12-08', 'posted', $beef, $beefKg, 112000); // last price, +12%
    $receipt($supplier, '2026-12-09', 'draft', $beef, $beefKg, 999000);   // not received yet: ignored
    $receipt($supplier, '2026-12-05', 'posted', $lettuce, $lettuceKg, 16000); // a single purchase: no change
    $receipt($other, '2026-12-10', 'posted', $beef, $beefKg, 777000);     // another supplier's price never leaks in

    $rows = collect($this->get('/suppliers')->assertOk()->viewData('page')['props']['suppliers'])->keyBy('name');

    expect($rows['Pasar']['prices'])->toBe([
        ['ingredient' => 'Beef', 'price' => 112000, 'unit' => 'Kg', 'bought_on' => '2026-12-08', 'change' => 12],
        ['ingredient' => 'Lettuce', 'price' => 16000, 'unit' => 'Kg', 'bought_on' => '2026-12-05', 'change' => null],
    ]);
    expect($rows['Other']['prices'])->toHaveCount(1)->and($rows['Other']['prices'][0]['price'])->toBe(777000);
});

it('lists other-store receipts of the month apart, never as a payable', function () {
    $this->seed(UnitSeeder::class);
    $ing = Ingredient::create(['name' => 'Egg', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
    $unit = $ing->purchaseUnits()->create(['name' => 'Tray', 'contains_qty' => 30]);
    $gr = GoodsReceipt::create(['number' => 'GR-0001', 'received_on' => now()->toDateString(), 'user_id' => auth()->id(), 'store_name' => 'Toko Sinar']);
    $gr->lines()->create(['ingredient_id' => $ing->id, 'purchase_unit_id' => $unit->id, 'qty' => 1, 'price' => 50000, 'line_total' => 50000, 'base_qty' => 30]);
    $gr->forceFill(['total' => 50000, 'discount' => 0])->save();
    \App\Services\StockLedger::receive($gr->fresh());
    $gr->forceFill(['paid_at' => now(), 'paid_by' => auth()->id()])->save();

    $this->get('/suppliers')->assertInertia(fn ($p) => $p->where('other_stores', ['total' => 50000, 'receipts' => 1])->where('payment_due.total', 0)->where('month_receipts', 0));
});
