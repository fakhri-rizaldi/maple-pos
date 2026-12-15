<?php

use App\Models\Order;
use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Pest\Browser\Playwright\Playwright;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's cashier, opens the POS and builds the design's takeaway order for Dimas through the UI. */
function posWithCart(string $key)
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Takeaway")')
        ->click('[aria-label="Add Cheese Burger"]')->click('[aria-label="Add Cheese Burger"]')
        ->click('button:has-text("Add note")')->fill('[aria-label="Note for Cheese Burger"]', 'No onion, extra cheese')->keys('[aria-label="Note for Cheese Burger"]', 'Enter')
        ->click('[aria-label="Add Iced Orange"]')->click('[aria-label="Add Iced Orange"]')
        ->click('[aria-label="Add Strawberry Cupcake"]')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->hover('h2:has-text("Order Summary")'); // the pointer rests on a neutral spot, not on the last button clicked
}

it('matches the design: POS order at the cashier', function () {
    Fidelity::assertMatches(posWithCart('pos-order-at-cashier'), 'pos-order-at-cashier');
});

it('matches the design: POS takeaway order at the cashier', function () {
    Fidelity::assertMatches(posWithCart('pos-takeaway-order-at-cashier'), 'pos-takeaway-order-at-cashier');
});

it('matches the design: incoming orders', function () {
    Fidelity::assertMatches(posWithCart('pos-incoming-orders')->click('button:has-text("Incoming")'), 'pos-incoming-orders');
});

it('matches the design: open bills', function () {
    Fidelity::assertMatches(posWithCart('pos-open-bills')->click('button:has-text("Open bills")'), 'pos-open-bills');
});

it('matches the design: ready to serve panel', function () {
    Fidelity::assertMatches(posWithCart('pos-ready-panel')->click('button:has-text("Ready")'), 'pos-ready-panel');
});

it('matches the design: payment with cash', function () {
    $page = posWithCart('pos-payment-cash')->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s] >> nth=0')
        ->fill('internal:label="Amount received"i', '200000');
    Fidelity::assertMatches($page, 'pos-payment-cash');
});

it('shows the amount field as soon as the payment dialog opens (Cash preselected)', function () {
    posWithCart('pos-payment-with-discount')->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s] >> nth=0')
        ->assertVisible('internal:label="Amount received"i');
});

it('matches the design: payment with discount', function () {
    $page = posWithCart('pos-payment-with-discount')->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s] >> nth=0')
        ->fill('[aria-label="Discount for Cheese Burger"]', '10%')->fill('[aria-label="Discount for the whole bill"]', '10%');
    Fidelity::assertMatches($page, 'pos-payment-with-discount');
});

it('matches the design: toast when the kitchen marks an order ready', function () {
    $page = posWithCart('pos-ready-toast');
    // No websocket in the test: the page notices the change on its next poll (every 5 s).
    Order::firstWhere('number', '#MK10264')->forceFill(['status' => 'ready', 'ready_at' => now()])->save();
    $timeout = Playwright::timeout();
    Playwright::setTimeout(15_000);
    try {
        $page->assertSee('Ready · #MK10264 · Table 2');
    } finally {
        Playwright::setTimeout($timeout);
    }
    Fidelity::assertMatches($page, 'pos-ready-toast');
});

it('matches the design: takeaway paid with its pickup number', function () {
    $page = posWithCart('pos-takeaway-paid')->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s] >> nth=0')
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number')->assertDontSee('Amount received'); // the payment dialog has finished closing
    Fidelity::assertMatches($page, 'pos-takeaway-paid');
});

// The three dialogs below belong to flows the app does not have; see .superpowers/sdd/2026-12-13-design-fidelity/task-7-report.md.
$blocked = 'BLOCKED: needs a guest split (assign items to guests, pay each share, then back to the split)';
foreach (['split bill by item', 'paying a guest share from the split', 'all shares paid and the bill closed'] as $name) {
    it("matches the design: $name")->skip($blocked);
}
