<?php

use App\Models\Ingredient;
use App\Models\Opname;
use Database\Seeders\DemoSeeder;

it('starts straight into the count sheet and shows a red negative difference for a lower count', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('budi');
    $milk = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();

    visit('/stock-opname')->resize(1440, 960)
        ->click('button:has-text("Start count")')
        ->assertSee('Count what\'s on the shelf. Leave a row empty if it matches the system.')
        ->assertSee('System')->assertSee('Difference')
        ->fill("internal:label=\"Counted {$milk->name}\"i", '0')
        ->assertSeeIn('tbody tr:first-child td:nth-child(5)', '−')
        ->assertNoJavaScriptErrors();

    expect(Opname::count())->toBe(1);
    visit('/stock-opname')->resize(1440, 960)->assertSee('Continue count');
});
