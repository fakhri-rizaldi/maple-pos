<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens Settings. */
function settingsPage(string $key, string $query = '')
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/settings'.$query)->resize(1440, 960);
}

it('matches the design: general', function () {
    Fidelity::assertMatches(settingsPage('settings-general')->hover('h1:has-text("Settings")'), 'settings-general');
});

it('matches the design: printer and receipt', function () {
    Fidelity::assertMatches(settingsPage('settings-printer-receipt')->click('button:has-text("Printer & receipt")')->hover('h1:has-text("Settings")'), 'settings-printer-receipt');
});

it('matches the design: dashboard banner', function () {
    Fidelity::assertMatches(settingsPage('settings-banner', '?section=banner')->hover('li:has-text("Weekend Game Marathon")'), 'settings-banner');
});

it('matches the design: edit slide', function () {
    Fidelity::assertMatches(settingsPage('settings-banner-edit-slide', '?section=banner')->click('[aria-label="Edit Weekend Game Marathon"]')->assertSee('Edit slide'), 'settings-banner-edit-slide');
});
