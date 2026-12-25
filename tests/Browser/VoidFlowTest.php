<?php

use App\Models\Bill;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

function burgerAtT2(): array
{
    return ['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Lia',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]];
}

it('voids a pending line back into stock; a cooking line has no void, only Waste: restaurant mistake, without a PIN', function () {
    $this->seed(DemoSeeder::class);
    openShift(User::firstWhere('username', 'tazrin'));
    $patty = Ingredient::firstWhere('name', 'Beef patty');
    $stock = (float) $patty->stock_qty;
    $tazrin = actingAsDemo('tazrin');
    OrderService::place(burgerAtT2(), $tazrin, (string) Str::uuid());
    expect((float) $patty->fresh()->stock_qty)->toBe($stock - 1);

    // Pending: cashier and reason only, the patty goes back.
    $page = visit('/pos')->resize(1024, 768)
        ->click('button:has-text("Open bills")')->click('[role=dialog] button[aria-expanded]')->click('button:has-text("Void")')
        ->assertSee('Not cooked yet: stock goes back.')
        ->click('internal:role=checkbox[name="Cheese Burger"i]')->fill('internal:label="Reason"s', 'Guest changed mind')
        ->click('button[form="void-form"]')->assertSee('Void saved');
    expect((float) $patty->fresh()->stock_qty)->toBe($stock);

    // Cooking: no Void and no PIN; a reason from the list, and the patty stays out as waste.
    $order = OrderService::place(burgerAtT2(), $tazrin, (string) Str::uuid());
    OrderService::advance($order, 'cooking', $tazrin);
    $page->navigate('/pos')
        ->click('button:has-text("Open bills")')->click('[role=dialog] button[aria-expanded]')
        ->assertMissing('[role=dialog] button:text-is("Void")')->click('button:has-text("Waste: restaurant mistake")')
        ->assertSee('the item leaves the bill and its stock is logged as waste')->assertMissing('input[aria-label="Digit 1 of 6"]')
        ->click('internal:role=checkbox[name="Cheese Burger"i]')->click('#mistake-reason')->click('internal:role=option[name="Dropped / damaged"s]')
        ->click('button[form="void-form"]')->assertSee('Logged as waste: restaurant mistake')
        ->assertNoJavaScriptErrors();
    expect((float) $patty->fresh()->stock_qty)->toBe($stock - 1)
        ->and($order->lines()->value('void_reason'))->toBe('Restaurant mistake · Dropped / damaged');

    actingAsDemo('hendra');
    // The ledger pages by 8, so each kind is read on its own tab.
    visit('/stock-history?type=waste')->assertSee('Restaurant mistake · Dropped / damaged');
    visit('/stock-history?type=in')->assertSee('Return (void)');
});

it('wastes a cooking row of an open bill as a restaurant mistake: the row goes and the total drops', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $tazrin = actingAsDemo('tazrin');
    openShift($tazrin);
    OrderService::place(burgerAtT2(), $tazrin, (string) Str::uuid());
    $cooking = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Lia',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1, 'choice_ids' => []]]], $tazrin, (string) Str::uuid());
    OrderService::advance($cooking, 'cooking', $tazrin);
    $summary = 'aside[aria-label="Order summary"]:visible';
    $text = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].find((a) => a.offsetParent).textContent";

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T2 Lia, Open bill, Rp "i]');
    $total = fn () => (int) preg_replace('/\D/', '', preg_match('/Total\s*Rp\s*([\d.]+)/u', $page->script($text), $m) ? $m[1] : '0'); // the Order Summary's Total row
    $before = $total();
    expect($before)->toBeGreaterThan(0);
    $page->click("$summary button:has-text(\"Waste: restaurant mistake\")")->assertDontSeeIn('[role=dialog]', 'Cheese Burger') // still pending: − and remove instead
        ->click('[role=dialog] button:has-text("French Fries")')
        ->click('#mistake-reason')->click('internal:role=option[name="Wrong item cooked"s]')->click('button[form="void-form"]')
        ->assertSee('Logged as waste: restaurant mistake')->assertScript("$text.includes('French Fries')", false)->assertNoJavaScriptErrors();
    expect($total())->toBeLessThan($before)->toBeGreaterThan(0)
        ->and($cooking->lines()->whereNull('voided_at')->count())->toBe(0)
        ->and(Bill::find($cooking->bill_id)->orders()->where('status', '!=', 'voided')->count())->toBe(1);
});
