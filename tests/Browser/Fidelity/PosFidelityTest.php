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

    $page = visit('/pos')->resize(1440, 960)
        ->click('internal:role=button[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[aria-label="Add Cheese Burger"]')
        ->click('button:has-text("Add note")')->fill('[aria-label="Note for Cheese Burger"]', 'No onion, extra cheese')->keys('[aria-label="Note for Cheese Burger"]', 'Enter')
        ->click('[aria-label="Add Iced Orange"]')->click('[aria-label="Add Iced Orange"]')
        ->click('[aria-label="Add Strawberry Cupcake"]')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->hover('h2:has-text("Order Summary")'); // the pointer rests on a neutral spot, not on the last button clicked
    // R4 #3a: the open-bill count badge is not in the design; hidden so the toolbar is compared as designed
    $page->script("document.querySelectorAll('[aria-label\$=\"open bills\"]').forEach((e) => e.style.display = 'none')");

    return $page;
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
    $page = posWithCart('pos-open-bills')->click('button:has-text("Open bills")');
    // R1 #3c: Open bills search added at the user's request; not in the design — hidden so the list is compared as designed
    $page->script("document.querySelector('input[aria-label=\"Search name or table…\"]').closest('form').style.display = 'none'");
    Fidelity::assertMatches($page, 'pos-open-bills');
});

it('matches the design: ready to serve panel', function () {
    Fidelity::assertMatches(posWithCart('pos-ready-panel')->click('button:has-text("Ready")'), 'pos-ready-panel');
});

it('matches the design: payment with cash', function () {
    $page = posWithCart('pos-payment-cash')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]')->click('Take payment')
        ->fill('internal:label="Amount received"i', '200000');
    Fidelity::assertMatches($page, 'pos-payment-cash');
});

it('shows the amount field as soon as the payment dialog opens (Cash preselected)', function () {
    posWithCart('pos-payment-with-discount')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]')
        ->assertVisible('internal:label="Amount received"i');
});

it('matches the design: payment with discount', function () {
    $page = posWithCart('pos-payment-with-discount')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]')
        ->click('[aria-label="Discount for Cheese Burger type"] [role=radio]:has-text("%")')->fill('[aria-label="Discount for Cheese Burger"]', '10')
        ->click('[aria-label="Discount for the whole bill type"] [role=radio]:has-text("%")')->fill('[aria-label="Discount for the whole bill"]', '10');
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
    $page = posWithCart('pos-takeaway-paid')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]')
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number')->assertDontSee('Amount received'); // the payment dialog has finished closing
    Fidelity::assertMatches($page, 'pos-takeaway-paid');
});

/** Table 4 (Tazrin Nahar): the design's split, units to guests 1 2 1 3 3 (Rp 66.000 / 38.500 / 58.300), guest 1 paid in cash. */
function splitOpen(string $key, bool $assign = true)
{
    $page = posWithCart($key)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]')
        ->click('internal:role=switch[name="Split bill"i]')->click('internal:role=button[name="Add one guest"i]');
    if (! $assign) {
        return $page;
    }
    foreach ([['Cheese Burger (1 of 2)', 1], ['Cheese Burger (2 of 2)', 2], ['Iced Orange (1 of 2)', 1], ['Iced Orange (2 of 2)', 3], ['Strawberry Cupcake (1 of 1)', 3]] as [$line, $guest]) {
        $page->click("internal:role=button[name=\"Assign $line to Guest $guest\"s]");
    }

    return $page;
}

function splitPayGuest($page, int $guest, string $cash = '50000')
{
    return $page->click("internal:role=button[name=\"Pay Guest $guest\"s]")->fill('internal:label="Amount received"i', $cash);
}

it('matches the design: split bill by item', function () {
    $page = splitOpen('pos-split-by-item');
    splitPayGuest($page, 1, '100000')->click('button:has-text("Confirm")')->assertSee('Split bill')->hover('h2:has-text("Split bill")');
    Fidelity::assertMatches($page, 'pos-split-by-item');
});

it('matches the design: paying a guest share from the split', function () {
    $page = splitOpen('pos-split-pay-share');
    splitPayGuest($page, 1, '100000')->click('button:has-text("Confirm")')->assertSee('Paid · Cash');
    splitPayGuest($page, 2)->hover('h2:has-text("Pay Guest 2")');
    Fidelity::assertMatches($page, 'pos-split-pay-share');
});

it('matches the design: all shares paid and the bill closed', function () {
    $page = splitOpen('pos-split-all-paid');
    splitPayGuest($page, 1, '100000')->click('button:has-text("Confirm")')->assertSee('Paid · Cash');
    splitPayGuest($page, 2)->click('button:has-text("Confirm")')->assertSee('Pay Guest 3');
    splitPayGuest($page, 3, '100000')->click('button:has-text("Confirm")')->assertSee('bill is paid')->hover('h2:has-text("bill is paid")');
    Fidelity::assertMatches($page, 'pos-split-all-paid');
});

it('matches the design: split bill equally, two of three paid', function () {
    // R4 #6: equal splits can no longer be started, so the design's state is a legacy bill already split equally, two shares paid.
    $page = posWithCart('pos-split-equally');
    // The page polls every 5 s, so it learns of the split after the wait below.
    $bill = \App\Models\Bill::where('table_id', \App\Models\Table::firstWhere('name', 'Table 4')->id)->where('status', 'open')->firstOrFail();
    $bill->forceFill(['split_mode' => 'equal', 'split_parts' => 3, 'split_total' => 162800])->save();
    foreach ([1, 2] as $i) {
        \App\Services\PaymentService::payShare($bill, 3, 100000, (string) \Illuminate\Support\Str::uuid(), User::firstWhere('username', 'tazrin.nahar'));
    }
    $page->wait(6)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "] >> nth=0')->click('internal:role=button[name=/^Pay (bill|now)/]'); // a bill already being split opens the split dialog straight away
    $page->assertSee('Pay remaining')->hover('h2:has-text("Split bill")');
    Fidelity::assertMatches($page, 'pos-split-equally');
});
