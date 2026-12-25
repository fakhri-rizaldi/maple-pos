<?php

use App\Models\Bill;
use App\Models\BillFeedback;
use App\Models\ItemRating;
use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** True when the element is wholly inside the viewport. */
function inView(string $selector): string
{
    return "(() => { const r = document.querySelector('$selector').getBoundingClientRect(); return r.top >= 0 && r.left >= 0 && r.bottom <= innerHeight && r.right <= innerWidth; })()";
}

/** True when every summary button whose text matches $pattern (at least one) is wholly in view. */
function buttonsInView(string $pattern): string
{
    return "(() => { const b = [...document.querySelectorAll('aside[aria-label=\"Order summary\"] button')].filter((b) => /$pattern/.test(b.textContent)); return b.length > 0 && b.every((b) => { const r = b.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight && r.right <= innerWidth; }); })()";
}

// Menu and the shown summary (bill mode keeps the new order's one hidden) side by side: both in view, the summary to the right of the menu's cards.
const SIDE_BY_SIDE = <<<'JS'
(() => { const s = [...document.querySelectorAll('aside[aria-label="Order summary"]')].find((a) => a.getClientRects().length).getBoundingClientRect(), c = document.querySelector('[aria-label^="Add "]').closest('.shadow-e1').getBoundingClientRect();
    return s.top >= 0 && s.bottom <= innerHeight && s.right <= innerWidth && c.right <= s.left && c.top < innerHeight; })()
JS;
// At least two cards on the first row of the grid.
const TWO_PER_ROW = "(() => { const t = [...document.querySelectorAll('[aria-label^=\"Add \"]')].map((b) => Math.round(b.getBoundingClientRect().top)); return t.filter((y) => y === t[0]).length >= 2; })()";
// The three panel buttons share one row.
const TOOLBAR_ROW = "new Set(['Open bills', 'Ready', 'Incoming'].map((t) => Math.round([...document.querySelectorAll('main button')].find((b) => b.textContent.trim().startsWith(t)).getBoundingClientRect().top))).size === 1";

// Resolves once no CSS transition runs (the sidebar rail animates its width after a resize).
// Infinite ones (the Incoming chip's pulse) never end, so they are not waited for.
const SETTLED = 'new Promise((done) => { const f = () => (document.getAnimations().some((a) => a.effect.getTiming().iterations !== Infinity) ? requestAnimationFrame(f) : done(true)); requestAnimationFrame(f); })';

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $this->tazrin = actingAsDemo('tazrin');
    $this->shift = fn () => ShiftService::open($this->tazrin, 500_000, (string) Str::uuid());
});

it('shows menu and Order Summary side by side on a tablet', function (int $width, int $height) {
    ($this->shift)();
    $size = "{$width}x{$height}";
    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')->assertScript(SIDE_BY_SIDE)->assertScript(TWO_PER_ROW)->assertScript(TOOLBAR_ROW)
        ->click('[aria-label="Add French Fries"]')
        // Wherever the tap scrolled the menu to, the sticky summary keeps the new line and Send in view.
        ->assertScript(inView('[aria-label="Quantity of French Fries"]'))
        ->assertScript(buttonsInView('Send to kitchen'))
        ->screenshot(false, "tablet-pos-$size")
        ->click('internal:role=radio[name="Takeaway"s]')->assertSee('Pay now')
        ->assertScript(buttonsInView('Pay now'))
        ->assertNoJavaScriptErrors();
})->with([[1024, 768]]);

// The order bar, then the Order Summary in a drawer (744-1023) or a bottom sheet (phone); the menu keeps the full width.
const SUMMARY_SHOWN = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].some((a) => a.getClientRects().length > 0)";

it('keeps the Order Summary behind an order bar and opens it as a drawer below 1024', function (int $width, int $height) {
    ($this->shift)();
    $page = visit('/pos')->resize($width, $height)->assertScript(SETTLED)->assertMissing('[aria-label="Order"]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')->assertScript(TWO_PER_ROW)->assertScript(TOOLBAR_ROW)
        ->click('[aria-label="Add French Fries"]')
        ->assertPresent('[aria-label="Order"]')->assertSeeIn('[aria-label="Order"]', '1 item · Rp')->assertScript(SUMMARY_SHOWN, false)
        ->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)
        ->assertScript(SUMMARY_SHOWN)->assertScript(buttonsInView('Send to kitchen'))->assertScript(inView('[aria-label="Quantity of French Fries"]'))
        ->assertScript("document.querySelector('[data-slot=sheet-content]').getBoundingClientRect().".($width < 744 ? 'top > 0' : 'left > 0'))
        ->screenshot(false, "order-drawer-{$width}x{$height}")
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T1 ·"i]')->fill('internal:label="Guest name"i', 'Dimas')
        ->click('[aria-label="Close order"]')->assertScript(SETTLED)->assertScript(SUMMARY_SHOWN, false)->assertPresent('[aria-label="Order"]')
        // The poll (5s) and closing keep the cart and the guest fields.
        ->wait(6)->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)->assertValue('internal:label="Guest name"i', 'Dimas')->assertPresent('[aria-label="Quantity of French Fries"]')
        ->click('button:has-text("Send to kitchen")')->assertScript(SETTLED)
        ->assertScript(SUMMARY_SHOWN, false)->assertMissing('[aria-label="Order"]')->assertNoJavaScriptErrors();
})->with([[375, 812], [744, 1133], [800, 1280]]);

it('shows a quantity badge on the menu card while its item is in the cart', function () {
    ($this->shift)();
    $badge = "(() => document.querySelector('[aria-label=\"Add French Fries\"]').closest('.shadow-e1').querySelector('[data-fidelity-hide]')?.textContent.replace(' in order', ''))()";
    $page = visit('/pos')->resize(1440, 900)->assertScript(SETTLED)->assertScript($badge, null)
        ->click('[aria-label="Add French Fries"]')->click('[aria-label="Add French Fries"]')->assertScript($badge, '2×')
        // The badge sits clear of the favourite heart.
        ->assertScript("(() => { const c = document.querySelector('[aria-label=\"Add French Fries\"]').closest('.shadow-e1'), b = c.querySelector('[data-fidelity-hide]').getBoundingClientRect(), h = c.querySelector('[aria-label^=\"Favourite\"]').getBoundingClientRect(); return b.right <= h.left || b.bottom <= h.top; })()")
        ->click('button:has-text("Clear")')->assertScript($badge, null)->assertNoJavaScriptErrors();
});

/** Count of cart rows named Cheese Burger inside $root. */
function burgerRows(string $root): string
{
    return "(() => [...document.querySelectorAll('$root *')].filter((e) => !e.children.length && e.textContent.trim() === 'Cheese Burger').length)()";
}

it('merges an identical item with options into one line and keeps a different note separate', function () {
    ($this->shift)();
    $add = fn ($p) => $p->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] :text-is("Extra cheese")');
    $page = visit('/pos')->resize(800, 1280)->assertScript(SETTLED);
    foreach ([1, 2] as $_) {
        $add($page)->click('[role=dialog] button:has-text("Add ·")');
    }
    $page->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)->assertScript(burgerRows('[data-slot=sheet-content]'), 1)->assertScript("document.querySelector('[aria-label=\"Quantity of Cheese Burger\"]') !== null");
    $page->click('[aria-label="Close order"]')->assertScript(SETTLED);
    $add($page)->fill('[role=dialog] textarea', 'no onion')->click('[role=dialog] button:has-text("Add ·")')
        ->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)->assertScript(burgerRows('[data-slot=sheet-content]'), 2)
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

// Pest browser cannot emulate prefers-reduced-motion, so the guard is checked in the class: the pulse only exists behind motion-safe.
it('pulses a tapped menu card only behind motion-safe', function () {
    ($this->shift)();
    visit('/pos')->resize(1440, 900)->assertScript(SETTLED)->click('[aria-label="Add French Fries"]')
        ->assertScript("document.getAnimations().some((a) => a.animationName === 'card-pulse') || document.querySelector('[aria-label=\"Add French Fries\"]').closest('.shadow-e1').className.includes('motion-safe:animate-')")
        ->assertScript("![...document.querySelectorAll('.shadow-e1')].some((c) => c.className.split(' ').some((k) => k.startsWith('animate-[card-pulse')))")
        ->assertNoJavaScriptErrors();
});

it('shows the Order Summary inline at 1024 and 1440 without an order bar', function (int $width, int $height, int $summary) {
    ($this->shift)();
    visit('/pos')->resize($width, $height)->assertScript(SETTLED)->click('[aria-label="Add French Fries"]')->assertMissing('[aria-label="Order"]')
        ->assertScript("Math.round(document.querySelector('aside[aria-label=\"Order summary\"]').getBoundingClientRect().width) === {$summary}")
        ->assertNoJavaScriptErrors();
})->with([[1024, 768, 340], [1440, 900, 380]]);

it('opens a loaded bill in the drawer below 1024', function (int $width, int $height) {
    ($this->shift)();
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')->assertScript(SETTLED)
        ->assertSee('Already ordered')->assertScript(SUMMARY_SHOWN)->assertScript(inView('section[aria-label="Already ordered"] h3'))->assertScript(buttonsInView('Pay bill'))
        ->assertSeeIn('[data-slot=sheet-content]', 'T3 · Joko · Open bill')
        ->screenshot(false, "order-drawer-bill-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[390, 844], [800, 1280]]);

it('shows a loaded bill beside the menu on a tablet', function (int $width, int $height) {
    ($this->shift)();
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSee('Already ordered')->assertScript(inView('section[aria-label="Already ordered"] h3'))->assertScript(SIDE_BY_SIDE)
        ->screenshot(false, "tablet-bill-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[1024, 768]]);

it('keeps Send in view when the summary is at its tallest', function (int $width, int $height, bool $overflows) {
    // No shift (banner shown), dine-in table/guest/phone fields, and more lines than fit: only the lines region scrolls.
    $page = visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->click('[role=dialog] button:has-text("Cancel")')->assertSee('No shift is open');
    foreach (['French Fries', 'Garden Salad', 'Strawberry Cupcake', 'Chicken Biryani', 'Margherita Pizza'] as $name) {
        $page->click("[aria-label=\"Add $name\"]");
    }
    $page->assertScript('(scrollTo(0, 0), true)')->assertScript(buttonsInView('Send to kitchen'))->assertScript(SIDE_BY_SIDE)
        // Nothing spills out of the summary: it fits, or (short screens) scrolls itself under the pinned buttons; the lines region scrolls too.
        ->assertScript("(() => { const a = [...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].find((a) => a.getClientRects().length); return a.scrollHeight <= Math.ceil(a.clientHeight) || getComputedStyle(a).overflowY === 'auto'; })()")
        ->assertScript("(() => { const l = document.querySelector('[aria-label=\"Quantity of French Fries\"]').closest('.overflow-y-auto'); return l.clientHeight > 0 && l.scrollHeight > l.clientHeight; })()", $overflows)
        ->screenshot(false, "tablet-tallest-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[1024, 768, true], [1024, 600, true]]);

it('keeps Send in view in the drawer when the summary is at its tallest', function (int $width, int $height) {
    $page = visit('/pos')->resize($width, $height)->assertScript(SETTLED)->click('[role=dialog] button:has-text("Cancel")');
    foreach (['French Fries', 'Garden Salad', 'Strawberry Cupcake', 'Chicken Biryani', 'Margherita Pizza'] as $name) {
        $page->click("[aria-label=\"Add $name\"]");
    }
    $page->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)->assertSee('No shift is open')->assertScript(buttonsInView('Send to kitchen'))
        ->assertScript("(() => { const a = document.querySelector('aside[aria-label=\"Order summary\"]'), r = document.querySelector('[data-slot=sheet-content]').getBoundingClientRect(); return a.getBoundingClientRect().bottom <= innerHeight && r.bottom <= innerHeight && (a.scrollHeight <= Math.ceil(a.clientHeight) || getComputedStyle(a).overflowY === 'auto'); })()")
        ->screenshot(false, "drawer-tallest-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 600], [375, 812]]);

// The open dialog keeps at least 16px to both viewport edges.
const DIALOG_MARGIN = "(() => { const r = [...document.querySelectorAll('[role=dialog]')].pop().getBoundingClientRect(); return r.left >= 16 && innerWidth - r.right >= 16; })()";

it('keeps a margin around the payment and split dialogs on a tablet', function (int $width, int $height) {
    ($this->shift)();
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [
        ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2, 'choice_ids' => []],
        ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1, 'choice_ids' => []]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->assertSee('Payment method')->assertScript(DIALOG_MARGIN)->screenshot(false, "tablet-payment-{$width}x{$height}")
        ->click('internal:role=switch[name="Split bill"i]')->assertSee('Assign to guest')->assertScript(DIALOG_MARGIN)->screenshot(false, "tablet-split-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

// Visible buttons, tabs, radios and inputs on the POS surfaces (page content, dialogs, sheets) under 40px, listed as "label heightxwidth".
// A switch is measured by its row (label + control), which is its hit area; checkboxes keep their size.
const SMALL_TARGETS = <<<'JS'
(() => [...document.querySelectorAll('main button, main [role=tab], main input:not([type=hidden]), [role=dialog] button, [role=dialog] [role=tab], [role=dialog] [role=radio], [role=dialog] input:not([type=hidden])')]
    .filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[aria-hidden=true]') && !e.closest('[data-aria-hidden]') && !e.matches('[role=checkbox]'); })
    .filter((e) => { const r = (e.matches('[role=switch]') ? e.parentElement : e).getBoundingClientRect(); return r.height < 39.5 || (!e.textContent.trim() && e.tagName === 'BUTTON' && !e.matches('[role=switch]') && r.width < 39.5); })
    .map((e) => (e.getAttribute('aria-label') || e.textContent.trim().slice(0, 20) || e.type) + ' ' + Math.round(e.getBoundingClientRect().height) + 'x' + Math.round(e.getBoundingClientRect().width)).join('|'))()
JS;

it('gives every POS control a 40px touch target on a tablet', function (int $width, int $height) {
    $fries = MenuItem::firstWhere('name', 'French Fries')->id;
    $dine = fn (string $table, string $guest) => ['type' => 'dine_in', 'table_id' => Table::firstWhere('name', $table)->id, 'guest_name' => $guest, 'lines' => [['menu_item_id' => $fries, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1, 'choice_ids' => []]]];
    $none = fn ($p) => $p->assertScript(SMALL_TARGETS, '');
    $page = visit('/pos')->resize($width, $height)->assertScript(SETTLED);
    // Start shift dialog.
    $page->click('[role=dialog] button:has-text("Cancel")');
    $page->click('button:has-text("Start shift")')->assertSee('Opening cash');
    $none($page)->keys('[role=dialog][data-state=open]', 'Escape');

    ($this->shift)();
    OrderService::place($dine('T4', 'Rina'), null, (string) Str::uuid()); // a guest order, waiting to be accepted
    $ready = OrderService::place($dine('T5', 'Budi'), $this->tazrin, (string) Str::uuid());
    OrderService::advance($ready, 'cooking', $this->tazrin);
    OrderService::advance($ready, 'ready', $this->tazrin);

    $page->navigate('/pos')->assertSee('Open bills')->assertScript(SETTLED);
    // Below 1024 the summary is in the drawer: open it to look, close it to reach the menu again.
    $drawer = fn ($open) => $width < 1024 ? $page->click($open ? '[aria-label="Order"] button:has-text("View order")' : '[aria-label="Close order"]')->assertScript(SETTLED) : $page;
    $none($page)->click('[aria-label="Add French Fries"]')->click('[aria-label="Add Garden Salad"]');
    $drawer(true);
    $none($page)->assertScript(inView('[aria-label="Quantity of French Fries"]'));
    $drawer(false);
    // The pick sheet (options + quantity), then the takeaway cart.
    $none($page)->click('[aria-label="Add Iced Orange"]')->assertSee('Quantity');
    $none($page)->click('[role=dialog] button:has-text("Iced")')->click('[role=dialog] button:has-text("Add ·")');
    $drawer(true);
    $none($page)->click('internal:role=radio[name="Takeaway"s]')->assertSee('Pay now');
    $drawer(false);
    $none($page)->click('button:has-text("Incoming")')->assertSee('Rina · first order');
    $none($page)->click('[role=dialog][data-state=open] [aria-label="Close"]')->assertScript(SETTLED)->click('button:has-text("Ready")')->assertSee('Mark as served');
    $none($page)->click('[role=dialog][data-state=open] [aria-label="Close"]')->assertScript(SETTLED)->click('button:has-text("Open bills")')->assertSee('Budi');
    $none($page)->click('[aria-label^="Open bill "]');
    $none($page)->click('internal:role=button[name="Pay bill"s]')->click('Take payment')->assertSee('Payment method');
    $none($page)->click('internal:role=switch[name="Split bill"i]')->assertSee('Assign to guest');
    $none($page)->click('internal:role=button[name="Assign French Fries (1 of 2) to Guest 1"s]')->click('internal:role=button[name="Assign French Fries (2 of 2) to Guest 1"s]')->click('internal:role=button[name="Assign Garden Salad (1 of 1) to Guest 2"s]')
        ->click('internal:role=button[name="Pay Guest 1"s]')->assertSee('Pay Guest 1');
    $none($page)->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('gives the pickup dialog and the receipt a 40px touch target on a tablet', function (int $width, int $height) {
    ($this->shift)();
    $page = visit('/pos')->resize($width, $height)->assertScript(SETTLED)->click('[aria-label="Add French Fries"]');
    $width < 1024 && $page->click('[aria-label="Order"] button:has-text("View order")');
    $page->click('internal:role=radio[name="Takeaway"s]')
        ->fill('internal:label="Name for pickup"i', 'Dimas')->click('button:has-text("Pay now")')->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number');
    $page->assertScript(SMALL_TARGETS, '');
    $page->navigate('/payments/'.Payment::firstOrFail()->id.'/receipt')->assertSee('Back to POS')->assertScript(SMALL_TARGETS, '')->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('keeps the 40px Add button and price inside a rated menu card', function (int $width, int $height) {
    ($this->shift)();
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    foreach ([4, 5, 5] as $stars) { // the card shows a rating from 3 ratings
        $o = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]]], $this->tazrin, (string) Str::uuid());
        PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->tazrin);
        ItemRating::create(['bill_feedback_id' => BillFeedback::forBill($o->bill->fresh())->id, 'menu_item_id' => $burger->id, 'stars' => $stars]);
    }
    visit('/pos')->resize($width, $height)->assertScript(SETTLED)->assertSee('(3)')
        ->assertScript("(() => { const b = document.querySelector('[aria-label=\"Add Cheese Burger\"]'), c = b.closest('.shadow-e1'), p = c.querySelector('.text-price'); return b.getBoundingClientRect().bottom <= c.getBoundingClientRect().bottom && p.getBoundingClientRect().bottom <= c.getBoundingClientRect().bottom && b.getBoundingClientRect().height >= 40; })()")
        ->assertNoJavaScriptErrors();
})->with([[800, 1280], [375, 812]]);

it('shows the no-shift banner and a way to start one with an empty cart below 1024', function () {
    visit('/pos')->resize(800, 1280)->assertScript(SETTLED)->click('[role=dialog] button:has-text("Cancel")')
        ->assertSee('No shift is open')->assertMissing('[aria-label="Order"]')->assertScript("document.querySelectorAll('main button').length > 0 && [...document.querySelectorAll('button')].filter((b) => b.textContent.includes('Start shift')).length === 1")
        ->click('button:has-text("Start shift")')->assertSee('Opening cash')->assertNoJavaScriptErrors();
});

// True when the order bar's left edge sits on the sidebar card's right edge.
const BAR_AT_SIDEBAR = "Math.abs(document.querySelector('[aria-label=\"Order\"]').getBoundingClientRect().left - document.querySelector('[data-sidebar=\"sidebar\"]').getBoundingClientRect().right) < 1";

// Tablets start with the icon rail, so the first state is collapsed.
it('starts the order bar at the sidebar card, expanded or collapsed', function () {
    ($this->shift)();
    visit('/pos')->resize(800, 1280)->assertScript(SETTLED)->click('[aria-label="Add French Fries"]')->assertScript(SETTLED)->assertScript(BAR_AT_SIDEBAR)
        ->click('[aria-label="Expand sidebar"]')->assertScript(SETTLED)->assertScript(BAR_AT_SIDEBAR)
        ->click('[aria-label="Collapse sidebar"]')->assertScript(SETTLED)->assertScript(BAR_AT_SIDEBAR)->assertNoJavaScriptErrors();
});

it('adds to an unpaid takeaway from the drawer', function () {
    ($this->shift)();
    OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize(800, 1280)->assertScript(SETTLED)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill Takeaway Budi, Unpaid, Rp "i]')->assertScript(SETTLED)
        ->assertScript(SUMMARY_SHOWN)->click('[aria-label="Close order"]')->assertScript(SETTLED)->assertScript(SUMMARY_SHOWN, false)
        ->assertSeeIn('[aria-label="Order"]', 'Takeaway Budi · 2 items')
        ->click('[aria-label="Add Garden Salad"]')->assertSeeIn('[aria-label="Order"]', '3 items')
        ->click('[aria-label="Order"] button:has-text("View order")')->assertScript(SETTLED)->click('button:has-text("Pay now")')->click('button:has-text("Customer pays later")')->assertSee('Saved in Open bills under Budi')->assertNoJavaScriptErrors();

    expect(Bill::firstWhere('guest_name', 'Budi')->orders()->count())->toBe(2);
});

it('puts each count inside its button, all three alike and pressable', function (int $width, int $height) {
    ($this->shift)();
    $fries = MenuItem::firstWhere('name', 'French Fries')->id;
    $place = fn (string $table, $by) => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', $table)->id, 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => $fries, 'qty' => 1, 'choice_ids' => []]]], $by, (string) Str::uuid());
    $ready = $place('T1', $this->tazrin);
    $place('T2', $this->tazrin);
    OrderService::advance($ready, 'cooking', $this->tazrin);
    OrderService::advance($ready, 'ready', $this->tazrin);
    foreach (['T3', 'T4', 'T5'] as $table) {
        $place($table, null); // a guest's QR order, waiting to be accepted
    }

    $buttons = "[...document.querySelectorAll('[data-pos-toolbar] button')]";
    $chip = fn (string $label) => "document.querySelector('[data-pos-toolbar] [aria-label=\"$label\"]').className";
    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->assertPresent('button:has-text("Open bills") [aria-label="2 open bills"]')
        ->assertPresent('button:has-text("Ready") [aria-label="1 ready"]')
        ->assertPresent('button:has-text("Incoming") [aria-label="3 incoming"]')
        ->assertScript("new Set($buttons.map((b) => b.className)).size", 1)
        ->assertScript("$buttons.some((b) => b.classList.contains('bg-primary'))", false)
        ->assertScript("new Set($buttons.map((b) => Math.round(b.getBoundingClientRect().top))).size", 1)
        ->assertScript("innerWidth >= 1280 || $buttons.every((b) => b.getBoundingClientRect().height >= 39.5)")
        // Pest browser cannot emulate prefers-reduced-motion, so the guard is checked in the class.
        ->assertScript($chip('3 incoming').".includes('motion-safe:animate-pulse')")
        ->assertScript($chip('1 ready').".includes('animate-')", false)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->screenshot(false, "pos-toolbar-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[375, 812], [744, 1024], [800, 1280], [1024, 768], [1440, 900]]);
