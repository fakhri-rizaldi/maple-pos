<?php

use App\Models\Order;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $this->kasir = actingAsDemo('tazrin');
    ShiftService::open($this->kasir, 500_000, (string) Str::uuid());
});

// A guest who paid and left must not be offered "Order more": the next guest at the table has their own bill.
it('offers Order more until the bill is paid, then only the rating', function () {
    $page = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(375, 812);
    $page->click('#app p:text-is("French Fries")')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 1")')->fill('internal:label="Your name"i', 'Fakhri')->click('Send order')
        ->assertSee('waiting to be accepted')->assertSee('Order more');

    $order = Order::latest('id')->first();
    OrderService::accept($order, $this->kasir);
    PaymentService::pay($order->bill->fresh(), $order->lines->modelKeys(), [], null, 1_000_000, (string) Str::uuid(), $this->kasir);

    $page->navigate("/t/".Table::firstWhere('name', 'T4')->qr_token."/orders/{$order->id}")
        ->assertSee('Rate your food')->assertDontSee('Order more')->assertNoJavaScriptErrors()
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});
