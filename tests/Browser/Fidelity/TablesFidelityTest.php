<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens the Tables page; the pointer rests on T4's card, which the design highlights. */
function tablesPage(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/tables')->resize(1440, 960);
}

it('matches the design: all tables', function () {
    Fidelity::assertMatches(tablesPage('tables-all')->hover('[aria-label="Edit T4"]'), 'tables-all');
});

it('matches the design: edit table', function () {
    Fidelity::assertMatches(tablesPage('tables-edit')->click('[aria-label="Edit T4"]'), 'tables-edit');
});

it('matches the design: print QR', function () {
    Fidelity::assertMatches(tablesPage('tables-print')->click('button:has-text("Print QR") >> nth=3'), 'tables-print');
});
