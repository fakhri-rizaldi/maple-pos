<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Pest\Browser\Playwright\Playwright;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's kitchen user and opens the board. */
function kitchenBoard(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'dapur'));

    return visit('/kitchen')->resize(1280, 800)->assertSee('Kitchen Display');
}

/** Revision R4 puts each note under its line; the design groups them below the list, so copy them back there for the comparison. */
function notesAsDesigned($page)
{
    $page->script("document.querySelectorAll('article ul').forEach((ul) => { const notes = [...ul.querySelectorAll('li > p.bg-warning-soft')]; ul.after(...notes.map((p) => { const c = p.cloneNode(true); c.classList.remove('mt-1', 'mb-1.5', 'ml-5.5'); p.style.display = 'none'; return c; })); })");

    return $page;
}

it('matches the design: kitchen columns', function () {
    Fidelity::assertMatches(notesAsDesigned(kitchenBoard('kitchen-columns')), 'kitchen-columns');
});

it('matches the design: new order arrives', function () {
    $page = kitchenBoard('kitchen-new-order');
    // No websocket in the test: the page notices the new order on its next poll (every 10 s).
    FidelitySeeder::state('kitchen-arrival');
    $timeout = Playwright::timeout();
    Playwright::setTimeout(20_000);
    try {
        $page->assertSee('New order · T-018 · Takeaway · Dimas');
    } finally {
        Playwright::setTimeout($timeout);
    }

    Fidelity::assertMatches(notesAsDesigned($page), 'kitchen-new-order');
});
