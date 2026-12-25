<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

it('keeps a note on the ordered line until the order is done', function () {
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko', 'lines' => [
        ['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => $burger->optionGroups->flatMap->choices->pluck('id')->all(), 'note' => 'no onion'],
        ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1],
    ]], $this->tazrin, (string) Str::uuid());
    // The shown summary only: a hidden one stays in the page.
    $ordered = "[...document.querySelectorAll('section[aria-label=\"Already ordered\"]')].find((s) => s.getClientRects().length)?.textContent ?? ''";
    // Below 1024 a picked bill opens in the drawer by itself.
    $open = fn (int $width) => visit('/pos')->resize($width, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]');
    foreach (['pending', 'served'] as $status) {
        $order->forceFill(['status' => $status])->save();
        foreach ([1440, 800] as $width) {
            $open($width)->assertSee('Note: no onion')->assertScript("({$ordered}).split('Note:').length", 2)->assertNoJavaScriptErrors();
        }
    }

    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->tazrin);
    visit("/payments/{$payment->id}/receipt")->assertSee('Note: no onion')
        ->assertScript("/Cheese Burger.*Extra cheese.*Note: no onion.*French Fries/s.test(document.querySelector('article').textContent)", true)
        ->assertScript("document.querySelector('article').textContent.split('Note:').length", 2)->assertNoJavaScriptErrors();
});
