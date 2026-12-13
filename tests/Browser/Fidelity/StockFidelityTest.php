<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens a stock page. */
function stockPage(string $key, string $route)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit($route)->resize(1440, 960);
}

it('matches the design: goods receipts', function () {
    Fidelity::assertMatches(stockPage('goods-receipts-all', '/goods-receipts')->hover('h1:has-text("Goods Receipt")'), 'goods-receipts-all');
});

it('matches the design: new receipt', function () {
    Fidelity::assertMatches(stockPage('goods-receipts-new', '/goods-receipts')->click('a:has-text("GR-0046")'), 'goods-receipts-new');
});

it('matches the design: stock history', function () {
    Fidelity::assertMatches(stockPage('stock-history', '/stock-history')->hover('h1:has-text("Stock History")'), 'stock-history');
});
