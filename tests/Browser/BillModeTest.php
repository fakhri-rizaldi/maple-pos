<?php

use App\Models\Bill;
use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** True when a button whose whole text is $text sits inside $scope. */
function hasButton(string $scope, string $text): string
{
    return "[...document.querySelectorAll('$scope button')].some((b) => b.textContent.trim() === '$text')";
}

/** JS: the Total shown in the visible Order Summary. */
const SUMMARY_TOTAL = <<<'JS'
[...[...document.querySelectorAll('aside[aria-label="Order summary"]')].find((a) => a.getClientRects().length).querySelectorAll('span')].find((s) => s.textContent === 'Total').nextElementSibling.textContent
JS;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $this->joko = fn () => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());
});

it('loads an open bill into the Order Summary, sends new items to it, then pays it there', function () {
    ($this->joko)()->forceFill(['status' => 'cooking'])->save();
    $summary = 'aside[aria-label="Order summary"]:visible';

    $page = visit('/pos')->resize(1440, 960)
        // A new dine-in order only goes to the kitchen; takeaway has Pay now only.
        ->assertScript(hasButton('aside', 'Pay'), false)->assertSee('Send to kitchen')
        ->click('internal:role=radio[name="Takeaway"s]')->assertDontSee('Hold')->assertSee('Pay now')
        ->click('button:has-text("Open bills")')->assertScript(hasButton('[role=dialog]', 'Pay'), false)
        ->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSee('T3 · Joko · Open bill')->assertSee('Already ordered')->assertSee('2 × French Fries')->assertSeeIn($summary, 'Cooking')
        ->assertSee('Pay bill');

    // New items: only Send to kitchen; once sent they join the bill and Pay bill comes back.
    $page->click('[aria-label="Add Garden Salad"]')->assertSee('New items')->assertDontSee('Pay bill')
        ->click('Send to kitchen')->assertSee('1 × Garden Salad')->assertSee('Pay bill');
    expect(Bill::firstWhere('table_id', Table::firstWhere('name', 'T3')->id)->orders()->count())->toBe(2);

    // Food still cooking: the confirm first, then the payment; the bill closes on the receipt.
    $page->click('internal:role=button[name="Pay bill"s]')->assertSee('Not served yet')->click('Take payment')
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('PAID')->assertNoJavaScriptErrors();
});

it('sets the unsent cart aside while a bill is loaded and brings it back on close', function () {
    ($this->joko)();

    visit('/pos')->resize(1440, 960)
        ->click('internal:role=radio[name="Takeaway"s]')->click('[aria-label="Add French Fries"]')->click('[aria-label="Add French Fries"]')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->click('[aria-label="Add Garden Salad"]')->assertSee('New items')
        ->click('internal:role=button[name="Close bill"s]')
        ->assertSeeIn('aside[aria-label="Order summary"]:visible', 'French Fries')->assertSeeIn('[aria-label="Quantity of French Fries"]:visible', '2')
        ->assertDontSeeIn('aside[aria-label="Order summary"]:visible', 'Garden Salad')
        ->assertValue('internal:label="Name for pickup"i', 'Dimas')->assertSee('Pay now')
        ->assertNoJavaScriptErrors();
});

it('adds an item to an unpaid takeaway, then one payment pays both orders', function () {
    OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], $this->tazrin, (string) Str::uuid());
    $summary = 'aside[aria-label="Order summary"]:visible';

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill Takeaway Budi, Unpaid, Rp "i]')
        ->assertSee('Takeaway · Budi · Open bill')->assertSee('Waiting')->assertDontSee('paid as it is')
        ->click('[aria-label="Add Garden Salad"]')->assertSeeIn($summary, 'Garden Salad')
        ->click('button:has-text("Pay now")')->click('button:has-text("Customer pays later")')->assertSee('Saved in Open bills under Budi');
    expect(Bill::firstWhere('guest_name', 'Budi')->orders()->count())->toBe(2);

    // Pays later leaves bill mode; the cashier reopens Budi from Open bills to take the payment.
    $page->assertVisible('internal:role=radiogroup[name="Order type"s]')->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill Takeaway Budi, Unpaid, Rp "i]')
        ->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number')->assertDontSee('This bill was closed on another device.')
        ->assertNoJavaScriptErrors();
    expect(Bill::firstWhere('guest_name', 'Budi')->orders()->pluck('status')->unique()->all())->toBe(['pending']);
});

it('leaves bill mode with a notice when the bill is paid on another device', function () {
    $order = ($this->joko)();

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSee('T3 · Joko · Open bill');
    PaymentService::pay($order->bill->fresh(), $order->lines()->pluck('id')->all(), [], null, 500_000, (string) Str::uuid(), $this->tazrin);

    $page->wait(6)->assertSee('This bill was closed on another device.')->assertSee('Order Summary')->assertNoJavaScriptErrors();
});

it('ignores paid lines in the summary and offers nothing to pay while a QR order waits', function () {
    $first = ($this->joko)();
    $qr = OrderService::place(['type' => 'dine_in', 'table_id' => $first->bill->table_id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1]]], $this->tazrin, (string) Str::uuid());
    $qr->forceFill(['source' => 'qr', 'status' => 'waiting'])->save();
    $first->forceFill(['status' => 'served'])->save();
    PaymentService::pay($first->bill->fresh(), $first->lines()->pluck('id')->all(), [], null, 500_000, (string) Str::uuid(), $this->tazrin);
    $summary = 'aside[aria-label="Order summary"]:visible';

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSeeIn($summary, 'Paid')->assertDontSeeIn($summary, 'Served')
        ->assertSeeIn($summary, 'Nothing to pay yet')->assertSeeIn($summary, 'Accept the new QR order first (Incoming)')
        ->assertScript("[...document.querySelectorAll('aside[aria-label=\"Order summary\"] button')].find((b) => b.textContent.trim() === 'Pay bill').disabled", true);

    $page->assertScript(SUMMARY_TOTAL, 'Rp 0'); // the paid lines and the waiting QR order add nothing

    // Accepted on another device: the summary picks it up and Pay bill pays that line only.
    OrderService::accept($qr->fresh(), $this->tazrin);
    $page->wait(6)->assertDontSeeIn($summary, 'Nothing to pay yet')->assertScript(SUMMARY_TOTAL.' !== "Rp 0"', true)->click('internal:role=button[name="Pay bill"s]')->assertSee('Not served yet')->click('Take payment')->assertSeeIn('[role=dialog]', 'Garden Salad')->assertDontSeeIn('[role=dialog]', 'French Fries')->assertNoJavaScriptErrors();
});
