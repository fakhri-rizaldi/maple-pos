<?php

use App\Models\Bundle;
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

it('wraps a long note without spaces on the ordered line and the receipt', function () {
    $note = str_repeat('x', 140);
    $bundle = Bundle::create(['name' => 'Fries Set', 'price' => 20000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $item = $bundle->items()->create(['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]],
        'bundles' => [['bundle_id' => $bundle->id, 'qty' => 1, 'picks' => ['choices' => [$item->id => []]]]],
    ], $this->tazrin, (string) Str::uuid());
    $order->lines()->update(['note' => $note]);
    // Every shown copy of the note stays inside its box and its panel, and the page does not scroll sideways.
    $fits = "document.documentElement.scrollWidth <= window.innerWidth && (() => { const n = [...document.querySelectorAll('p, span.block')].filter((e) => e.textContent.startsWith('Note: xxx') && e.getClientRects().length); return n.length > 0 && n.every((e) => e.scrollWidth <= e.clientWidth && e.getBoundingClientRect().right <= e.closest('section, article').getBoundingClientRect().right + 1); })()";

    foreach ([1440, 800] as $width) {
        visit('/pos')->resize($width, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
            ->assertSee("Note: $note")->assertScript($fits)->assertNoJavaScriptErrors();
    }
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->tazrin);
    visit("/payments/{$payment->id}/receipt")->resize(800, 960)->assertSee("Note: $note")->assertScript($fits)->assertNoJavaScriptErrors();
});
