<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ParameterValue;
use App\Models\Supplier;
use App\Models\Table;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

const VALUE_GROUPS = ['packaging', 'ingredient_category', 'waste_reason', 'opname_reason', 'table_area', 'void_reason', 'reject_reason', 'payment_term'];

it('adds, renames, deactivates and deletes a value in every list', function (string $group) {
    $this->post("/parameters/$group", ['name' => 'Alpha', 'is_active' => true])->assertRedirect();
    $v = ParameterValue::where(['group' => $group, 'name' => 'Alpha'])->firstOrFail();

    $this->put("/parameters/$group/{$v->id}", ['name' => 'Beta', 'is_active' => false])->assertRedirect();
    expect($v->fresh())->name->toBe('Beta')->is_active->toBeFalse();
    $this->get("/parameters?group=$group")->assertOk()->assertInertia(fn (Assert $p) => $p->where('group', $group)->where('rows', fn ($rows) => collect($rows)->contains('name', 'Beta')));

    $this->post("/parameters/$group", ['name' => 'Beta', 'is_active' => true])->assertSessionHasErrors('name');
    $this->delete("/parameters/$group/{$v->id}")->assertRedirect();
    expect(ParameterValue::find($v->id))->toBeNull();
})->with(VALUE_GROUPS);

it('manages units: add, edit, deactivate, delete; base units are locked', function () {
    $this->post('/parameters/units', ['name' => 'Ounce', 'symbol' => 'oz', 'type' => 'weight', 'factor' => 28.35, 'is_active' => true])->assertRedirect();
    $oz = Unit::firstWhere('symbol', 'oz');
    expect($oz)->is_base->toBeFalse()->factor->toBe(28.35);
    $this->post('/parameters/units', ['name' => 'Dup', 'symbol' => 'oz', 'type' => 'weight', 'factor' => 1, 'is_active' => true])->assertSessionHasErrors('symbol');
    $this->post('/parameters/units', ['name' => 'Zero', 'symbol' => 'zz', 'type' => 'weight', 'factor' => 0, 'is_active' => true])->assertSessionHasErrors('factor');

    $this->put("/parameters/units/{$oz->id}", ['name' => 'Ounce', 'symbol' => 'oz', 'type' => 'weight', 'factor' => 28, 'is_active' => false])->assertRedirect();
    expect($oz->fresh())->factor->toBe(28.0)->is_active->toBeFalse();
    $this->delete("/parameters/units/{$oz->id}")->assertRedirect();

    $g = Unit::firstWhere('symbol', 'g');
    $this->putJson("/parameters/units/{$g->id}", ['name' => 'Gram', 'symbol' => 'g', 'type' => 'weight', 'factor' => 1, 'is_active' => false])->assertStatus(409);
    $this->deleteJson("/parameters/units/{$g->id}")->assertStatus(409);
    expect($g->fresh()->is_active)->toBeTrue();
});

it('refuses to delete a unit in use or change its type, but lets it be deactivated', function () {
    $kg = Unit::firstWhere('symbol', 'kg');
    $item = MenuItem::create(['menu_category_id' => MenuCategory::first()->id, 'name' => 'X', 'price' => 1000]);
    $item->recipeLines()->create(['ingredient_id' => stocked('Flour', 1)->id, 'qty' => 1, 'unit_id' => $kg->id, 'base_qty' => 1000]);

    $this->deleteJson("/parameters/units/{$kg->id}")->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'in use'));
    $this->putJson("/parameters/units/{$kg->id}", ['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'volume', 'factor' => 1000, 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors('type');
    $this->putJson("/parameters/units/{$kg->id}", ['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'weight', 'factor' => 1001, 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors('factor');
    $this->put("/parameters/units/{$kg->id}", ['name' => 'Kilogram', 'symbol' => 'kg', 'type' => 'weight', 'factor' => 1000, 'is_active' => false])->assertRedirect();
    expect($kg->fresh()->is_active)->toBeFalse();
    $this->get('/parameters')->assertInertia(fn (Assert $p) => $p->where('rows', fn ($r) => collect($r)->firstWhere('symbol', 'kg')['used'] === 1));
});

it('manages menu categories and blocks deleting one with items', function () {
    $this->post('/parameters/menu_categories', ['name' => 'Seasonal', 'is_active' => true])->assertRedirect();
    $seasonal = MenuCategory::firstWhere('name', 'Seasonal');
    $this->put("/parameters/menu_categories/{$seasonal->id}", ['name' => 'Seasonal specials', 'sort' => 9, 'is_active' => false])->assertRedirect();
    expect($seasonal->fresh())->name->toBe('Seasonal specials')->sort->toBe(9)->is_active->toBeFalse();
    $this->delete("/parameters/menu_categories/{$seasonal->id}")->assertRedirect();

    $food = MenuCategory::firstWhere('name', 'Food');
    MenuItem::create(['menu_category_id' => $food->id, 'name' => 'Burger', 'price' => 1000]);
    $this->deleteJson("/parameters/menu_categories/{$food->id}")->assertStatus(409);
    $this->put("/parameters/menu_categories/{$food->id}", ['name' => 'Food', 'sort' => 1, 'is_active' => false])->assertRedirect();
    expect($food->fresh()->is_active)->toBeFalse();
});

it('blocks deleting a value that records use, and renaming it, but allows deactivating', function (string $group, Closure $use, string $name) {
    $use();
    ParameterValue::ensure($group, $name);
    $v = ParameterValue::where(['group' => $group, 'name' => $name])->firstOrFail();

    $this->deleteJson("/parameters/$group/{$v->id}")->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Deactivate'));
    $this->putJson("/parameters/$group/{$v->id}", ['name' => 'Renamed', 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->put("/parameters/$group/{$v->id}", ['name' => $name, 'is_active' => false])->assertRedirect();
    expect($v->fresh()->is_active)->toBeFalse();
    $this->get("/parameters?group=$group")->assertInertia(fn (Assert $p) => $p->where('rows', fn ($r) => collect($r)->firstWhere('name', $name)['used'] === 1));
})->with([
    'ingredient category' => ['ingredient_category', fn () => Ingredient::create(['name' => 'Milk', 'category' => 'Dairy', 'base_unit_id' => Unit::firstWhere('symbol', 'ml')->id]), 'Dairy'],
    'table area' => ['table_area', fn () => Table::create(['name' => 'T1', 'area' => 'Patio', 'seats' => 2]), 'Patio'],
    'payment term' => ['payment_term', fn () => Supplier::create(['name' => 'S', 'payment_terms' => 'Net 45', 'lead_time_days' => 1, 'delivery_days' => []]), 'Net 45'],
    'reject reason' => ['reject_reason', fn () => DB::table('orders')->insert(['bill_id' => DB::table('bills')->insertGetId(['number' => 'B1', 'type' => 'dine_in', 'guest_name' => 'G', 'business_date' => today(), 'opened_at' => now(), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]), 'number' => '#1', 'source' => 'qr', 'status' => 'rejected', 'reject_reason' => 'Item sold out', 'created_at' => now(), 'updated_at' => now()]), 'Item sold out'],
]);

it('seeds Parameters from the values already on ingredients, tables and suppliers, losing none', function () {
    Ingredient::create(['name' => 'Milk', 'category' => 'Dairy', 'base_unit_id' => Unit::firstWhere('symbol', 'ml')->id]);
    Ingredient::create(['name' => 'Salt', 'category' => ' ', 'base_unit_id' => Unit::firstWhere('symbol', 'g')->id]);
    Ingredient::create(['name' => 'Rice', 'category' => null, 'base_unit_id' => Unit::firstWhere('symbol', 'g')->id]);
    Table::create(['name' => 'T1', 'area' => 'Patio', 'seats' => 2]);
    Table::create(['name' => 'T2', 'area' => 'Patio', 'seats' => 2]);
    Supplier::create(['name' => 'S', 'payment_terms' => 'Net 45', 'lead_time_days' => 1, 'delivery_days' => []]);
    ParameterValue::query()->delete();

    (require database_path('migrations/2026_12_16_000002_seed_parameter_values.php'))->up();
    (require database_path('migrations/2026_12_16_000002_seed_parameter_values.php'))->up(); // idempotent

    expect(ParameterValue::options('ingredient_category'))->toBe(['Dairy'])
        ->and(ParameterValue::options('table_area'))->toBe(['Patio'])
        ->and(ParameterValue::options('payment_term'))->toContain('Net 45', 'Cash')
        ->and(ParameterValue::where('group', 'packaging')->count())->toBe(8)
        ->and(ParameterValue::where('group', 'reject_reason')->pluck('name')->all())->toContain('Other')
        ->and(ParameterValue::where(['group' => 'table_area', 'name' => 'Patio'])->count())->toBe(1);
});

it('offers only active values to new records but keeps a record with a deactivated value readable', function () {
    ParameterValue::ensure('ingredient_category', 'Dairy');
    ParameterValue::ensure('table_area', 'Patio');
    ParameterValue::ensure('payment_term', 'Net 45');
    $milk = Ingredient::create(['name' => 'Milk', 'category' => 'Dairy', 'base_unit_id' => Unit::firstWhere('symbol', 'ml')->id]);
    $table = Table::create(['name' => 'T1', 'area' => 'Patio', 'seats' => 2]);
    $supplier = Supplier::create(['name' => 'S', 'payment_terms' => 'Net 45', 'lead_time_days' => 1, 'delivery_days' => []]);
    ParameterValue::whereIn('name', ['Dairy', 'Patio', 'Net 45'])->update(['is_active' => false]);

    $this->get('/ingredients')->assertInertia(fn (Assert $p) => $p->where('category_options', [])->where('ingredients.0.category', 'Dairy'));
    $this->get('/tables')->assertInertia(fn (Assert $p) => $p->where('area_options', [])->where('tables.0.area', 'Patio'));
    $this->get('/suppliers')->assertInertia(fn (Assert $p) => $p->where('term_options', fn ($o) => ! collect($o)->contains('Net 45'))->where('suppliers.0.payment_terms', 'Net 45'));

    // Saving the record with the value it already has still works; picking the deactivated value elsewhere does not.
    $this->put("/tables/{$table->id}", ['name' => 'T1', 'area' => 'Patio', 'seats' => 3])->assertRedirect();
    $this->put("/suppliers/{$supplier->id}", ['name' => 'S', 'payment_terms' => 'Net 45', 'lead_time_days' => 1, 'delivery_days' => [], 'is_active' => true])->assertRedirect();
    $this->post('/tables', ['name' => 'T2', 'area' => 'Patio', 'seats' => 2])->assertSessionHasErrors('area');
    $this->post('/tables', ['name' => 'T2', 'area' => 'Nowhere', 'seats' => 2])->assertSessionHasErrors('area');
    $this->post('/suppliers', ['name' => 'S2', 'payment_terms' => 'Net 45', 'lead_time_days' => 1, 'delivery_days' => [], 'is_active' => true])->assertSessionHasErrors('payment_terms');
    $this->put("/ingredients/{$milk->id}", ['name' => 'Milk', 'category' => 'Dairy', 'base_unit_id' => $milk->base_unit_id, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'purchase_units' => []])->assertSessionDoesntHaveErrors('category');
    $this->post('/ingredients', ['name' => 'Cream', 'category' => 'Dairy', 'base_unit_id' => $milk->base_unit_id, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'purchase_units' => []])->assertSessionHasErrors('category');
});

it('feeds the POS reject reasons from Parameters', function () {
    ParameterValue::where(['group' => 'reject_reason', 'name' => 'Duplicate order'])->update(['is_active' => false]);

    $this->get('/pos')->assertInertia(fn (Assert $p) => $p->where('reject_reasons', ['Item sold out', 'Table is wrong', 'Other']));
});

it('answers 404 for an unknown group', function () {
    $this->get('/parameters?group=nope')->assertNotFound();
    $this->post('/parameters/nope', ['name' => 'x', 'is_active' => true])->assertNotFound();
});

it('is closed to roles without master.parameters', function (string $role) {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
    $v = ParameterValue::first();

    $this->get('/parameters')->assertForbidden();
    $this->post('/parameters/packaging', ['name' => 'X', 'is_active' => true])->assertForbidden();
    $this->put("/parameters/packaging/{$v->id}", ['name' => 'X', 'is_active' => true])->assertForbidden();
    $this->delete("/parameters/packaging/{$v->id}")->assertForbidden();
})->with(['Kasir', 'Dapur']);

it('loads the page in a bounded number of queries', function () {
    $this->get('/parameters'); // warms permission caches
    DB::enableQueryLog();
    $this->get('/parameters?group=ingredient_category')->assertOk();

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(15);
});

it('uploads, replaces and removes a menu category photo, deleting the old file', function () {
    Storage::fake('public');
    $this->post('/parameters/menu_categories', ['name' => 'Pasta', 'is_active' => true, 'photo' => UploadedFile::fake()->image('a.jpg')])->assertRedirect();
    $cat = MenuCategory::firstWhere('name', 'Pasta');
    Storage::disk('public')->assertExists($first = $cat->photo_path);

    $this->put("/parameters/menu_categories/{$cat->id}", ['name' => 'Pasta', 'is_active' => true, 'photo' => UploadedFile::fake()->image('b.png')])->assertRedirect();
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second = $cat->fresh()->photo_path);
    $this->get('/parameters?group=menu_categories')->assertInertia(fn (Assert $p) => $p->where('rows', fn ($rows) => collect($rows)->firstWhere('name', 'Pasta')['photo_url'] === Storage::disk('public')->url($second)));

    $this->put("/parameters/menu_categories/{$cat->id}", ['name' => 'Pasta', 'is_active' => true])->assertRedirect(); // no photo field: untouched
    expect($cat->fresh()->photo_path)->toBe($second);

    $this->put("/parameters/menu_categories/{$cat->id}", ['name' => 'Pasta', 'is_active' => true, 'remove_photo' => true])->assertRedirect();
    expect($cat->fresh()->photo_path)->toBeNull();
    Storage::disk('public')->assertMissing($second);

    $this->put("/parameters/menu_categories/{$cat->id}", ['name' => 'Pasta', 'is_active' => true, 'photo' => UploadedFile::fake()->image('c.webp')])->assertRedirect();
    $kept = $cat->fresh()->photo_path;
    $this->delete("/parameters/menu_categories/{$cat->id}")->assertRedirect();
    Storage::disk('public')->assertMissing($kept);
});

it('rejects a category photo that is not an image or is over 2 MB, keeping the old one', function () {
    Storage::fake('public');
    $cat = MenuCategory::first()->forceFill(['photo_path' => 'categories/old.jpg']);
    $cat->save();
    Storage::disk('public')->put('categories/old.jpg', 'x');

    $row = ['name' => $cat->name, 'is_active' => true];
    $this->put("/parameters/menu_categories/{$cat->id}", $row + ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photo');
    $this->put("/parameters/menu_categories/{$cat->id}", $row + ['photo' => UploadedFile::fake()->image('big.jpg')->size(3000)])->assertSessionHasErrors('photo');
    expect($cat->fresh()->photo_path)->toBe('categories/old.jpg');
    Storage::disk('public')->assertExists('categories/old.jpg');
});

it('keeps category photo changes behind master.parameters', function (string $role) {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
    $cat = MenuCategory::first();
    $this->put("/parameters/menu_categories/{$cat->id}", ['name' => 'X', 'is_active' => true, 'photo' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();
})->with(['Kasir', 'Dapur']);

it('trims legacy values with stray spaces when seeding from data', function () {
    $i = Ingredient::create(['name' => 'Tea', 'base_unit_id' => Unit::where('symbol', 'g')->value('id'), 'category' => 'Dry goods ']);
    DB::table('ingredients')->where('id', $i->id)->update(['category' => 'Dry goods ']);
    ParameterValue::seedFromData();

    expect($i->fresh()->category)->toBe('Dry goods')->and(ParameterValue::where(['group' => 'ingredient_category', 'name' => 'Dry goods'])->count())->toBe(1)
        ->and(ParameterValue::where('name', 'like', 'Dry goods %')->count())->toBe(0);
});
