<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens Customers; the design highlights Arif Hasan's row in all three states. */
function customersPage(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/customers')->resize(1440, 960);
}

it('matches the design: all customers', function () {
    Fidelity::assertMatches(customersPage('customers-all')->hover('tr:has-text("Arif Hasan")'), 'customers-all');
});

it('matches the design: customer detail', function () {
    Fidelity::assertMatches(customersPage('customers-detail')->click('[aria-label="Open Arif Hasan"]'), 'customers-detail');
});

it('matches the design: remove personal data', function () {
    $page = customersPage('customers-remove-data')->click('[aria-label="Open Arif Hasan"]')->click('button:has-text("Remove personal data")')->fill('[role=dialog] input', 'REMOVE');
    Fidelity::assertMatches($page, 'customers-remove-data');
});
