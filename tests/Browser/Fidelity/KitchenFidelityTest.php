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

it('matches the design: kitchen columns', function () {
    Fidelity::assertMatches(kitchenBoard('kitchen-columns'), 'kitchen-columns');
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

    Fidelity::assertMatches($page, 'kitchen-new-order');
});
