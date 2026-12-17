<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use Database\Seeders\DemoSeeder;

it('adds seasonings with opening stock once, and leaves an existing name alone', function () {
    $this->seed(DemoSeeder::class);
    $mine = Ingredient::create(['name' => 'garam', 'base_unit_id' => Ingredient::first()->base_unit_id]);
    $before = Ingredient::count();
    $receipts = GoodsReceipt::count();
    $host = parse_url(config('app.url'), PHP_URL_HOST);

    $this->artisan('maple:demo-ingredients')->expectsQuestion("Type {$host} to add them", 'no')->assertFailed();
    expect(Ingredient::count())->toBe($before);

    $this->artisan('maple:demo-ingredients')->expectsQuestion("Type {$host} to add them", $host)->assertSuccessful();
    $this->artisan('maple:demo-ingredients')->assertSuccessful(); // nothing left to ask about

    $msg = Ingredient::firstWhere('name', 'Micin (MSG)');
    expect(Ingredient::count())->toBe($before + 16)
        ->and($mine->fresh()->stock_qty)->toBe(0.0)
        ->and($msg->stock_qty)->toBe(1250.0)->and($msg->avg_cost)->toBe(52.0)->and($msg->lowStock())->toBeFalse()
        ->and(GoodsReceipt::count())->toBe($receipts + 1)->and(GoodsReceipt::latest('id')->first()->status)->toBe('posted');
});
