<?php

use App\Models\Opname;
use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens a count by its number (SO-0013 is counting, SO-0012 waits for approval). */
function opnamePage(string $key, string $number = ''): mixed
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit($number ? '/stock-opname/'.Opname::firstWhere('number', $number)->id : '/stock-opname')->resize(1440, 960);
}

it('matches the design: all counts', function () {
    Fidelity::assertMatches(opnamePage('opname-list')->hover('h1:has-text("Stock Opname")'), 'opname-list');
});

it('matches the design: blind count', function () {
    // Fresh milk is the row being counted: its field has the focus ring.
    Fidelity::assertMatches(opnamePage('opname-count', 'SO-0013')->click('[aria-label="Counted Fresh milk"]'), 'opname-count');
});

it('matches the design: review', function () {
    Fidelity::assertMatches(opnamePage('opname-review', 'SO-0012')->hover('h1:has-text("SO-0012")'), 'opname-review');
});
