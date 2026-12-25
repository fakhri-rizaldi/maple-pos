<?php

use App\Models\Ingredient;
use App\Models\Table;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

// User requests (25 Dec): KDS header row on tablets, no auto-focus or iPhone zoom on guest sheets, QR menu search.

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

function guestMenu()
{
    return visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(375, 812)->assertSee('Garden Salad');
}

// The sheet itself holds the focus, so no phone keyboard opens and Tab and Escape still work from inside it.
const SHEET_FOCUSED = 'document.activeElement?.getAttribute("role") === "dialog"';

it('keeps the order type tabs on the same row as the kitchen header buttons on a tablet', function (int $width, int $height) {
    // A shared ingredient (cooking oil) adds the Replace button, as in a real kitchen.
    Ingredient::firstOrFail()->forceFill(['shared_batch_qty' => 1, 'stock_qty' => 10])->save();
    actingAsDemo('budi');

    visit('/kitchen')->resize($width, $height)->assertSee('Kitchen Display')
        ->assertScript('(() => { const mid = (e) => { const r = e.getBoundingClientRect(); return r.top + r.height / 2; }, tabs = document.querySelector("header [aria-label=\"Order type\"]"), waste = [...document.querySelectorAll("header button")].find((b) => b.textContent === "Log waste"); return Math.abs(mid(tabs) - mid(waste)); })() <= 4')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertNoJavaScriptErrors()->screenshot(false, "ux-kds-$width");
})->with([[1024, 768], [800, 1280], [744, 1133]]);

it('does not focus a field when a guest sheet opens', function () {
    guestMenu()->click('#app p:text-is("Garden Salad")')->assertSee('Note (optional)')->wait(0.6)
        ->assertScript(SHEET_FOCUSED)
        ->click('[role=dialog] button:has-text("Add ·")')->click('button:has-text("Cart · 1")')->assertSee('Your order')->wait(0.6)
        ->assertScript(SHEET_FOCUSED)
        ->assertNoJavaScriptErrors();
});

it('does not focus a field when the POS item sheet opens', function () {
    visit('/pos')->resize(1024, 768)->click('p:has-text("Iced Orange")')->assertSee('Temperature')->wait(0.6)
        ->assertScript(SHEET_FOCUSED)
        ->assertNoJavaScriptErrors();
});

it('keeps guest fields at 16px on a phone so iOS does not zoom', function () {
    $size = fn (string $selector) => "parseFloat(getComputedStyle(document.querySelector('$selector')).fontSize) >= 16";

    guestMenu()->click('#app p:text-is("Garden Salad")')->assertScript($size('[role=dialog] textarea'))
        ->click('[role=dialog] button:has-text("Add ·")')->click('button:has-text("Cart · 1")')
        ->assertScript($size('[role=dialog] input[autocomplete=name]'))
        ->assertScript($size('[role=dialog] input[type=tel]'))
        ->keys('[role=dialog]', 'Escape')->assertScript($size('input[type=search]'));
});

it('searches the QR menu on the phone without asking the server', function () {
    $page = guestMenu();
    $page->wait(1)->script('performance.clearResourceTimings()');
    $names = '[...document.querySelectorAll("#app section p.text-body-strong")].map((p) => p.textContent)';

    $page->fill('[aria-label="Search the menu"]', 'SÁL')->wait(0.6)
        ->assertScript("$names.join()", 'Garden Salad')->screenshot(false, 'ux-menu-search-375')
        ->assertScript('performance.getEntriesByType("resource").filter((e) => ["fetch", "xmlhttprequest"].includes(e.initiatorType)).length', 0)
        ->assertScript('document.querySelector("[aria-label=\"Clear search\"]").getBoundingClientRect().height >= 39.5 && document.querySelector("[aria-label=\"Clear search\"]").getBoundingClientRect().width >= 39.5')
        ->click('[aria-label="Clear search"]')->wait(0.6)
        ->assertScript("$names.length > 1 && $names.includes('French Fries')")
        ->fill('[aria-label="Search the menu"]', 'zzzz')->wait(0.6)
        ->assertSee('No menu matches “zzzz”')
        ->assertNoJavaScriptErrors()
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});
