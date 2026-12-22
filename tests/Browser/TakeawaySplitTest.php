<?php

use App\Models\Order;
use App\Models\Table;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

/** "on,off" style list of the Takeaway switches named $name, top to bottom. */
function takeawaySwitches(string $name): string
{
    return "[...document.querySelectorAll('[role=switch][aria-label=\"Takeaway $name\"]')].map((s) => s.getAttribute('aria-checked') === 'true' ? 'on' : 'off').join()";
}

// 2× French Fries merged into one line; the cashier wants 1 of them to go home.
it('moves 1 of 2 identical cart items to takeaway on the POS', function (int $w, int $h) {
    $page = visit('/pos')->resize($w, $h);
    $page->click('[aria-label="Add French Fries"]')->click('[aria-label="Add French Fries"]');
    $w < 1024 && $page->click('[aria-label="Order"] button:has-text("View order")');
    $page->assertScript(takeawaySwitches('French Fries'), 'off')
        ->click('[role=switch][aria-label="Takeaway French Fries"]')
        ->assertSee('Takeaway how many?')->assertSee('All 2')
        ->click('[role=dialog] button:has-text("Takeaway 1")')
        ->assertScript(takeawaySwitches('French Fries'), 'off,on')
        // Back to dine in: a single unit asks nothing and rejoins the identical line.
        ->click('[role=switch][aria-label="Takeaway French Fries"][aria-checked=true]')
        ->assertScript(takeawaySwitches('French Fries'), 'off')
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([[375, 812], [800, 1280], [1440, 900]]);

it('sends 1 of 2 identical items as takeaway from the QR menu', function (int $w, int $h) {
    $page = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize($w, $h);
    foreach ([1, 2] as $_) {
        $page->click('#app p:text-is("French Fries")')->click('[role=dialog] button:has-text("Add ·")');
    }
    $page->click('button:has-text("Cart · 2")')
        ->click('[role=switch][aria-label="Takeaway French Fries"]')
        ->assertSee('Takeaway how many?')
        ->click('[role=dialog] button:has-text("Takeaway 1")')
        ->assertScript(takeawaySwitches('French Fries'), 'off,on')
        ->fill('internal:label="Your name"i', 'Fakhri')->click('Send order')
        ->assertSee('waiting to be accepted')->assertNoJavaScriptErrors()
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $lines = Order::latest('id')->first()->lines()->orderBy('id')->get();
    expect($lines->map(fn ($l) => [$l->qty, (bool) $l->takeaway])->all())->toBe([[1, false], [1, true]]);
})->with([[375, 812], [1440, 900]]);
