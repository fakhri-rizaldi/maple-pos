<?php

namespace Database\Seeders;

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Table;
use App\Models\Unit;
use App\Services\StockLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Sample menu for demos. Local only: `php artisan db:seed` runs it when APP_ENV=local, or run `php artisan db:seed --class=DemoSeeder`. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([UnitSeeder::class, MenuCategorySeeder::class]);

        // Cheese Burger recipe ingredients: name => [category, unit, stock, min stock, avg cost per base unit]
        $ingredients = [];
        foreach ([
            'Beef patty' => ['Meat', 'pcs', 240, 60, 7500], 'Burger bun' => ['Bakery', 'pcs', 180, 60, 2500],
            'Cheddar slice' => ['Dairy', 'pcs', 18, 40, 2000], 'Lettuce' => ['Vegetables', 'g', 3200, 1000, 20],
            'Tomato' => ['Vegetables', 'g', 4500, 1500, 20], 'Pickles' => ['Vegetables', 'g', 1800, 500, 30],
            'Burger sauce' => ['Sauces', 'ml', 2400, 1000, 40],
        ] as $name => [$category, $unit, $stock, $min, $cost]) {
            $ingredients[$name] = Ingredient::where('name', $name)->firstOr(fn () => DB::transaction(function () use ($name, $category, $unit, $stock, $min, $cost) {
                $i = Ingredient::create(['name' => $name, 'category' => $category, 'base_unit_id' => Unit::where('symbol', $unit)->value('id'), 'min_stock' => $min]);
                $i->forceFill(['avg_cost' => $cost])->save();
                StockLedger::move($i, $stock, 'adjustment', note: 'Demo opening stock');

                return $i;
            }));
        }

        foreach ([
            ['T1', 2, 'Main hall'], ['T2', 4, 'Main hall'], ['T3', 2, 'Main hall'], ['T4', 4, 'Main hall'], ['T5', 6, 'Main hall'], ['T6', 4, 'Main hall'],
            ['T7', 4, 'Game room'], ['T8', 6, 'Game room'], ['T9', 8, 'Game room'], ['T10', 2, 'Terrace'], ['T11', 4, 'Terrace'], ['T12', 2, 'Terrace'],
        ] as [$name, $seats, $area]) {
            Table::firstOrCreate(['name' => $name], ['area' => $area, 'seats' => $seats, 'is_active' => $name !== 'T12']);
        }

        $category = MenuCategory::pluck('id', 'name');
        // name, description, category, price, photo
        foreach ([
            ['Chicken Biryani', 'Aromatic & Delicious', 'Food', 45000, 'food-biryani-clean'],
            ['Cheese Burger', 'Classic Taste', 'Food', 35000, 'food-burger-clean'],
            ['Creamy Alfredo Pasta', 'Rich & Creamy', 'Food', 42000, 'food-pasta-clean'],
            ['Margherita Pizza', 'Freshly Baked', 'Food', 55000, 'food-pizza-clean'],
            ['Iced Orange', 'Fresh squeezed', 'Drinks', 25000, 'cat-drinks'],
            ['French Fries', 'Crispy, with sauce', 'Snacks', 22000, 'cat-snacks'],
            ['Garden Salad', 'Fresh greens', 'Food', 32000, 'cat-salad'],
            ['Strawberry Cupcake', 'Baked today', 'Dessert', 28000, 'cat-dessert'],
        ] as $sort => [$name, $description, $cat, $price, $photo]) {
            if (MenuItem::where('name', $name)->exists()) {
                continue;
            }
            $item = MenuItem::create(['name' => $name, 'description' => $description, 'menu_category_id' => $category[$cat], 'price' => $price]);
            $item->forceFill(['sort' => $sort, 'photo_path' => $this->photo($photo)])->save();

            if ($name === 'Cheese Burger') {
                foreach ([['Beef patty', 1], ['Burger bun', 1], ['Cheddar slice', 1], ['Lettuce', 15], ['Tomato', 20], ['Pickles', 10], ['Burger sauce', 15]] as [$ing, $qty]) {
                    $item->recipeLines()->create(['ingredient_id' => $ingredients[$ing]->id, 'qty' => $qty, 'unit_id' => $ingredients[$ing]->base_unit_id, 'base_qty' => $qty]);
                }
                $extras = $item->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1]);
                $extras->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000])
                    ->recipeLines()->create(['ingredient_id' => $ingredients['Cheddar slice']->id, 'base_qty' => 1]);
            }
            if ($name === 'Iced Orange') {
                $temperature = $item->optionGroups()->create(['name' => 'Temperature', 'min_select' => 1, 'max_select' => 1]);
                $temperature->choices()->create(['name' => 'Iced', 'sort' => 0]);
                $temperature->choices()->create(['name' => 'Hot', 'sort' => 1]);
            }
        }
    }

    /** Copies a design-system image into the public disk; null when the assets folder is not next to this repo. */
    private function photo(string $file): ?string
    {
        $source = base_path("../maple-design-system-work/assets/$file.png");
        if (! is_file($source)) {
            return null;
        }
        Storage::disk('public')->put($path = "menu/$file.png", file_get_contents($source));

        return $path;
    }
}
