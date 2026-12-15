<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens Parameters on Units of measure. */
function parametersPage(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/parameters')->resize(1440, 960);
}

it('matches the design: units of measure', function () {
    Fidelity::assertMatches(parametersPage('parameters'), 'parameters');
});

it('matches the design: add unit dialog', function () {
    // The design types an Ounce; the last field filled (Conversion) keeps the focus ring, as drawn.
    $page = parametersPage('parameters-add-unit')->click('button:has-text("Add unit")')
        ->fill('[role=dialog] input >> nth=0', 'Ounce')->fill('[role=dialog] input >> nth=1', 'oz')->fill('#unit-factor', '28,35');
    Fidelity::assertMatches($page, 'parameters-add-unit');
});
