<?php

use App\Models\Order;
use App\Models\Table;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

// The user's flow on a phone: Cheese Burger + Extra cheese added twice merges into one line (qty 2); the same with a note is a
// second line. It used to fail with "The lines.0.choice_ids.0 field has a duplicate value." (nested `distinct` across lines).
it('sends identical adds as one line and a noted repeat as a second line from the QR menu', function (int $w, int $h) {
    $page = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize($w, $h);
    $add = fn () => $page->click('#app p:text-is("Cheese Burger")')->click('[role=dialog] :text-is("Extra cheese")');
    foreach ([1, 2] as $_) {
        $add()->click('[role=dialog] button:has-text("Add ·")');
    }
    $page->click('button:has-text("Cart · 2")')->assertScript("(() => [...document.querySelectorAll('[role=dialog] *')].filter((e) => !e.children.length && e.textContent.trim() === 'Cheese Burger').length)()", 1)
        ->keys('[role=dialog]', 'Escape')->wait(1);
    $add()->fill('[role=dialog] textarea', 'no onion')->click('[role=dialog] button:has-text("Add ·")');
    $page->click('button:has-text("Cart · 3")')->assertScript("(() => [...document.querySelectorAll('[role=dialog] *')].filter((e) => !e.children.length && e.textContent.trim() === 'Cheese Burger').length)()", 2)
        ->fill('internal:label="Your name"i', 'Fakhri')->click('Send order')
        ->assertSee('waiting to be accepted')->assertDontSee('duplicate value')->assertNoJavaScriptErrors()
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $order = Order::latest('id')->first();
    expect($order->lines)->toHaveCount(2)->and($order->lines->sum('qty'))->toBe(3)->and($order->lines->every(fn ($l) => count($l->options) === 1))->toBeTrue();
})->with([[375, 812], [1440, 900]]);
