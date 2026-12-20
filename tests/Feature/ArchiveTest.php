<?php

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    alwaysOpen();
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->bun = stocked('Bun', 20);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
});

function orderOf(MenuItem $item, $by = null)
{
    return OrderService::place([
        'type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Dimas',
        'lines' => [['menu_item_id' => $item->id, 'qty' => 1, 'choice_ids' => []]],
    ], $by ?? test()->kasir, (string) Str::uuid());
}

function menuRows(): array
{
    return collect(test()->actingAs(test()->owner)->get('/menu')->inertiaProps('items'))->keyBy('id')->all();
}

it('hard-deletes a never-ordered menu item with its photo', function () {
    Storage::fake('public');
    $item = dish('Soup', []);
    $item->forceFill(['photo_path' => UploadedFile::fake()->image('a.jpg')->store('menu', 'public')])->save();
    $path = $item->photo_path;

    expect(menuRows()[$item->id]['referenced'])->toBeFalse();
    $this->actingAs($this->owner)->delete("/menu/{$item->id}")->assertRedirect();

    expect(MenuItem::find($item->id))->toBeNull();
    Storage::disk('public')->assertMissing($path);
});

it('archives an ordered menu item, keeps its photo, hides it, and restores it', function () {
    Storage::fake('public');
    $this->burger->forceFill(['photo_path' => UploadedFile::fake()->image('a.jpg')->store('menu', 'public')])->save();
    orderOf($this->burger);

    expect(menuRows()[$this->burger->id]['referenced'])->toBeTrue();
    $this->actingAs($this->owner)->delete("/menu/{$this->burger->id}")->assertRedirect();

    expect($this->burger->fresh()->archived_at)->not->toBeNull()->and(menuRows()[$this->burger->id]['archived'])->toBeTrue();
    Storage::disk('public')->assertExists($this->burger->photo_path);

    $this->actingAs($this->owner)->post("/menu/{$this->burger->id}/restore")->assertRedirect();
    expect($this->burger->fresh()->archived_at)->toBeNull();
});

it('hides an archived menu item from the POS and the QR menu and refuses new orders for it', function () {
    $open = orderOf($this->burger);
    $this->burger->update(['archived_at' => now()]);
    $this->table->refresh();

    $ids = fn ($props) => collect($props)->flatMap(fn ($c) => $c['items'])->pluck('id');
    expect($ids($this->actingAs($this->kasir)->get('/pos')->inertiaProps('categories')))->not->toContain($this->burger->id)
        ->and($ids($this->get("/t/{$this->table->qr_token}")->inertiaProps('categories')))->not->toContain($this->burger->id);

    $line = ['lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]], 'idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi'];
    $this->postJson("/t/{$this->table->qr_token}/orders", $line)->assertUnprocessable()->assertJsonValidationErrors('item');
    expect(fn () => orderOf($this->burger))->toThrow(Illuminate\Validation\ValidationException::class);

    // The bill that was already open is still payable.
    $this->actingAs($this->kasir)->postJson("/bills/{$open->bill_id}/payments", [
        'idempotency_key' => (string) Str::uuid(), 'line_ids' => $open->lines->modelKeys(), 'line_discounts' => [], 'bill_discount' => null, 'received' => 100000,
    ])->assertRedirect();
    expect($open->bill->fresh()->status)->toBe('paid');

    // History still names the archived item.
    expect(json_encode($this->actingAs($this->owner)->get('/orders')->inertiaProps()))->toContain('Cheese Burger');
    expect(json_encode($this->actingAs($this->owner)->get('/reports/sales')->inertiaProps()))->toContain('Cheese Burger');
});

it('deletes an unused ingredient', function () {
    $i = stocked('Salt', 0);
    expect(collect($this->actingAs($this->owner)->get('/ingredients')->inertiaProps('ingredients'))->firstWhere('id', $i->id)['referenced'])->toBeFalse();
    $this->actingAs($this->owner)->delete("/ingredients/{$i->id}")->assertRedirect();
    expect(Ingredient::find($i->id))->toBeNull();
});

it('archives an ingredient referenced by an archived item recipe', function () {
    $i = stocked('Thing', 5);
    // Used by an archived item's recipe only, so it is not blocked.
    dish('Dish', [$i->id => 1])->forceFill(['archived_at' => now()])->save();
    $this->actingAs($this->owner)->delete("/ingredients/{$i->id}")->assertRedirect();
    $i->refresh();
    expect($i->archived_at)->not->toBeNull()->and($i->is_active)->toBeFalse();

    // Hidden from the pickers, kept in Stock History's filter.
    $ids = fn (string $url, string $prop) => collect($this->get($url)->inertiaProps($prop))->pluck('id');
    expect($ids('/menu', 'ingredients'))->not->toContain($i->id)
        ->and($ids('/stock-history', 'ingredients'))->toContain($i->id);

    $this->post("/ingredients/{$i->id}/restore")->assertRedirect();
    expect($i->fresh())->archived_at->toBeNull()->is_active->toBeTrue();
});

it('archives an ingredient referenced by option recipes, stock movements, opname lines or receipt lines', function (string $kind) {
    $i = stocked('Thing', 0);
    $pu = $i->purchaseUnits()->create(['name' => 'pcs', 'contains_qty' => 1]);
    $now = now();
    match ($kind) {
        'option' => tap(dish('Dish', []), fn ($d) => $d->forceFill(['archived_at' => now()])->save())->optionGroups()->create(['name' => 'G', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
            ->choices()->create(['name' => 'C', 'price_delta' => 0, 'sort' => 0, 'is_active' => true])
            ->recipeLines()->create(['ingredient_id' => $i->id, 'base_qty' => 1]),
        'movement' => DB::table('stock_movements')->insert(['ingredient_id' => $i->id, 'type' => 'adjustment', 'qty_change' => 1, 'balance_after' => 1, 'unit_cost' => 0]),
        'opname' => DB::table('opname_lines')->insert(['opname_id' => DB::table('opnames')->insertGetId(['number' => 'OP-1', 'title' => 't', 'scope' => 'Chosen', 'user_id' => $this->owner->id, 'created_at' => $now, 'updated_at' => $now]), 'ingredient_id' => $i->id, 'snapshot_qty' => 0]),
        'receipt' => DB::table('goods_receipt_lines')->insert(['goods_receipt_id' => DB::table('goods_receipts')->insertGetId(['number' => 'GR-1', 'received_on' => $now->toDateString(), 'user_id' => $this->owner->id, 'created_at' => $now, 'updated_at' => $now]), 'ingredient_id' => $i->id, 'purchase_unit_id' => $pu->id, 'qty' => 1, 'price' => 0, 'line_total' => 0, 'base_qty' => 1]),
    };

    $this->actingAs($this->owner)->delete("/ingredients/{$i->id}")->assertRedirect();
    expect($i->fresh()->archived_at)->not->toBeNull();
})->with(['option', 'movement', 'opname', 'receipt']);

it('denies archive, delete and restore without the master permission', function () {
    $i = stocked('Thing', 0);
    $this->actingAs($this->kasir)->delete("/menu/{$this->burger->id}")->assertForbidden();
    $this->actingAs($this->kasir)->post("/menu/{$this->burger->id}/restore")->assertForbidden();
    $this->actingAs($this->kasir)->delete("/ingredients/{$i->id}")->assertForbidden();
    $this->actingAs($this->kasir)->post("/ingredients/{$i->id}/restore")->assertForbidden();
});

it('falls back to archiving a menu item when a reference appears between the check and the delete', function () {
    $item = dish('Late', []);
    // Fires inside destroy's transaction after isReferenced() said no: the FK restrict then rejects the delete.
    MenuItem::deleting(fn (MenuItem $m) => orderOf($m));

    $this->actingAs($this->owner)->delete("/menu/{$item->id}")->assertRedirect();
    expect($item->fresh()->archived_at)->not->toBeNull();
});

it('falls back to archiving an ingredient when a reference appears between the check and the delete', function () {
    $i = stocked('Late', 0);
    Ingredient::deleting(fn (Ingredient $x) => DB::table('stock_movements')->insert(['ingredient_id' => $x->id, 'type' => 'adjustment', 'qty_change' => 1, 'balance_after' => 1, 'unit_cost' => 0]));

    $this->actingAs($this->owner)->delete("/ingredients/{$i->id}")->assertRedirect();
    expect($i->fresh())->archived_at->not->toBeNull()->is_active->toBeFalse();
});

it('refuses to delete or archive an ingredient used in a live menu item recipe, naming the items', function () {
    $i = stocked('Cheese', 5);
    foreach (['A', 'B', 'C', 'D'] as $n) {
        dish("Dish $n", [$i->id => 1]);
    }
    $opt = dish('Dish Opt', [])->optionGroups()->create(['name' => 'G', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'C', 'price_delta' => 0, 'sort' => 0, 'is_active' => true]);
    $opt->recipeLines()->create(['ingredient_id' => $i->id, 'base_qty' => 1]);

    $r = $this->actingAs($this->owner)->deleteJson("/ingredients/{$i->id}")->assertUnprocessable();
    expect($r->json('errors.ingredient.0'))->toStartWith('Used in recipes: ')->toContain('Remove it from those recipes first.');
    expect(substr_count($r->json('errors.ingredient.0'), 'Dish'))->toBe(3);
    expect($i->fresh()->archived_at)->toBeNull();

    $row = collect($this->get('/ingredients')->inertiaProps('ingredients'))->firstWhere('id', $i->id);
    expect($row['used_in'])->toHaveCount(3);

    // Archived menu items no longer block it.
    MenuItem::query()->update(['archived_at' => now()]);
    $this->deleteJson("/ingredients/{$i->id}")->assertRedirect();
    expect($i->fresh()->archived_at)->not->toBeNull();
});

it('refuses updates to archived rows and archived ingredients in recipes', function () {
    $i = stocked('Old', 0);
    DB::table('stock_movements')->insert(['ingredient_id' => $i->id, 'type' => 'adjustment', 'qty_change' => 1, 'balance_after' => 1, 'unit_cost' => 0]);
    $this->actingAs($this->owner)->delete("/ingredients/{$i->id}");
    $this->putJson("/ingredients/{$i->id}", ['name' => 'X'])->assertUnprocessable()->assertJsonPath('errors.archived.0', 'Restore it first.');

    orderOf($this->burger);
    $this->delete("/menu/{$this->burger->id}");
    $this->putJson("/menu/{$this->burger->id}", ['name' => 'X'])->assertUnprocessable()->assertJsonPath('errors.archived.0', 'Restore it first.');

    $fresh = dish('Fresh', []);
    $this->putJson("/menu/{$fresh->id}", [
        'menu_category_id' => $fresh->menu_category_id, 'name' => 'Fresh', 'price' => 1000, 'is_available' => true, 'show_in_qr' => true, 'allow_notes' => false,
        'recipe' => [['ingredient_id' => $i->id, 'qty' => 1, 'unit_id' => $i->base_unit_id]],
    ])->assertJsonValidationErrors('recipe.0.ingredient_id');
});

it('refuses to restore a menu item whose recipe uses an ingredient made shared meanwhile', function () {
    $oil = stocked('Oil', 5);
    $item = dish('Fries', [$oil->id => 1]);
    $item->forceFill(['archived_at' => now()])->save();
    $oil->forceFill(['shared_batch_qty' => 10])->save();

    $this->actingAs($this->owner)->postJson("/menu/{$item->id}/restore")->assertUnprocessable()
        ->assertJsonPath('errors.shared.0', 'Shared ingredients are costed by cycle, not in recipes.');
    expect($item->fresh()->archived_at)->not->toBeNull();
});

it('refuses to restore a menu item while an ingredient in its recipe or options is archived', function () {
    $a = stocked('Cheese', 5);
    $b = stocked('Sauce', 5);
    $item = dish('Dish', [$a->id => 1]);
    $item->optionGroups()->create(['name' => 'G', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'C', 'price_delta' => 0, 'sort' => 0, 'is_active' => true])
        ->recipeLines()->create(['ingredient_id' => $b->id, 'base_qty' => 1]);
    $item->forceFill(['archived_at' => now()])->save();
    foreach ([$a, $b] as $i) {
        $i->forceFill(['archived_at' => now(), 'is_active' => false])->save();
    }

    $this->actingAs($this->owner)->postJson("/menu/{$item->id}/restore")->assertUnprocessable()
        ->assertJsonPath('errors.archived.0', 'Restore these ingredients first: Cheese, Sauce.');
    expect($item->fresh()->archived_at)->not->toBeNull();

    $a->forceFill(['archived_at' => null])->save();
    $b->forceFill(['archived_at' => null])->save();
    $this->postJson("/menu/{$item->id}/restore")->assertRedirect();
    expect($item->fresh()->archived_at)->toBeNull();
});
