<?php

use App\Models\Bill;
use App\Models\MenuDiscount;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Table;
use App\Services\BillMath;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

const ALL_DAYS = [1, 2, 3, 4, 5, 6, 7];

/** Priced menu item (Food category) with a promo on it. */
function promoted(string $name, int $price, string $type, int $value, string $promo = 'Happy hour'): MenuItem
{
    $item = tap(dish($name, []))->update(['price' => $price]);
    MenuDiscount::create(['name' => $promo, 'type' => $type, 'value' => $value, 'days' => ALL_DAYS])->items()->attach($item->id);

    return $item;
}

const CARD = "document.querySelector('[aria-label=\"Add %s\"]').closest('.shadow-e1')";

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $this->t4 = Table::firstWhere('name', 'T4');
});

it('shows the promo on the POS card and cart and sends the promo price to the bill', function () {
    promoted('Iced Tea', 12_000, 'percent', 20);

    $page = visit('/pos')->resize(1440, 960)
        ->assertScript(sprintf(CARD, 'Iced Tea').".querySelector('s').textContent.includes('12.000')")
        ->assertScript(sprintf(CARD, 'Iced Tea').'.textContent.includes("Rp 9.600")')
        ->assertScript(sprintf(CARD, 'Iced Tea').'.textContent.includes("Happy hour")')
        ->click('[aria-label="Add Iced Tea"]');
    // Iced Tea has no options, so Add puts the line straight into the cart.
    $page->assertScript("document.querySelector('aside[aria-label=\"Order summary\"]').textContent.includes('Rp 9.600')")
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T5 · Main hall"s]')->fill('internal:label="Guest name"i', 'Rina')->click('Send to kitchen')
        ->assertSee('Add menu items to start an order.')
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')
        ->assertSeeIn('section[aria-label="Already ordered"]', 'Rp 9.600')->assertNoJavaScriptErrors();

    expect(OrderLine::where('name', 'Iced Tea')->sole()->discount_amount)->toBe(2400);
});

it('shows no struck price on any card without a promo', function () {
    $page = visit('/pos')->resize(1440, 960)->assertScript("document.querySelectorAll('.shadow-e1 s').length === 0");
    $page->navigate("/t/{$this->t4->qr_token}")->resize(390, 844)->assertScript("document.querySelectorAll('.shadow-e1 s').length === 0")->assertNoJavaScriptErrors();
});

it('gives the guest cart the same rupiah the server charges, and My orders shows it', function () {
    promoted('Iced Tea', 12_000, 'percent', 20);
    // 12.345 at 33% is 4.073,85: the floor must match the server. Burger + Extra cheese is 40.000 with Rp 7.000 off per unit.
    promoted('Odd Juice', 12_345, 'percent', 33, 'Odd deal');
    MenuDiscount::create(['name' => 'Burger Rp', 'type' => 'amount', 'value' => 7000, 'days' => ALL_DAYS])->items()->attach(MenuItem::firstWhere('name', 'Cheese Burger')->id);

    $phone = visit("/t/{$this->t4->qr_token}")->resize(390, 844)
        ->assertScript(sprintf(CARD, 'Iced Tea').".querySelector('s').textContent.includes('12.000')")
        ->assertScript(sprintf(CARD, 'Iced Tea').'.textContent.includes("Rp 9.600") && '.sprintf(CARD, 'Iced Tea').'.textContent.includes("Happy hour")')
        ->click('[aria-label="Add Iced Tea"]');
    $phone->click('[role=dialog] button:has-text("Add ·")')
        ->click('[aria-label="Add Odd Juice"]')->click('[role=dialog] button:has-text("Add ·")')
        ->click('[aria-label="Add Cheese Burger"]')->click('Extra cheese')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 3")')
        // 9.600 + (12.345 - 4.073) + (40.000 - 7.000)
        ->assertSeeIn('[role=dialog]', 'Rp 50.872')
        ->fill('internal:label="Your name"i', 'Rina')->click('Send order')->assertSee('waiting to be accepted');

    $order = Order::firstWhere('ordered_by', 'Rina');
    expect($order->lines->sum(fn ($l) => $l->qty * $l->unit_price - $l->discount_amount))->toBe(50_872);

    OrderService::accept($order, $this->tazrin);
    $phone->navigate("/t/{$this->t4->qr_token}")->assertSee('Rp 9.600')->assertSee('Rp 8.272')->assertSee('Rp 33.000')->assertNoJavaScriptErrors();
});

it('previews a split guest\'s promo share as the server charges it', function () {
    $tea = promoted('Iced Tea', 12_000, 'percent', 20);
    OrderService::place(['type' => 'dine_in', 'table_id' => $this->t4->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => $tea->id, 'qty' => 3, 'choice_ids' => []]]], $this->tazrin, (string) Str::uuid());
    // One of three units: 12.000 less floor(7.200 / 3) = 2.400, then the demo's 10% tax.
    $due = BillMath::quote([['amount' => 12_000, 'discount' => 2_400]], null, 0, 10, 0, 100)['total'];

    visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign Iced Tea (1 of 3) to Guest 1"s]')
        ->click('internal:role=button[name="Pay Guest 1"s]')->assertSee('Rp '.number_format($due, 0, ',', '.'))
        ->click('Exact')->click('button:has-text("Confirm")')->assertSee('Paid · Cash')->assertNoJavaScriptErrors();

    expect(Payment::sole()->total)->toBe($due)->and(Bill::count())->toBe(1);
});

it('keeps the promo label inside the card on a tablet', function (int $width, int $height) {
    promoted('Iced Tea', 12_000, 'percent', 20, 'Happy hour every weekday afternoon');

    visit('/pos')->resize($width, $height)
        ->assertScript('(() => { const c = '.sprintf(CARD, 'Iced Tea').', b = c.querySelector("[data-slot=badge]"), r = c.getBoundingClientRect(), x = b.getBoundingClientRect(); return x.left >= r.left && x.right <= r.right && x.top >= r.top && x.bottom <= r.bottom && c.scrollHeight <= c.clientHeight && !!c.querySelector("[aria-label^=Add]"); })()')
        ->assertScript('(() => { const c = '.sprintf(CARD, 'Iced Tea').', p = c.querySelector(".text-price").getBoundingClientRect(), r = c.getBoundingClientRect(); return p.bottom <= r.bottom && p.top >= r.top; })()')
        ->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('picks up a promo that starts after the POS page loaded, in the card and in a cart line', function () {
    $tea = tap(dish('Iced Tea', []))->update(['price' => 12_000]);

    $page = visit('/pos')->resize(1440, 960)->assertScript(sprintf(CARD, 'Iced Tea').".querySelector('s') === null")
        ->click('[aria-label="Add Iced Tea"]')
        ->assertScript("document.querySelector('aside[aria-label=\"Order summary\"]').textContent.includes('Rp 12.000') && !document.querySelector('aside[aria-label=\"Order summary\"] s')");

    // The happy hour begins while the page is open; the 5s poll reloads the live props.
    MenuDiscount::create(['name' => 'Happy hour', 'type' => 'percent', 'value' => 20, 'days' => ALL_DAYS])->items()->attach($tea->id);
    $page->wait(7)
        ->assertScript(sprintf(CARD, 'Iced Tea').".querySelector('s').textContent.includes('12.000')")
        ->assertScript("document.querySelector('aside[aria-label=\"Order summary\"]').textContent.includes('Rp 9.600')")
        ->assertNoJavaScriptErrors();
});
