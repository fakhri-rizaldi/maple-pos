<?php

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Hash;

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

it('seeds the Owner from env outside local, idempotently', function () {
    foreach (['OWNER_USERNAME' => 'boss', 'OWNER_PIN' => '482913'] as $k => $v) {
        putenv("$k=$v");
        $_ENV[$k] = $v;
    }
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    $owner = User::firstWhere('username', 'boss');
    expect(User::count())->toBe(1)
        ->and($owner->hasRole('Owner'))->toBeTrue()
        ->and(Hash::check('482913', $owner->pin))->toBeTrue();
});

it('refuses to seed the Owner without a valid env outside local', function (?string $pin) {
    putenv('OWNER_USERNAME=boss');
    $_ENV['OWNER_USERNAME'] = 'boss';
    $pin === null ? putenv('OWNER_PIN') : putenv("OWNER_PIN=$pin");
    unset($_ENV['OWNER_PIN']);
    $pin === null || $_ENV['OWNER_PIN'] = $pin;

    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'OWNER_PIN');
})->with([[null], ['123']]);

afterEach(function () {
    foreach (['OWNER_USERNAME', 'OWNER_PIN'] as $k) {
        putenv($k);
        unset($_ENV[$k]);
    }
});
