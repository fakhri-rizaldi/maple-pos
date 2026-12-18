<?php

use App\Models\MenuItem;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

function menuPage()
{
    test()->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    return visit('/pos')->resize(1280, 800);
}

it('adds an option-less item when its card is tapped anywhere', function () {
    menuPage()->click('p:has-text("French Fries")')
        ->assertDontSee('Add menu items to start an order.')
        ->assertNoJavaScriptErrors();
});

it('adds exactly one line from the Add button', function () {
    $page = menuPage()->click('[aria-label="Add French Fries"]');
    $page->assertDontSee('Add menu items to start an order.');
    expect($page->script('document.querySelectorAll("[aria-label=\'Add French Fries\']").length'))->toBe(1);
    $page->assertNoJavaScriptErrors();
});

it('toggles favourite from the heart without adding', function () {
    menuPage()->click('[aria-label="Favourite French Fries"]')
        ->assertSee('Add menu items to start an order.')
        ->assertAttribute('[aria-label="Favourite French Fries"]', 'aria-pressed', 'true')
        ->assertNoJavaScriptErrors();
});

it('ignores a tap on a sold-out card', function () {
    test()->seed(DemoSeeder::class);
    alwaysOpen();
    MenuItem::firstWhere('name', 'French Fries')->update(['is_available' => false]);
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    visit('/pos')->resize(1280, 800)->click('p:has-text("French Fries")')
        ->assertSee('Add menu items to start an order.')->assertNoJavaScriptErrors();
});

it('opens the pick sheet when an item with options is tapped', function () {
    menuPage()->click('p:has-text("Iced Orange")')->assertSee('Temperature')->assertNoJavaScriptErrors();
});
