<?php

use App\Models\Bill;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Table;
use App\Services\BillMath;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

it('prints each guest\'s receipt from the split dialog without leaving it, then all of them at once', function (int $width, int $height) {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Hamdi',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1], ['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1,
            'choice_ids' => MenuItem::firstWhere('name', 'Cheese Burger')->optionGroups->flatMap->choices->take(1)->pluck('id')->all()]]], $tazrin, (string) Str::uuid());
    $frames = "[...document.querySelectorAll('iframe[data-receipt-frame]')].map((f) => new URL(f.src).pathname + new URL(f.src).search).join()";

    $page = visit('/pos')->resize($width, $height)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign French Fries (1 of 1) to Guest 1"s]')->click('internal:role=button[name="Assign Cheese Burger (1 of 1) to Guest 2"s]')
        ->assertDontSee('receipt')
        ->click('internal:role=button[name="Pay Guest 1"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee("Print Guest 1's receipt")->assertDontSee("Print Guest 2's receipt");
    $id = Payment::sole()->id;

    $page->click("button:has-text(\"Print Guest 1's receipt\")")
        ->assertScript($frames, "/payments/{$id}/receipt?print=1")
        ->assertSee('Split bill')
        ->assertAttribute('[aria-label="Assign Cheese Burger (1 of 1) to Guest 2"]', 'aria-pressed', 'true');
    // The Paid badge reprints: a new frame replaces the old one.
    $page->script("void document.querySelector('iframe[data-receipt-frame]').remove()");
    $page->click('[aria-label="Reprint Guest 1\'s receipt"]')
        ->assertScript($frames, "/payments/{$id}/receipt?print=1")
        ->assertAttribute('[aria-label="Assign Cheese Burger (1 of 1) to Guest 2"]', 'aria-pressed', 'true')
        ->assertScript("(() => { const small = [...document.querySelectorAll('[role=dialog] button')].filter((b) => /receipt/.test(b.textContent + b.ariaLabel)).map((b) => b.offsetHeight); return innerWidth >= 1280 || small.every((h) => h >= 40); })()");

    $page->click('internal:role=button[name="Pay Guest 2"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('bill is paid')
        ->assertPresent('a[href="/bills/'.Bill::firstWhere('type', 'dine_in')->id.'/receipts?print=1"]')
        ->assertSee('Print all receipts (2)');
    $page->script('void document.querySelector("iframe[data-receipt-frame]")?.remove()');
    $page->click('[aria-label="Reprint Guest 1\'s receipt"]')->assertScript($frames, "/payments/{$id}/receipt?print=1")->assertSee('bill is paid');

    // One print dialog for the whole bill, one page per share.
    $page->script('void (window.prints = 0, window.print = () => { window.prints++ })'); // the link is an Inertia visit, so the spy stays
    $page->click('a:has-text("Print all receipts (2)")')->assertSee('Back to POS')
        ->assertScript("document.querySelectorAll('article').length", 2)
        ->assertScript("getComputedStyle(document.querySelector('article').parentElement).breakAfter", 'page')
        ->assertScript('new Promise((r) => setTimeout(() => r(window.prints), 1000))', 1)
        ->assertScript('location.search', '')
        ->assertNoJavaScriptErrors();
})->with([[800, 1280], [1440, 960]]);

/** Table T3, bill of Agus: French Fries and a Cheese Burger, ready to be split. */
function agusBill(): Bill
{
    alwaysOpen();
    ShiftService::open($user = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');

    return OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Agus', 'lines' => [
        ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1],
        ['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => $burger->optionGroups->flatMap->choices->take(1)->pluck('id')->all()],
    ]], $user, (string) Str::uuid())->bill;
}

const NO_OVERFLOW = "(() => { const a = document.querySelector('article'); return a.scrollWidth <= a.clientWidth && [...a.querySelectorAll('span, strong, p')].every((e) => e.getBoundingClientRect().right <= a.getBoundingClientRect().right + 0.5); })()";

it('names a split guest, and the name prints on their 58 mm receipt', function (int $width, int $height) {
    $this->seed(DemoSeeder::class);
    Setting::put('paper_width', 58);
    agusBill();
    $long = 'Ñoño 🍜 Hamdi'.str_repeat('W', 27); // 40 UTF-16 units, the input's limit; one unbreakable run
    $openBill = fn ($page) => $page->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment');

    // The 40px control overhangs the caption below it: a tap 5px above its bottom edge must still hit it.
    $bottomHits = fn (string $label) => "(() => { const e = document.querySelector('[aria-label=\"$label\"]'), r = e.getBoundingClientRect(); return e.contains(document.elementFromPoint(r.left + r.width / 2, r.bottom - 5)); })()";

    $page = $openBill(visit('/pos')->resize($width, $height))->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign French Fries (1 of 1) to Guest 1"s]')->click('internal:role=button[name="Assign Cheese Burger (1 of 1) to Guest 2"s]')
        ->assertScript("(() => innerWidth >= 1280 || [...document.querySelectorAll('[aria-label^=\"Rename \"]')].every((b) => b.getBoundingClientRect().height >= 40))()")
        ->assertScript("void (window.payTop = document.querySelector('[aria-label=\"Pay Guest 1\"]').getBoundingClientRect().top) ?? true")
        ->assertScript($bottomHits('Rename Guest 1'))
        ->click('internal:role=button[name="Rename Guest 1"s]')->assertAttribute('internal:label="Guest 1 name"i', 'maxlength', '40')
        ->assertScript($bottomHits('Guest 1 name'))
        // Renaming does not move the Pay button, and Escape cancels the edit only: the dialog and assignments stay.
        ->assertScript("Math.round((document.querySelector('[aria-label=\"Pay Guest 1\"]').getBoundingClientRect().top - window.payTop) * 10) / 10", 0)
        ->fill('internal:label="Guest 1 name"i', 'Qwx')->keys('internal:label="Guest 1 name"i', 'Escape')
        ->assertSee('Split bill')->assertDontSee('Qwx')
        ->assertAttribute('[aria-label="Assign Cheese Burger (1 of 1) to Guest 2"]', 'aria-pressed', 'true')
        ->assertScript("document.activeElement.ariaLabel", 'Rename Guest 1')
        ->click('internal:role=button[name="Rename Guest 1"s]')
        ->fill('internal:label="Guest 1 name"i', 'Hamdi')->keys('internal:label="Guest 1 name"i', 'Enter')
        ->assertScript("document.activeElement.ariaLabel", 'Rename Hamdi')
        ->click('internal:role=button[name="Pay Hamdi"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee("Print Hamdi's receipt");
    $first = Payment::sole();
    expect($first->guest_name)->toBe('Hamdi');

    $page->click('internal:role=button[name="Rename Guest 2"s]')->fill('internal:label="Guest 2 name"i', $long)->keys('internal:label="Guest 2 name"i', 'Enter')
        ->click("internal:role=button[name=\"Pay {$long}\"s]")->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('bill is paid')->assertSee('Print all receipts (2)')
        ->assertScript("(() => { const d = document.querySelector('[role=dialog]'); return d.scrollWidth <= d.clientWidth; })()")
        ->assertNoJavaScriptErrors();

    visit('/orders')->resize($width, $height)->click('[aria-label="Open order '.Order::sole()->number.'"]')->assertSee('Hamdi · Paid with Cash')
        ->assertScript("(() => { const d = document.querySelector('[role=dialog]'), right = d.getBoundingClientRect().right; return [...d.querySelectorAll('dd')].every((e) => e.getBoundingClientRect().right <= right); })()");

    visit("/payments/{$first->id}/receipt")->resize($width, $height)->assertSee('Hamdi (1/2) · bill Agus')->assertScript(NO_OVERFLOW);
    visit('/payments/'.Payment::latest('id')->first()->id.'/receipt')->resize($width, $height)->assertSee("{$long} (2/2) · bill Agus")->assertScript(NO_OVERFLOW);
})->with([[800, 1280], [1440, 960]]);

it('names a guest of an equal split, on the button and on the receipt', function () {
    $this->seed(DemoSeeder::class);
    $bill = agusBill();
    $bill->forceFill(['split_mode' => 'equal', 'split_parts' => 2, 'split_total' => BillMath::quote($bill->orders->flatMap->lines->map(fn ($l) => ['amount' => $l->qty * $l->unit_price, 'discount' => 0, 'takeaway' => false])->all(), null, 0,
        (int) Setting::get('tax_rate'), (int) Setting::get('service_rate'), (int) Setting::get('rounding'))['total']])->save();

    visit('/pos')->resize(800, 1280)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name=/^Pay (bill|now)/]')->click('Take payment')
        ->click('internal:role=button[name="Rename Guest 1"s]')->fill('internal:label="Guest 1 name"i', 'Hamdi')->keys('internal:label="Guest 1 name"i', 'Enter')
        ->click('internal:role=button[name="Pay Hamdi"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee("Print Hamdi's receipt")->assertSee('Paid with Cash');

    visit('/payments/'.Payment::sole()->id.'/receipt')->assertSee('Hamdi (1/2) · bill Agus')->assertSee('Equal share 1 of 2');
});
