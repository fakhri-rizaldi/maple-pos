<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

// The design's tooltip is the hover state of the 6 Dec bar.
it('matches the design: this month', function () {
    FidelitySeeder::state('sales-report');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/reports/sales')->resize(1440, 960)->hover('[aria-label="Net sales per day"] .bar-net .recharts-bar-rectangle:nth-child(6)');
    Fidelity::assertMatches($page, 'sales-report');
});

it('matches the design: date range picker open', function () {
    FidelitySeeder::state('sales-custom-range');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/reports/sales?range=custom&from=2026-12-01&to=2026-12-10')->resize(1440, 960)->click('button[aria-haspopup="dialog"]');
    Fidelity::assertMatches($page, 'sales-custom-range');
});
