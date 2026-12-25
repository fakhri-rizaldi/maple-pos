<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

/** A dine-in order at T2 for Lia. */
function liaAtT2(string $item): array
{
    return ['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Lia',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', $item)->id, 'qty' => 1, 'choice_ids' => []]]];
}

it('switches order type with a Dine in | Takeaway pill', function (int $width, int $height) {
    $page = visit('/pos')->resize($width, $height)->click('[aria-label="Add French Fries"]');
    if ($width < 1024) {
        $page->click('[aria-label="Order"] button:has-text("View order")');
    }
    $summary = 'aside[aria-label="Order summary"]:visible';

    $page->assertVisible('internal:role=radiogroup[name="Order type"i]')
        ->assertDontSeeIn($summary, 'Dine in · at the cashier')->assertDontSeeIn($summary, 'Takeaway guests pay up front')
        ->click('internal:role=radio[name="Takeaway"s]')
        ->assertSeeIn($summary, 'Pay now · Rp')->assertDontSeeIn($summary, 'Send to kitchen')->assertDontSeeIn($summary, 'Dine-in guests order from the table QR')
        ->assertNoJavaScriptErrors();
    if ($width < 1280) {
        $page->assertScript("[...document.querySelectorAll('[aria-label=\"Order type\"] [role=radio]')].filter((b) => b.offsetParent).every((b) => b.getBoundingClientRect().height >= 40)", true);
    }
})->with([[375, 812], [800, 1100], [1440, 960]]);

it('wastes a mistake from one button beside Takeaway all', function () {
    $cooking = OrderService::place(liaAtT2('French Fries'), $this->tazrin, (string) Str::uuid());
    OrderService::advance($cooking, 'cooking', $this->tazrin);
    $pending = OrderService::place(liaAtT2('Cheese Burger'), $this->tazrin, (string) Str::uuid());
    $summary = 'aside[aria-label="Order summary"]:visible';
    $button = 'button:has-text("Waste: restaurant mistake")';

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T2 Lia, Open bill, Rp "i]');
    $page->assertCount("$summary $button", 1)->assertMissing("$summary [aria-label^=\"Waste: restaurant mistake, \"]")
        ->assertScript("(() => { const b = [...document.querySelectorAll('aside button')].filter((x) => x.offsetParent), all = b.find((x) => x.textContent === 'Takeaway all').getBoundingClientRect(), w = b.find((x) => x.textContent === 'Waste: restaurant mistake').getBoundingClientRect(); return w.left > all.right && Math.abs((w.top + w.bottom) - (all.top + all.bottom)) < 4 })()", true)
        ->click("$summary $button")
        ->assertSeeIn('[role=dialog]', 'French Fries')->assertDontSeeIn('[role=dialog]', 'Cheese Burger')
        ->click('[role=dialog] button:has-text("French Fries")')
        ->assertSee('the item leaves the bill and its stock is logged as waste')
        ->click('#mistake-reason')->click('internal:role=option[name="Wrong item cooked"s]')->click('button[form="void-form"]')
        ->assertSee('Logged as waste: restaurant mistake')->assertDontSeeIn($summary, 'French Fries')
        ->assertMissing("$summary $button") // nothing the kitchen has started is left
        ->assertNoJavaScriptErrors();

    expect($cooking->lines()->value('void_reason'))->toBe('Restaurant mistake · Wrong item cooked')
        ->and($pending->lines()->whereNull('voided_at')->count())->toBe(1);
});

it('lists every variant in a pick dialog that scrolls and keeps Cancel reachable', function () {
    $fries = MenuItem::firstWhere('name', 'French Fries');
    $burger = MenuItem::firstWhere('name', 'Cheese Burger');
    $cheese = $burger->optionGroups()->first()->choices()->first()->id;
    $place = function (array $lines) {
        $order = OrderService::place(['lines' => $lines] + liaAtT2('French Fries'), $this->tazrin, (string) Str::uuid());
        OrderService::advance($order, 'cooking', $this->tazrin);

        return $order;
    };
    $first = $place(array_map(fn (int $i) => ['menu_item_id' => $fries->id, 'qty' => 1, 'choice_ids' => [], 'note' => "Plate $i"], range(1, 10)));
    $second = $place([['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []], ['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => [$cheese], 'note' => 'No pickles']]);
    $dialog = "[...document.querySelectorAll('[role=dialog]')].at(-1)"; // on a phone the summary sheet is a dialog too
    $pick = '[role=dialog]:has-text("Pick the item made by mistake.")';
    $cancel = "[...$dialog.querySelectorAll('button')].find((b) => b.textContent === 'Cancel')";

    $page = visit('/pos')->resize(375, 812)->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T2 Lia, Open bill, Rp "i]')
        ->click('button:has-text("Waste: restaurant mistake"):visible')
        ->assertSeeIn($pick, 'Extra cheese')->assertSeeIn($pick, 'Note: No pickles')->assertSeeIn($pick, 'Note: Plate 10')
        ->assertScript("(() => { const d = $dialog, r = d.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight && d.scrollHeight > d.clientHeight && getComputedStyle(d).overflowY === 'auto' })()", true);
    $page->script("$dialog.scrollTop = 9999");
    $page->assertScript("$cancel.getBoundingClientRect().bottom <= innerHeight", true)
        ->resize(800, 1100)->assertScript("$cancel.getBoundingClientRect().height >= 40", true)
        ->click('[role=dialog] button:has-text("Extra cheese")')
        ->click('#mistake-reason')->click('internal:role=option[name="Wrong item cooked"s]')->click('button[form="void-form"]')
        ->assertSee('Logged as waste: restaurant mistake')->assertNoJavaScriptErrors();

    expect($second->lines()->whereNotNull('voided_at')->pluck('note')->all())->toBe(['No pickles'])
        ->and($first->lines()->whereNotNull('voided_at')->count())->toBe(0);
});
