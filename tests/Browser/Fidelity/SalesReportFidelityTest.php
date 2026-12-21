<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Portions sold card: added after the reference; hide it and restore the reference's 5-column row. */
function hidePortionsCard($page): void
{
    $page->script("(() => { const c = [...document.querySelectorAll('span')].find((e) => e.textContent === 'Portions sold').parentElement; c.style.display = 'none'; c.parentElement.style.gridTemplateColumns = 'repeat(5, minmax(0, 1fr))'; })()");
}

// The design's tooltip is the hover state of the 6 Dec bar.
it('matches the design: this month', function () {
    FidelitySeeder::state('sales-report');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/reports/sales')->resize(1440, 960);
    hidePortionsCard($page);
    $page->hover('[aria-label="Net sales per day"] .bar-net .recharts-bar-rectangle:nth-child(6)');
    Fidelity::assertMatches($page, 'sales-report');
});

it('matches the design: date range picker open', function () {
    FidelitySeeder::state('sales-custom-range');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/reports/sales?range=custom&from=2026-12-01&to=2026-12-10')->resize(1440, 960);
    hidePortionsCard($page);
    $page->click('button[aria-haspopup="dialog"]');
    Fidelity::assertMatches($page, 'sales-custom-range');
});
