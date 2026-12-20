<?php

use App\Models\Ingredient;
use App\Models\OperatingCost;
use App\Models\SharedReplacement;
use App\Services\SharedCosts;
use Database\Seeders\DemoSeeder;

it('makes frying oil shared for the fried menus with past changes, adds monthly costs, and runs once', function () {
    $this->seed(DemoSeeder::class);
    $host = parse_url(config('app.url'), PHP_URL_HOST);
    $this->artisan('maple:demo-costs')->assertFailed(); // no oil yet

    $this->artisan('maple:demo-ingredients')->expectsQuestion("Type {$host} to add them", $host)->assertSuccessful();
    $oil = Ingredient::firstWhere('name', 'Minyak goreng');
    $stock = $oil->stock_qty;

    $this->artisan('maple:demo-costs')->expectsQuestion("Type {$host} to add them", 'no')->assertFailed();
    expect(OperatingCost::count())->toBe(0);

    $this->artisan('maple:demo-costs')->expectsQuestion("Type {$host} to add them", $host)->assertSuccessful();
    $oil->refresh();
    expect($oil->shared_batch_qty)->toEqual(5000)
        ->and($oil->sharedMenuItems()->pluck('name')->sort()->values()->all())->toBe(['Chicken Biryani', 'French Fries'])
        ->and(SharedReplacement::count())->toBe(4)
        ->and($oil->stock_qty)->toEqual($stock + 20000 - 4 * 5000)
        ->and(SharedCosts::cycles($oil))->toHaveCount(3)
        ->and(OperatingCost::sum('monthly_amount'))->toBe(26_500_000);

    // Running again adds nothing new.
    $this->artisan('maple:demo-costs')->expectsQuestion("Type {$host} to add them", $host)->assertSuccessful();
    expect(SharedReplacement::count())->toBe(4)->and(OperatingCost::count())->toBe(5);
});
