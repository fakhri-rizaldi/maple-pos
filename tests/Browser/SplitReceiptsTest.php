<?php

use App\Models\Bill;
use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Table;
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
