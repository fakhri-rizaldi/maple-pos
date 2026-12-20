<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample user and opens Users / User Access. */
function staffPage(string $key, string $route, string $heading)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit($route)->resize(1440, $route === '/access' ? 2400 : 960)->hover("h1:has-text(\"$heading\")");
}

/** The design's one unsaved change: Kasir gets "Approve void". */
function accessPage(string $key)
{
    $page = staffPage($key, '/access', 'User Access')->assertSee('See sales on the dashboard')->check('[aria-label="Kasir: Approve void"]')->hover('h1:has-text("User Access")');
    // "See sales on the dashboard" (user-approved addition, 2026-12-16) is not in the design: without its row everything below lines up again.
    $page->script("[...document.querySelectorAll('tbody tr')].find((r) => r.textContent.includes('See sales on the dashboard')).style.display = 'none'");
    // Operating costs (2026-12-20): two more permission rows that the design does not have.
    $page->script("[...document.querySelectorAll('tbody tr')].filter((r) => /Replace shared ingredients|Manage operating costs/.test(r.textContent)).forEach((r) => r.style.display = 'none')");

    return $page;
}

it('matches the design: all users', function () {
    Fidelity::assertMatches(staffPage('users-all', '/users', 'Users'), 'users-all');
});

it('matches the design: edit user', function () {
    Fidelity::assertMatches(staffPage('users-edit', '/users', 'Users')->click('[aria-label="Edit Tazrin Nahar"]'), 'users-edit');
});

it('matches the design: reset PIN of a locked account', function () {
    Fidelity::assertMatches(staffPage('users-reset-pin', '/users', 'Users')->click('tr:has-text("Nadia Islam") >> text=Unlock')->fill('[aria-label="Digit 1 of 6"]', '482916'), 'users-reset-pin');
});

it('matches the design: roles and permissions', function () {
    Fidelity::assertMatches(accessPage('access-roles'), 'access-roles');
});

it('matches the design: add role', function () {
    Fidelity::assertMatches(accessPage('access-add-role')->click('button:has-text("Add role")')->fill('Role name', 'Shift lead')->fill('Description', 'Kasir who can approve voids and refunds'), 'access-add-role');
});
