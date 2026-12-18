<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $this->g = Unit::where('symbol', 'g')->first();
    $this->kg = Unit::where('symbol', 'kg')->first();
    $this->pcs = Unit::where('symbol', 'pcs')->first();
});

function ingredient(string $name, Unit $unit, float $avgCost): Ingredient
{
    $i = Ingredient::create(['name' => $name, 'base_unit_id' => $unit->id, 'yield_pct' => 100]);

    $i->forceFill(['avg_cost' => $avgCost])->save();

    return $i;
}

/** Name => [ingredient, qty, unit] for the design's Cheese Burger recipe. */
function burgerRecipe(): array
{
    $t = test();
    $rows = [
        ['Beef patty', $t->pcs, 7500, 1, $t->pcs], ['Burger bun', $t->pcs, 2500, 1, $t->pcs], ['Cheddar slice', $t->pcs, 2000, 1, $t->pcs],
        ['Lettuce', $t->g, 20, 15, $t->g], ['Tomato', $t->g, 20, 20, $t->g], ['Pickles', $t->g, 30, 10, $t->g],
        ['Burger sauce', Unit::where('symbol', 'ml')->first(), 40, 15, Unit::where('symbol', 'ml')->first()],
    ];

    return array_map(fn ($r) => ['ingredient_id' => ingredient($r[0], $r[1], $r[2])->id, 'qty' => $r[3], 'unit_id' => $r[4]->id], $rows);
}

function itemPayload(array $over = []): array
{
    return $over + [
        'menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'name' => 'Cheese Burger', 'description' => 'Classic Taste',
        'price' => 35000, 'is_available' => true, 'show_in_qr' => true, 'allow_notes' => true, 'recipe' => [], 'option_groups' => [],
    ];
}

function group(array $over = []): array
{
    return $over + ['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'choices' => [['name' => 'Extra cheese', 'price_delta' => 5000, 'recipe' => []]]];
}

it('computes portion cost and margin from recipes', function () {
    $this->post('/menu', itemPayload(['recipe' => burgerRecipe()]))->assertRedirect()->assertSessionHasNoErrors();
    $item = MenuItem::firstOrFail();

    expect($item->portionCost())->toBe(13600);
    $this->get('/menu')->assertInertia(fn ($p) => $p->where('items.0.cost', 13600)->where('items.0.margin', 61));
});

it('adds option adjustments to ingredient needs', function () {
    $recipe = burgerRecipe();
    $cheddar = $recipe[2]['ingredient_id'];
    $this->post('/menu', itemPayload(['recipe' => $recipe, 'option_groups' => [group([
        'choices' => [
            ['name' => 'Extra cheese', 'price_delta' => 5000, 'recipe' => [['ingredient_id' => $cheddar, 'qty' => 1, 'unit_id' => $this->pcs->id]]],
            ['name' => 'No cheese', 'price_delta' => 0, 'recipe' => [['ingredient_id' => $cheddar, 'qty' => -2, 'unit_id' => $this->pcs->id]]],
        ],
    ])]]))->assertSessionHasNoErrors();
    $item = MenuItem::firstOrFail();
    [$extra, $none] = $item->optionGroups->first()->choices->pluck('id');

    expect($item->ingredientNeeds()[$cheddar])->toBe(1.0)
        ->and($item->ingredientNeeds([$extra])[$cheddar])->toBe(2.0)
        ->and($item->ingredientNeeds([$none])[$cheddar])->toBe(0.0);
});

it('validates option groups', function () {
    $this->post('/menu', itemPayload(['option_groups' => [group(['min_select' => 1, 'max_select' => 0])]]))
        ->assertSessionHasErrors('option_groups.0.max_select');
    $this->post('/menu', itemPayload(['option_groups' => [group(['min_select' => 2, 'max_select' => 1])]]))
        ->assertSessionHasErrors('option_groups.0.min_select');
    $this->post('/menu', itemPayload(['option_groups' => [group(['max_select' => 3])]]))
        ->assertSessionHasErrors('option_groups.0.max_select');

    expect(MenuItem::count())->toBe(0);
});

it('stores recipe qty in base units and refuses a unit of another type', function () {
    $lettuce = ingredient('Lettuce', $this->g, 20);
    $this->post('/menu', itemPayload(['recipe' => [['ingredient_id' => $lettuce->id, 'qty' => 0.015, 'unit_id' => $this->kg->id]]]))->assertSessionHasNoErrors();
    expect(MenuItem::firstOrFail()->recipeLines->first()->base_qty)->toBe(15.0);

    $this->post('/menu', itemPayload(['name' => 'Bad', 'recipe' => [['ingredient_id' => $lettuce->id, 'qty' => 1, 'unit_id' => $this->pcs->id]]]))
        ->assertSessionHasErrors(['recipe.0.unit_id' => 'Unit must be a weight unit']);
    expect(MenuItem::count())->toBe(1);
});

it('replaces the recipe on update and keeps option ids stable', function () {
    $this->post('/menu', itemPayload(['option_groups' => [group()]]));
    $item = MenuItem::firstOrFail();
    $g = $item->optionGroups->first();
    $c = $g->choices->first();

    $this->put("/menu/{$item->id}", itemPayload(['price' => 36000, 'option_groups' => [group([
        'id' => $g->id, 'name' => 'Add-ons', 'choices' => [['id' => $c->id, 'name' => 'More cheese', 'price_delta' => 6000, 'recipe' => []]],
    ])]]))->assertSessionHasNoErrors();

    expect($item->fresh()->price)->toBe(36000)
        ->and($item->optionGroups()->count())->toBe(1)
        ->and($c->fresh())->name->toBe('More cheese')->price_delta->toBe(6000);
});

it('uploads a photo up to 2 MB, jpg/png/webp only', function () {
    Storage::fake('public');

    $this->post('/menu', itemPayload(['photo' => UploadedFile::fake()->image('b.webp')]))->assertSessionHasNoErrors();
    $path = MenuItem::firstOrFail()->photo_path;
    expect($path)->not->toBeNull();
    Storage::disk('public')->assertExists($path);

    // Replacing the photo removes the old file only after a successful save.
    $this->put('/menu/'.MenuItem::firstOrFail()->id, itemPayload(['photo' => UploadedFile::fake()->image('c.png')]))->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($path);

    $this->post('/menu', itemPayload(['name' => 'Big', 'photo' => UploadedFile::fake()->image('big.png')->size(2049)]))->assertSessionHasErrors('photo');
    $this->post('/menu', itemPayload(['name' => 'Svg', 'photo' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')]))->assertSessionHasErrors('photo');
    expect(MenuItem::count())->toBe(1);
});

it('blocks menu pages without master.menu', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));

    $this->actingAs($kasir)->get('/menu')->assertForbidden();
    $this->actingAs($kasir)->post('/menu', itemPayload())->assertForbidden();
});

it('leaves recipe and options alone when a save does not send them', function () {
    $this->post('/menu', itemPayload(['recipe' => burgerRecipe(), 'option_groups' => [group()]]));
    $item = MenuItem::firstOrFail();
    $scalars = fn (int $price) => array_diff_key(itemPayload(['price' => $price]), ['recipe' => 1, 'option_groups' => 1]);

    $this->put("/menu/{$item->id}", $scalars(36000))->assertSessionHasNoErrors();
    expect($item->fresh()->price)->toBe(36000)->and($item->recipeLines()->count())->toBe(7)->and($item->optionGroups()->count())->toBe(1);

    // The form sends '' for an empty list (multipart drops empty arrays): that clears them.
    $this->put("/menu/{$item->id}", $scalars(36000) + ['recipe' => '', 'option_groups' => ''])->assertSessionHasNoErrors();
    expect($item->recipeLines()->count())->toBe(0)->and($item->optionGroups()->count())->toBe(0);
});

it('keeps the old photo file when the save fails', function () {
    Storage::fake('public');
    $this->post('/menu', itemPayload(['photo' => UploadedFile::fake()->image('a.png')]));
    $item = MenuItem::firstOrFail();
    $old = $item->photo_path;

    $this->put("/menu/{$item->id}", itemPayload(['name' => '', 'photo' => UploadedFile::fake()->image('b.png')]))->assertSessionHasErrors('name');
    Storage::disk('public')->assertExists($old);
    expect(Storage::disk('public')->allFiles('menu'))->toHaveCount(1);
});

it('links uploaded photos root-relative so they load on any host the staff or guests use', function () {
    expect(Storage::disk('public')->url('menu/burger.png'))->toBe('/storage/menu/burger.png');
});

it('sends the server clock and each item\'s last update for the Updated column', function () {
    $this->travelTo(now()->setTime(9, 12));
    MenuItem::create(['name' => 'Cheese Burger', 'menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'price' => 35000]);

    $this->get('/menu')->assertInertia(fn ($p) => $p->where('now', now()->toIso8601String())->where('items.0.updated_at', now()->toIso8601String()));
});

it('toggles availability from the list without touching the recipe or options', function () {
    $this->post('/menu', itemPayload(['recipe' => burgerRecipe(), 'option_groups' => [['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'choices' => [['name' => 'Extra cheese', 'price_delta' => 5000]]]]]))->assertSessionHasNoErrors();
    $item = MenuItem::firstOrFail();

    // The list switch sends only the item's own fields: no recipe, no option_groups.
    $this->put("/menu/{$item->id}", collect(itemPayload(['is_available' => false]))->except(['recipe', 'option_groups'])->all())->assertSessionHasNoErrors();

    expect($item->fresh()->is_available)->toBeFalse()
        ->and($item->recipeLines()->count())->toBe(7)
        ->and($item->optionGroups()->count())->toBe(1);
});

it('stores 0 / 1 / 0 for an option group and choice sent with the defaults the form fills in', function () {
    $this->post('/menu', itemPayload(['option_groups' => [group(['min_select' => 0, 'max_select' => 1, 'choices' => [['name' => 'Plain', 'price_delta' => 0, 'recipe' => []]]])]]))
        ->assertSessionHasNoErrors();
    $g = MenuItem::firstOrFail()->optionGroups->first();

    expect($g->min_select)->toBe(0)->and($g->max_select)->toBe(1)->and($g->choices->first()->price_delta)->toBe(0);
});
