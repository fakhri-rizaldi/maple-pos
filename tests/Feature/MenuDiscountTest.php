<?php

use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\MenuDiscount;
use App\Models\OrderLine;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->tea = stocked('Tea', 100);
    $this->icedTea = tap(dish('Iced Tea', [$this->tea->id => 1]))->update(['price' => 12000]);
});

function discountPayload(array $over = []): array
{
    return $over + ['name' => 'Happy hour', 'type' => 'percent', 'value' => 20, 'menu_item_ids' => [test()->icedTea->id], 'days' => [1, 2, 3, 4, 5], 'starts_at' => '14:00', 'ends_at' => '17:00', 'starts_on' => null, 'ends_on' => null, 'is_active' => true];
}

it('adds, changes and lists a discount', function () {
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload())->assertSessionHasNoErrors();
    $d = MenuDiscount::with('items')->sole();
    expect($d->type)->toBe('percent')->and($d->value)->toBe(20)->and($d->days)->toBe([1, 2, 3, 4, 5])->and($d->items->pluck('id')->all())->toBe([$this->icedTea->id]);
    expect(AuditLog::where('action', 'menu_discount.saved')->count())->toBe(1);

    $this->put("/menu-discounts/{$d->id}", discountPayload(['type' => 'amount', 'value' => 5000, 'starts_at' => null, 'ends_at' => null]))->assertSessionHasNoErrors();
    expect($d->fresh()->only('type', 'value', 'starts_at'))->toBe(['type' => 'amount', 'value' => 5000, 'starts_at' => null]);

    $this->get('/promotions')->assertInertia(fn ($p) => $p->has('discounts', 1)->where('discounts.0.item_names', ['Iced Tea'])->where('discounts.0.value', 5000));
});

it('refuses a percent above 100 and a zero value', function () {
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload(['value' => 150]))->assertSessionHasErrors(['value' => 'A discount cannot be more than 100%']);
    $this->post('/menu-discounts', discountPayload(['value' => 0]))->assertSessionHasErrors('value');
    $this->post('/menu-discounts', discountPayload(['value' => 12.5]))->assertSessionHasErrors('value');
    $this->post('/menu-discounts', discountPayload(['type' => 'amount', 'value' => 150]))->assertSessionHasNoErrors();
    expect(MenuDiscount::count())->toBe(1);
});

it('needs at least one live menu item and never a bundle', function () {
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload(['menu_item_ids' => []]))->assertSessionHasErrors(['menu_item_ids' => 'Pick at least one item']);
    $bundle = Bundle::create(['name' => 'Combo', 'price' => 50000, 'days' => [1]]);
    $this->post('/menu-discounts', discountPayload(['menu_item_ids' => [$bundle->id + 1000]]))->assertSessionHasErrors('menu_item_ids.0');
    $this->icedTea->update(['archived_at' => now()]);
    $this->post('/menu-discounts', discountPayload())->assertSessionHasErrors('menu_item_ids.0');
});

it('is for the menu permission only', function (string $role) {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
    $this->post('/menu-discounts', discountPayload())->assertForbidden();
    expect(MenuDiscount::count())->toBe(0);
})->with(['Kasir', 'Dapur']);

it('deletes a promo that was never ordered', function () {
    $d = MenuDiscount::create(['name' => 'P', 'type' => 'percent', 'value' => 10, 'days' => [1]]);
    $this->actingAs($this->owner)->delete("/menu-discounts/{$d->id}")->assertSessionHasNoErrors();
    expect(MenuDiscount::count())->toBe(0)->and(AuditLog::where('action', 'menu_discount.deleted')->count())->toBe(1);
});

it('switches off a promo that is on an order line instead of deleting it', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->actingAs($kasir);
    openShift($kasir);
    $d = MenuDiscount::create(['name' => 'P', 'type' => 'percent', 'value' => 10, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $d->items()->attach($this->icedTea->id);
    $table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $this->icedTea->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());
    expect(OrderLine::where('menu_discount_id', $d->id)->exists())->toBeTrue();

    $this->actingAs($this->owner)->delete("/menu-discounts/{$d->id}")->assertSessionHasNoErrors();
    expect($d->fresh()->is_active)->toBeFalse();
});
