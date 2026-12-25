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

/** Places one POS dine-in order of $item and returns its line. */
function promoLine(App\Models\MenuItem $item): OrderLine
{
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    App\Services\ShiftService::current() ?? openShift($kasir);
    $table = Table::create(['name' => 'T'.Str::random(4), 'area' => 'Main hall', 'seats' => 4]);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $item->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());

    return $order->lines()->sole();
}

/** The promos the QR menu shows on $item. */
function qrPromos(App\Models\MenuItem $item): array
{
    alwaysOpen();
    $table = Table::create(['name' => 'Q'.Str::random(4), 'area' => 'Main hall', 'seats' => 4]);
    $props = test()->get("/t/{$table->qr_token}")->assertOk()->viewData('page')['props'];

    return collect($props['categories'])->flatMap(fn ($c) => $c['items'])->firstWhere('id', $item->id)['promos'];
}

it('applies a category discount to items added later', function () {
    $drinks = App\Models\MenuCategory::where('name', 'Drinks')->value('id');
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload(['name' => 'Drinks 10%', 'value' => 10, 'scope' => 'categories', 'category_ids' => [$drinks], 'menu_item_ids' => [], 'days' => [1, 2, 3, 4, 5, 6, 7], 'starts_at' => null, 'ends_at' => null]))->assertSessionHasNoErrors();
    $d = MenuDiscount::sole();
    expect($d->scope)->toBe('categories')->and($d->categories()->pluck('menu_categories.id')->all())->toBe([$drinks]);

    $lemonade = tap(dish('Lemonade', [$this->tea->id => 1]))->update(['menu_category_id' => $drinks, 'price' => 10000]);
    $line = promoLine($lemonade->fresh());
    expect($line->menu_discount_id)->toBe($d->id)->and($line->discount_amount)->toBe(1000);
    // A Food item is outside the scope.
    expect(promoLine($this->icedTea)->menu_discount_id)->toBeNull();

    expect(qrPromos($lemonade))->toBe([['id' => $d->id, 'name' => 'Drinks 10%', 'type' => 'percent', 'value' => 10]])
        ->and(qrPromos($this->icedTea))->toBe([]);
    $this->actingAs($this->owner)->get('/promotions')->assertInertia(fn ($p) => $p->where('discounts.0.scope', 'categories')->where('discounts.0.category_ids', [$drinks]));
});

it('applies an all-items discount', function () {
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload(['scope' => 'all', 'menu_item_ids' => [], 'type' => 'amount', 'value' => 2000, 'days' => [1, 2, 3, 4, 5, 6, 7], 'starts_at' => null, 'ends_at' => null]))->assertSessionHasNoErrors();
    $d = MenuDiscount::sole();
    $later = tap(dish('Fries', [$this->tea->id => 1]))->update(['price' => 15000]);

    expect(promoLine($this->icedTea)->only('menu_discount_id', 'discount_amount'))->toBe(['menu_discount_id' => $d->id, 'discount_amount' => 2000])
        ->and(promoLine($later->fresh())->menu_discount_id)->toBe($d->id)
        ->and(qrPromos($later))->toHaveCount(1);
});

it('needs categories for a category discount and items for an item discount', function () {
    $this->actingAs($this->owner);
    $this->postJson('/menu-discounts', discountPayload(['scope' => 'categories', 'menu_item_ids' => []]))->assertStatus(422)->assertJsonValidationErrors(['category_ids' => 'Pick at least one category']);
    $this->postJson('/menu-discounts', discountPayload(['scope' => 'items', 'menu_item_ids' => []]))->assertStatus(422)->assertJsonValidationErrors('menu_item_ids');
    $this->postJson('/menu-discounts', discountPayload(['scope' => 'everything']))->assertStatus(422)->assertJsonValidationErrors('scope');
    expect(MenuDiscount::count())->toBe(0);
});

it('keeps a scope change from leaving old links behind', function () {
    $this->actingAs($this->owner)->post('/menu-discounts', discountPayload())->assertSessionHasNoErrors();
    $d = MenuDiscount::sole();
    expect($d->scope)->toBe('items');
    $this->put("/menu-discounts/{$d->id}", discountPayload(['scope' => 'all']))->assertSessionHasNoErrors();
    expect($d->fresh()->scope)->toBe('all')->and($d->items()->count())->toBe(0);
});
