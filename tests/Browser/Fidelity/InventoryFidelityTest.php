<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens a master-data list; the pointer rests on the row the design highlights, if any. */
function masterData(string $key, string $route, string $heading, ?string $row = null)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));
    $page = visit($route)->resize(1440, 960);

    return $row ? $page->hover("tr:has-text(\"$row\")") : $page->hover("h1:has-text(\"$heading\")");
}

it('matches the design: ingredients list', function () {
    Fidelity::assertMatches(masterData('ingredients-all', '/ingredients', 'Master Ingredients', 'Lettuce'), 'ingredients-all');
});

it('matches the design: edit ingredient', function () {
    $page = masterData('ingredients-edit', '/ingredients', 'Master Ingredients')->click('[aria-label="Edit Lettuce"]')->assertSee('Shared by cycle');
    // Operating costs (2026-12-20): the "Shared by cycle" switch is not in the design.
    $page->script("[...document.querySelectorAll('[role=dialog] .rounded-lg')].find((e) => e.textContent.includes('Shared by cycle')).style.display = 'none'");
    Fidelity::assertMatches($page, 'ingredients-edit');
});

it('matches the design: suppliers list', function () {
    Fidelity::assertMatches(masterData('suppliers-all', '/suppliers', 'Suppliers', 'Pasar Induk'), 'suppliers-all');
});

it('matches the design: supplier detail', function () {
    Fidelity::assertMatches(masterData('suppliers-detail', '/suppliers', 'Suppliers')->click('[aria-label="Edit Pasar Induk · Pak Darto"]'), 'suppliers-detail');
});
