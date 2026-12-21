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

// The user's flow on a phone: Cheese Burger + Extra cheese added, then the same again, one by one. It used to fail with
// "The lines.0.choice_ids.0 field has a duplicate value." (Laravel's nested `distinct` compared across lines).
it('sends the same item with the same option added twice from the QR menu', function (int $w, int $h) {
    $page = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize($w, $h);
    foreach ([1, 2] as $_) {
        $page->click('p:text-is("Cheese Burger")')->click('[role=dialog] :text-is("Extra cheese")')->click('[role=dialog] button:has-text("Add ·")');
    }
    $page->click('button:has-text("Cart · 2")')->fill('internal:label="Your name"i', 'Fakhri')->click('Send order')
        ->assertSee('waiting to be accepted')->assertDontSee('duplicate value')->assertNoJavaScriptErrors()
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $order = Order::latest('id')->first();
    expect($order->lines)->toHaveCount(2)->and($order->lines->sum("qty"))->toBe(2)->and($order->lines->every(fn ($l) => count($l->options) === 1))->toBeTrue();
})->with([[375, 812], [1440, 900]]);
