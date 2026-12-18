<?php

use App\Models\MenuItem;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

function optionSheet()
{
    test()->seed(DemoSeeder::class);
    alwaysOpen();
    $item = MenuItem::firstWhere('name', 'French Fries');
    $item->optionGroups()->create(['name' => 'Dips', 'min_select' => 1, 'max_select' => 2])
        ->choices()->createMany([['name' => 'Ketchup'], ['name' => 'Mayo'], ['name' => 'Chili']]);
    $item->optionGroups()->create(['name' => 'Salts', 'min_select' => 0, 'max_select' => 3])
        ->choices()->createMany([['name' => 'Sea'], ['name' => 'Garlic'], ['name' => 'Truffle']]);
    $item->optionGroups()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1])
        ->choices()->createMany([['name' => 'Small'], ['name' => 'Large']]);
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    return visit('/pos')->resize(1280, 900)->click('p:has-text("French Fries")');
}

it('locks the remaining choices at Max and frees them on unpick', function () {
    $page = optionSheet()->click('button:has-text("Ketchup")')->click('button:has-text("Mayo")')
        ->assertSee('Required · 2 of 2 selected')
        ->assertAttribute('button:has-text("Chili")', 'disabled', '')
        ->assertDontSee('Chili · unavailable');
    $page->click('button:has-text("Mayo")')
        ->assertSee('Required · 1 of 2 selected')
        ->assertAttributeMissing('button:has-text("Chili")', 'disabled')
        ->assertNoJavaScriptErrors();
});

it('never locks a group whose Max equals its choices until all are picked, and swaps in a Max 1 group', function () {
    optionSheet()->click('button:has-text("Sea")')->click('button:has-text("Garlic")')
        ->assertAttributeMissing('button:has-text("Truffle")', 'disabled')
        ->click('button:has-text("Small")')->click('button:has-text("Large")')
        ->assertAttribute('button:has-text("Large")', 'aria-pressed', 'true')
        ->assertAttribute('button:has-text("Small")', 'aria-pressed', 'false')
        ->assertAttributeMissing('button:has-text("Small")', 'disabled')
        ->assertNoJavaScriptErrors();
});
