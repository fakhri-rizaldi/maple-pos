<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's cashier and opens Order History. */
function ordersFidelityPage(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/orders')->resize(1440, 960);
}

it('matches the design: all orders', function () {
    // The design shows the pointer resting on the Table 4 row.
    Fidelity::assertMatches(ordersFidelityPage('orders-all')->hover('tr:has-text("#MK10265")'), 'orders-all');
});

it('matches the design: order detail', function () {
    Fidelity::assertMatches(ordersFidelityPage('orders-detail')->click('tr:has-text("#MK10265")')->assertSee('Status history'), 'orders-detail');
});

it('matches the design: void items', function () {
    $page = ordersFidelityPage('orders-void')->click('tr:has-text("#MK10266")')->click('button:has-text("Void item")')
        ->click('label:has-text("French Fries")')->fill('internal:label="Note (optional)"i', 'Guest changed their mind')
        ->typeSlowly('input[aria-label="Digit 1 of 6"]', '123');
    Fidelity::assertMatches($page, 'orders-void');
});
