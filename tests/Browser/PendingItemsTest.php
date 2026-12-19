<?php

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $this->place = fn (string $item, int $qty) => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', $item)->id, 'qty' => $qty]]], $this->tazrin, (string) Str::uuid());
});

/** JS: the text of the visible Order Summary. */
const SUMMARY_TEXT = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].find((a) => a.offsetParent).textContent";

function openJoko()
{
    return visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]');
}

it('takes one off and removes pending lines; a started order has no such buttons', function () {
    $fries = ($this->place)('French Fries', 2);
    $salad = ($this->place)('Garden Salad', 1);
    OrderService::advance($salad, 'cooking', $this->tazrin);

    $summary = 'aside[aria-label="Order summary"]:visible';
    $page = openJoko()->assertMissing("$summary [aria-label=\"Remove Garden Salad\"]")->assertMissing("$summary [aria-label=\"Remove one Garden Salad\"]")
        ->click("$summary [aria-label=\"Remove one French Fries\"]")->assertSee('Void saved')->assertScript(SUMMARY_TEXT.".includes('1 × French Fries')", true);
    expect($fries->lines()->whereNull('voided_at')->value('qty'))->toBe(1);

    $page->click("$summary [aria-label=\"Remove French Fries\"]")->assertScript(SUMMARY_TEXT.".includes('French Fries')", false)->assertNoJavaScriptErrors();
    expect($fries->fresh()->status)->toBe('voided');
});

it('tells the cashier when the kitchen started first and keeps the row', function () {
    $fries = ($this->place)('French Fries', 2);

    $page = openJoko();
    OrderService::advance($fries, 'cooking', $this->tazrin); // on the kitchen screen, after the page loaded
    $page->click('aside[aria-label="Order summary"]:visible [aria-label="Remove French Fries"]')->assertSee('The kitchen just started this item. Ask for a void instead.')
        ->assertScript(SUMMARY_TEXT.".includes('2 × French Fries')", true)->assertNoJavaScriptErrors();
    expect(Order::find($fries->id)->lines()->whereNull('voided_at')->value('qty'))->toBe(2);
});

it('lifts a menu card on hover without moving the cards around it', function () {
    // offsetTop/Left are layout positions: a translate does not change them, a reflow would.
    $rect = "JSON.stringify([...document.querySelectorAll('div.cursor-pointer')].map((e) => [e.offsetTop, e.offsetLeft]))";
    $page = visit('/pos')->resize(1440, 960);
    $before = $page->script($rect);

    $page->hover('div.cursor-pointer:has([aria-label="Add French Fries"])')->wait(0.3)
        ->assertScript("getComputedStyle(document.querySelector('[aria-label=\"Add French Fries\"]').closest('.cursor-pointer')).translate", '0px -2px')
        ->assertScript($rect, $before)->assertNoJavaScriptErrors();
});
