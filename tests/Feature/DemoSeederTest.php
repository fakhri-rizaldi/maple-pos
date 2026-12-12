<?php

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\DemoSeeder;

it('seeds a usable demo outlet', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class); // idempotent

    expect(User::count())->toBe(6)
        ->and(User::where('username', 'hendra')->first()->hasRole('Owner'))->toBeTrue()
        ->and(User::role('Kasir')->count())->toBe(3)
        ->and(User::role('Dapur')->count())->toBe(2)
        ->and(Table::count())->toBe(12)
        ->and(MenuItem::has('recipeLines')->count())->toBeGreaterThanOrEqual(1)
        ->and(MenuItem::count())->toBeGreaterThanOrEqual(8)
        ->and(Ingredient::where('stock_qty', '<=', 0)->count())->toBe(0)
        ->and(StockMovement::where('type', 'goods_receipt')->count())->toBe(Ingredient::count())
        ->and(StockMovement::where('type', 'adjustment')->count())->toBe(0);

    $cost = MenuItem::firstWhere('name', 'Cheese Burger')->recipeLines()->with('ingredient')->get()->sum(fn ($l) => $l->base_qty * $l->ingredient->avg_cost);
    expect(round($cost))->toBe(13600.0);
});
