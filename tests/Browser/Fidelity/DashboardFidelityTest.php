<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: dashboard before clock in', function () {
    FidelitySeeder::state('dashboard-before-clock-in');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(visit('/dashboard'), 'dashboard-before-clock-in');
});

it('matches the design: dashboard shift active', function () {
    FidelitySeeder::state('dashboard-shift-active');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(visit('/dashboard'), 'dashboard-shift-active');
});
