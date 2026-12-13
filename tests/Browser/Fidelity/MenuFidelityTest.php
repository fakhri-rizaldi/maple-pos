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

    return visit('/menu')->resize(1440, 960)->hover('h1:has-text("Menu List")'); // the pointer rests on a neutral spot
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
    Fidelity::assertMatches(menuList('menu-edit-recipe')->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Recipe"]'), 'menu-edit-recipe');
});
