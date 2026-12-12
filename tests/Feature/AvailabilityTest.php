<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Unit;
use App\Services\Availability;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class]);
});

function stocked(string $name, float $stock): Ingredient
{
    $i = Ingredient::create(['name' => $name, 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'yield_pct' => 100]);

    $i->forceFill(['stock_qty' => $stock])->save();

    return $i;
}

function dish(string $name, array $recipe): MenuItem
{
    $item = MenuItem::create(['menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'name' => $name, 'price' => 35000, 'is_available' => true, 'show_in_qr' => true, 'allow_notes' => false]);
    foreach ($recipe as $ingredient => $qty) {
        $item->recipeLines()->create(['ingredient_id' => $ingredient, 'qty' => $qty, 'unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'base_qty' => $qty]);
    }

    return $item;
}

it('marks an item sold out when one ingredient cannot cover one portion', function () {
    $pizza = dish('Margherita', [stocked('Dough', 10)->id => 1, stocked('Mozzarella', 0)->id => 1]);

    expect(Availability::soldOutItemIds())->toBe([$pizza->id]);
});

it('keeps the item available while each ingredient covers a portion', function () {
    dish('Margherita', [stocked('Dough', 1)->id => 1, stocked('Mozzarella', 2)->id => 2]);

    expect(Availability::soldOutItemIds())->toBe([]);
});

it('disables a choice whose extra ingredient is out but keeps the item', function () {
    $burger = dish('Cheese Burger', [stocked('Bun', 5)->id => 1]);
    $cheese = stocked('Cheddar', 0);
    $choice = $burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $choice->recipeLines()->create(['ingredient_id' => $cheese->id, 'base_qty' => 1]);

    expect(Availability::soldOutItemIds())->toBe([])
        ->and(Availability::disabledChoiceIds())->toBe([$choice->id]);
    expect(fn () => Availability::assertOrderable($burger, [$choice->id], 1))->toThrow(ValidationException::class, 'Extra cheese is not available');
});

it('treats manual unavailable as sold out', function () {
    $item = dish('Soup', [stocked('Stock', 9)->id => 1]);
    $item->update(['is_available' => false]);

    expect(Availability::soldOutItemIds())->toBe([$item->id]);
    expect(fn () => Availability::assertOrderable($item, [], 1))->toThrow(ValidationException::class, 'Soup is sold out');
});

it('rejects ordering more portions than stock covers', function () {
    $burger = dish('Cheese Burger', [stocked('Cheddar', 3)->id => 1]);

    Availability::assertOrderable($burger, [], 3);
    expect(fn () => Availability::assertOrderable($burger, [], 4))->toThrow(ValidationException::class);
});
