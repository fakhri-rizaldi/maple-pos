<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: all shifts', function () {
    FidelitySeeder::state('shifts-all');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(visit('/shifts')->resize(1440, 960), 'shifts-all');
});
