<?php

use App\Models\Bill;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

it('reduces and removes the ordered lines of a held takeaway, and the last removal closes it', function (int $width, int $height) {
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'lines' => [
        ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2],
        ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1],
    ]], $this->tazrin, (string) Str::uuid());
    $stock = StockMovement::count();
    $s = 'aside[aria-label="Order summary"]:visible';
    $text = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].find((a) => a.offsetParent).textContent";

    $page = visit('/pos')->resize($width, $height)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill Takeaway Budi, Unpaid, Rp "i]')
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
