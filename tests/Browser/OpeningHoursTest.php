<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Database\Seeders\PermissionSeeder;

it('explains an empty dashboard chart, and drops the note once there are sales', function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    visit('/dashboard')->resize(1440, 960)->assertSee('No sales yet today')->assertSee('The chart fills in as orders are paid')->assertSee('Available with Customers');
});

it('shows the sales hours without the empty note', function () {
    $this->seed(FidelitySeeder::class);
    FidelitySeeder::state('dashboard-shift-active');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));
    visit('/dashboard')->resize(1440, 960)->assertDontSee('No sales yet today')->assertSee('Peak 19:00')->assertSee('21:00');
});
