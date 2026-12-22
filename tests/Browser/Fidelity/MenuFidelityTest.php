<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample user and opens the Menu List. */
function menuList(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/menu')->resize(1440, 960)->hover('h1:has-text("Menu List")'); // the pointer rests on a neutral spot
    // Hidden: Menu discounts: third tab not in the design.
    $page->script("document.querySelectorAll('[role=tab]').forEach((t) => /^Discounts/.test(t.textContent) && (t.style.display = 'none'))");

    return $page;
}

it('matches the design: all items', function () {
    Fidelity::assertMatches(menuList('menu-all-items'), 'menu-all-items');
});

it('matches the design: add item panel', function () {
    Fidelity::assertMatches(menuList('menu-add-item')->click('button:has-text("Add item")'), 'menu-add-item');
});

it('matches the design: edit item, details', function () {
    Fidelity::assertMatches(menuList('menu-edit-details')->click('[aria-label="Edit Cheese Burger"]'), 'menu-edit-details');
});

it('matches the design: edit item, recipe', function () {
    $page = menuList('menu-edit-recipe')->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Recipe"]');
    $page->script("document.querySelector('section[aria-label=Cost]').style.display = 'none'"); // hidden: Operating costs
    Fidelity::assertMatches($page, 'menu-edit-recipe');
});

it('matches the design: bundles', function () {
    Fidelity::assertMatches(menuList('menu-bundles')->click('role=tab[name=/Bundles/]')->hover('tr:has-text("Game Night for 2")'), 'menu-bundles');
});

it('matches the design: edit bundle panel', function () {
    $page = menuList('menu-edit-bundle')->click('role=tab[name=/Bundles/]')->click('[aria-label="Edit Game Night for 2"]')->assertSee('Edit bundle');
    $page->script("document.querySelectorAll('[data-owner-figure]').forEach((e) => e.style.display = 'none')"); // hidden: Operating costs (Overhead, Net profit)
    Fidelity::assertMatches($page, 'menu-edit-bundle');
});
