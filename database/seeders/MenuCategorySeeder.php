<?php

namespace Database\Seeders;

use App\Models\MenuCategory;
use Illuminate\Database\Seeder;

class MenuCategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Food', 'Drinks', 'Snacks', 'Dessert'] as $sort => $name) {
            MenuCategory::updateOrCreate(['name' => $name], ['sort' => $sort]);
        }
    }
}
