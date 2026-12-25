<?php

use App\Models\Bill;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\StockMovement;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

it('reduces and removes the ordered lines of an unpaid takeaway, and the last removal closes it', function (int $width, int $height) {
    $link = '[role=dialog] button:has-text("Customer pays later")';
    $page = visit('/pos')->resize($width, $height)->click('[aria-label="Add French Fries"]')->click('[aria-label="Add French Fries"]')->click('[aria-label="Add Garden Salad"]');
    if ($width < 1024) {
        $page->click('[aria-label="Order"] button:has-text("View order")');
    }
    // The open takeaway comes from "Customer pays later"; the link stays inside the dialog.
    $page->click('internal:role=radio[name="Takeaway"s]')->fill('internal:label="Name for pickup"i', 'Budi')->click('button:has-text("Pay now"):visible')
        ->assertScript("(() => { const d = [...document.querySelectorAll('[role=dialog]')].at(-1), r = d.getBoundingClientRect(), a = [...d.querySelectorAll('button')].find((b) => b.textContent.startsWith('Customer pays later')).getBoundingClientRect(); return a.left >= r.left && a.right <= r.right && (innerWidth >= 1280 || a.height >= 39.5) })()", true)
        ->click($link)->assertSee('Saved in Open bills under Budi');
    $order = Order::sole();
    $stock = StockMovement::count();
    $s = 'aside[aria-label="Order summary"]:visible';
    $text = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].find((a) => a.offsetParent).textContent";

    $page->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill Takeaway Budi, Unpaid, Rp "i]')
        ->assertMissing("$s [aria-label=\"Takeaway French Fries\"]")
        // Touch targets: at least 40px below 1280.
        ->assertScript('(() => { const b = document.querySelector(\'aside[aria-label="Order summary"] [aria-label="Remove French Fries"]\').getBoundingClientRect(); return '.($width < 1280 ? 'b.width >= 39.5 && b.height >= 39.5' : 'true').'; })()')
        ->click("$s [aria-label=\"Remove one French Fries\"]")->assertScript($text.".includes('1 × French Fries')", true);
    expect($order->lines()->whereNull('voided_at')->sum('qty'))->toBe(2);

    $page->click("$s [aria-label=\"Remove Garden Salad\"]")->assertScript($text.".includes('Garden Salad')", false)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click("$s [aria-label=\"Remove French Fries\"]")->assertSee('Order Summary')->assertNoJavaScriptErrors();

    expect(Bill::firstWhere('guest_name', 'Budi')->status)->toBe('cancelled')->and(StockMovement::count())->toBe($stock);
})->with([[375, 812], [800, 1280], [1440, 900]]);
