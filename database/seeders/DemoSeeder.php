<?php

namespace Database\Seeders;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ParameterValue;
use App\Models\Supplier;
use App\Models\Table;
use App\Models\Unit;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Numbers;
use App\Services\StockLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Sample menu for demos. Local only: `php artisan db:seed` runs it when APP_ENV=local, or run `php artisan db:seed --class=DemoSeeder`. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);

        foreach ([['Hendra Wijaya', 'hendra', 'Owner'], ['Tazrin Nahar', 'tazrin', 'Kasir'], ['Rafi Ahmed', 'rafi', 'Kasir'], ['Nadia Islam', 'nadia', 'Kasir'],
            ['Budi Santoso', 'budi', 'Dapur'], ['Sari Wulandari', 'sari', 'Dapur']] as [$name, $username, $role]) {
            User::where('username', $username)->firstOr(fn () => User::create(['name' => $name, 'username' => $username, 'pin' => '123456']))->assignRole($role);
        }

        foreach ([
            ['Pasar Induk · Pak Darto', 'Darto', '0812 9988 7766', 'Cash', 1, ['mon', 'thu']], ['Sumber Daging Jaya', 'Bu Lina', '0817 6655 4433', 'Transfer · 7 days', 2, ['wed']],
            ['CV Segar Dairy', 'Rina (sales)', '0813 4455 6677', 'Transfer · 14 days', 2, ['tue', 'fri']], ['Toko Roti Sinar', 'Pak Ahmad', '0815 2233 1100', 'Cash', 1, ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']],
        ] as [$name, $contact, $phone, $terms, $lead, $days]) {
            Supplier::firstOrCreate(['name' => $name], ['contact_name' => $contact, 'phone' => $phone, 'payment_terms' => $terms, 'lead_time_days' => $lead, 'delivery_days' => $days]);
        }

        // Cheese Burger ingredients: name => [category, base unit, min stock, supplier, purchase unit, base units per purchase unit, qty bought, price per purchase unit]
        // Prices give the design's costs per base unit (beef patty Rp 7.500, lettuce Rp 20 / g ...), so a Cheese Burger costs Rp 13.600.
        $ingredients = [];
        // One transaction: a crash cannot leave ingredients created without their opening stock (later runs would skip them).
        DB::transaction(function () use (&$ingredients) {
            $receipts = [];
            foreach ([
                'Beef patty' => ['Meat', 'pcs', 60, 'Sumber Daging Jaya', 'Box', 50, 4.8, 375000], 'Burger bun' => ['Bakery', 'pcs', 60, 'Toko Roti Sinar', 'Pack', 12, 15, 30000],
                'Cheddar slice' => ['Dairy', 'pcs', 40, 'CV Segar Dairy', 'Pack', 10, 1.8, 20000], 'Lettuce' => ['Vegetables', 'g', 1000, 'Pasar Induk · Pak Darto', 'Kg', 1000, 3.2, 20000],
                'Tomato' => ['Vegetables', 'g', 1500, 'Pasar Induk · Pak Darto', 'Kg', 1000, 4.5, 20000], 'Pickles' => ['Vegetables', 'g', 500, 'Pasar Induk · Pak Darto', 'Kg', 1000, 1.8, 30000],
                'Burger sauce' => ['Sauces', 'ml', 1000, 'Pasar Induk · Pak Darto', 'Bottle', 1000, 2.4, 40000],
            ] as $name => [$category, $unit, $min, $supplier, $purchaseUnit, $contains, $qty, $price]) {
                $ingredients[$name] = Ingredient::firstWhere('name', $name);
                if ($ingredients[$name]) {
                    continue;
                }
                $supplierId = Supplier::where('name', $supplier)->value('id');
                $ingredients[$name] = Ingredient::create(['name' => $name, 'category' => $category, 'base_unit_id' => Unit::where('symbol', $unit)->value('id'), 'min_stock' => $min, 'supplier_id' => $supplierId]);
                $receipts[$supplierId][] = [$ingredients[$name], $ingredients[$name]->purchaseUnits()->create(['name' => $purchaseUnit, 'contains_qty' => $contains]), $qty, $price];
            }

            // Opening stock arrives as posted goods receipts, one per supplier, so the ledger and average cost are real.
            $owner = User::firstWhere('username', 'hendra');
            foreach ($receipts as $supplierId => $lines) {
                $gr = GoodsReceipt::create(['number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')), 'supplier_id' => $supplierId, 'received_on' => BusinessDay::date()->toDateString(), 'user_id' => $owner->id]);
                foreach ($lines as [$ingredient, $unit, $qty, $price]) {
                    $gr->lines()->create(['ingredient_id' => $ingredient->id, 'purchase_unit_id' => $unit->id, 'qty' => $qty, 'price' => $price, 'line_total' => (int) round($qty * $price), 'base_qty' => round($qty * $unit->contains_qty, 3)]);
                }
                $gr->forceFill(['total' => $gr->lines()->sum('line_total')])->save();
                StockLedger::receive($gr);
            }
        });

        foreach ([
            ['T1', 2, 'Main hall'], ['T2', 4, 'Main hall'], ['T3', 2, 'Main hall'], ['T4', 4, 'Main hall'], ['T5', 6, 'Main hall'], ['T6', 4, 'Main hall'],
            ['T7', 4, 'Game room'], ['T8', 6, 'Game room'], ['T9', 8, 'Game room'], ['T10', 2, 'Terrace'], ['T11', 4, 'Terrace'], ['T12', 2, 'Terrace'],
        ] as [$name, $seats, $area]) {
            Table::firstOrCreate(['name' => $name], ['area' => $area, 'seats' => $seats, 'is_active' => $name !== 'T12']);
        }

        ParameterValue::seedFromData(); // the categories, areas and terms written above become Parameters values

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
