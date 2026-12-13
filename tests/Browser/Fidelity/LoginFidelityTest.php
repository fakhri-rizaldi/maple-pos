<?php

use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: login desktop default', function () {
    FidelitySeeder::state('login-desktop-default');

    Fidelity::assertMatches(visit('/login'), 'login-desktop-default');
});

it('matches the design: login desktop error', function () {
    FidelitySeeder::state('login-desktop-error');

    $page = visit('/login')->resize(1440, 960)->fill('username', 'tazrin.nahar')->check('#remember')
        ->type('input[aria-label="Digit 1 of 6"]', '000000')->assertSee('Incorrect PIN');

    Fidelity::assertMatches($page, 'login-desktop-error');
});

it('matches the design: login tablet default', function () {
    FidelitySeeder::state('login-tablet-default');

    Fidelity::assertMatches(visit('/login'), 'login-tablet-default');
});
