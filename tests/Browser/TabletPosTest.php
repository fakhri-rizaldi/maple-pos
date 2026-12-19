<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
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
const TOOLBAR_ROW = "new Set(['Open bills', 'Ready', 'Incoming'].map((t) => Math.round([...document.querySelectorAll('main button')].find((b) => b.textContent.trim() === t).getBoundingClientRect().top))).size === 1";

// Resolves once no CSS transition runs (the sidebar rail animates its width after a resize).
const SETTLED = 'new Promise((done) => { const f = () => (document.getAnimations().length ? requestAnimationFrame(f) : done(true)); requestAnimationFrame(f); })';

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
        ->click('internal:role=button[name="Takeaway"s]')->assertSee('Pay now')
        ->assertScript(buttonsInView('Hold|Pay now'))
        ->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('shows a loaded bill beside the menu on a tablet', function (int $width, int $height) {
    ($this->shift)();
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize($width, $height)->assertScript(SETTLED)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSee('Already ordered')->assertScript(inView('section[aria-label="Already ordered"] h3'))->assertScript(SIDE_BY_SIDE)
        ->screenshot(false, "tablet-bill-{$width}x{$height}")
        ->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('scrolls a loaded bill into view on a phone', function () {
    ($this->shift)();
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    visit('/pos')->resize(390, 844)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertSee('Already ordered')->assertScript("document.querySelector('section[aria-label=\"Already ordered\"] h3').getBoundingClientRect().top < innerHeight")
        ->assertNoJavaScriptErrors();
});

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
})->with([[1024, 768, true], [744, 1133, true], [1024, 600, true], [800, 600, true]]);

// The open dialog keeps at least 16px to both viewport edges.
const DIALOG_MARGIN = "(() => { const r = document.querySelector('[role=dialog]').getBoundingClientRect(); return r.left >= 16 && innerWidth - r.right >= 16; })()";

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
