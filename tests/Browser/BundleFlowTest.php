<?php

use App\Models\Bundle;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

/** Game Night at 99.000: a pizza, an iced orange (its Temperature is required) and 2 sides; the salad costs 5.000 more. */
function gameNight(): Bundle
{
    $id = fn (string $name) => MenuItem::firstWhere('name', $name)->id;
    $b = Bundle::create(['name' => 'Game Night', 'price' => 99000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $id('Margherita Pizza'), 'qty' => 1]);
    $b->items()->create(['menu_item_id' => $id('Iced Orange'), 'qty' => 1]);
    $g = $b->groups()->create(['name' => 'Sides', 'pick' => 2, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $id('French Fries'), 'upcharge' => 0, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $id('Garden Salad'), 'upcharge' => 5000, 'sort' => 1]);

    return $b->fresh();
}

/** A request for $qty Game Nights with fries twice. */
function gameNightReq(Bundle $b, int $qty = 1): array
{
    $orange = $b->items()->with('menuItem.optionGroups.choices')->get()->last();
    $fries = $b->groups->first()->options->first()->id;

    return ['bundle_id' => $b->id, 'qty' => $qty, 'picks' => ['groups' => [$b->groups->first()->id => [['option_id' => $fries], ['option_id' => $fries]]], 'choices' => [$b->items()->min('id') => [], $orange->id => [$orange->menuItem->optionGroups[0]->choices[0]->id]]]];
}

it('creates a bundle in the Menu List, changes it, deactivates and deletes it', function () {
    actingAsDemo('hendra');
    $page = visit('/menu')->resize(1440, 960)->click('role=tab[name="Bundles 0"]')->assertSee('No bundles yet')
        ->click('button:has-text("Add bundle")')
        ->fill('internal:label="Bundle name"i', 'Pizza Night')->fill('internal:label="Bundle price"i', '70000')
        ->click('button:has-text("Add item")')->click('internal:role=option[name="Margherita Pizza"s]')
        ->fill('[aria-label="Quantity of Margherita Pizza"]', '2')
        ->click('button:has-text("Add choice group")')->fill('internal:label="Group name"i', 'Drinks')
        ->click('[aria-label="Show items of"]')->click('internal:role=option[name="Drinks"s]')->click('button:has-text("Iced Orange")')
        ->fill('[aria-label="Upcharge for Iced Orange"]', '3000')
        ->assertSee('Choice: Drinks · guest picks 1')->assertSee('normal price counted as Rp 22.000 each')->assertSee('Rp 132.000'); // 2 × 55.000 + 22.000
    $page->screenshot(false, 'bundle-form-new-1440');
    $page->resize(390, 844)->screenshot(false, 'bundle-form-new-390');
    $page->resize(1440, 960)->click('[role=dialog] button[type=submit]')->assertSee('Bundle added')->assertSee('2 Margherita Pizza · pick 1 drinks');

    $b = Bundle::with('items', 'groups.options')->sole();
    expect($b->price)->toBe(70000)->and($b->items[0]->qty)->toBe(2)->and($b->groups[0]->options[0]->upcharge)->toBe(3000);

    $page->click('[aria-label="Edit Pizza Night"]')->fill('internal:label="Bundle price"i', '75000')->click('Save bundle')->assertSee('Rp 75.000')
        ->click('[aria-label="Edit Pizza Night"]')->click('Deactivate')->assertSee('Inactive')
        ->click('[aria-label="Edit Pizza Night"]')->click('[role=dialog] button:has-text("Delete")')->assertSee('Delete Pizza Night?')->click('[role=dialog] button:has-text("Delete")')
        ->assertSee('No bundles yet')->assertNoJavaScriptErrors();
    expect(Bundle::count())->toBe(0);
});

it('sells a bundle at the POS with its picks, down to the receipt', function () {
    gameNight();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    $page = visit('/pos')->resize(1440, 960)->assertSee('Bundles');
    $page->click('role=tab[name="Bundles"]')->screenshot(false, 'bundle-pos-1440');
    $page->click('[aria-label="Add Game Night"]')->assertSee('Choose Temperature for Iced Orange');
    $page->screenshot(false, 'bundle-sheet-1440');
    $page->click('[role=dialog] button:has-text("Iced") >> nth=0')->assertSee('Pick 2 more · Sides')
        ->click('[aria-label="Add one Garden Salad"]')->click('[aria-label="Add one Garden Salad"]')->assertSee('Rp 109.000') // both upcharges
        ->fill('internal:label="Note (optional)"i', 'No onion')
        ->click('[role=dialog] button:has-text("Add ·")')
        ->assertSee('1x Iced Orange · Iced')->assertSee('No onion')
        ->click('role=tab[name="All Items"]')->click('[aria-label="Add French Fries"]');
    $page->screenshot(false, 'bundle-cart-1440');
    $page->resize(1024, 768)->screenshot(false, 'bundle-cart-1024');
    $page->resize(1440, 960)->click('internal:role=radio[name="Takeaway"s]')->fill('internal:label="Name for pickup"i', 'Dimas')->click('button:has-text("Pay now")')
        ->assertSee('· Game Night');
    $page->screenshot(false, 'bundle-payment-1440');
    $page->click('Exact')->click('button:has-text("Pay Rp")')->assertSee('Pickup number')->click('Print receipt')
        ->assertSee('2 x Garden Salad')->assertSee('1 x 109.000')->assertSee('PAID');
    $page->screenshot(false, 'bundle-receipt-1440');
    $page->assertNoJavaScriptErrors();

    expect(OrderLine::whereNotNull('bundle_id')->sum(DB::raw('qty * unit_price')))->toEqual(109000)->and(OrderLine::whereNotNull('note')->count())->toBe(1);
});

it('takes a bundle by QR, and shows it to the guest, the cashier and the kitchen', function () {
    gameNight();
    ShiftService::open(User::firstWhere('username', 'tazrin'), 500_000, (string) Str::uuid());
    $guest = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(390, 844)->assertSee('Bundles');
    $guest->screenshot(false, 'bundle-guest-menu-390');
    // The bundle sheet holds the focus itself, so no field opens the phone keyboard.
    $guest->click('[aria-label="Add Game Night"]')->wait(0.6)->assertScript('document.activeElement?.getAttribute("role") === "dialog"')->click('[role=dialog] button:has-text("Iced") >> nth=0')
        ->click('[aria-label="Add one French Fries"]')->screenshot(false, 'bundle-guest-sheet-390');
    $guest->assertSee('Pick 1 more · Sides')->click('[aria-label="Add one French Fries"]')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 1")')->fill('internal:label="Your name"i', 'Rina');
    $guest->screenshot(false, 'bundle-guest-cart-390');
    $guest->click('Send order')->assertSee('waiting to be accepted')->assertSee('1 × Game Night')->assertSee('1 × Margherita Pizza');
    $guest->screenshot(false, 'bundle-guest-status-390');

    actingAsDemo('tazrin');
    $pos = visit('/pos')->resize(1024, 768)->click('button:has-text("Incoming")')->assertSee('Rina · first order')->assertSee('Game Night')->assertSee('Rp 99.000');
    $pos->screenshot(false, 'bundle-incoming-1024');
    $pos->click('button:has-text("Accept")')->assertSee('No new orders');
    $guest->assertSee('My orders')->assertSee('Before tax')->assertSee('Rp 99.000'); // "My orders" replaced the table's bill
    $guest->screenshot(false, 'bundle-guest-my-orders-390');

    actingAsDemo('budi');
    $kitchen = visit('/kitchen')->resize(1440, 960)->assertSee('Game Night')->assertSee('Margherita Pizza');
    $kitchen->screenshot(false, 'bundle-kitchen-1440');
    $kitchen->click('button:has-text("Start")')->click('[aria-label="Cooking"] button:has-text("Ready")')->assertSee('waiting to be served');

    actingAsDemo('tazrin');
    $pos->navigate('/pos')->click('button:has-text("Ready")')->assertSee('Mark as served')->screenshot(false, 'bundle-ready-1024');
    $pos->assertNoJavaScriptErrors();
    expect(Order::sole()->lines()->count())->toBe(4);
});

it('tells the cashier to remove a bundle that changed while it sat in the cart', function () {
    $b = gameNight();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $page = visit('/pos')->resize(1440, 960)->click('[aria-label="Add Game Night"]')->click('[role=dialog] button:has-text("Iced") >> nth=0')
        ->click('[aria-label="Add one French Fries"]')->click('[aria-label="Add one French Fries"]')->click('[role=dialog] button:has-text("Add ·")')
        ->click('internal:role=radio[name="Takeaway"s]')->fill('internal:label="Name for pickup"i', 'Dimas');
    $b->groups()->delete(); // saved in the Menu List meanwhile

    $page->click('button:has-text("Pay now")')->assertSee('Game Night has changed. Remove Game Night from the order')->screenshot(false, 'bundle-stale-1440');
    $page->click('[aria-label="Remove one Game Night"]')->assertSee('Add menu items to start an order.')->assertNoJavaScriptErrors();
    expect(Order::count())->toBe(0);
});

it('names the bundle to remove when an item inside sold out before sending', function () {
    $b = Bundle::create(['name' => 'Pizza Set', 'price' => 70000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    foreach (['Margherita Pizza' => 1, 'French Fries' => 2] as $name => $qty) {
        $b->items()->create(['menu_item_id' => MenuItem::firstWhere('name', $name)->id, 'qty' => $qty]);
    }
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $page = visit('/pos')->resize(1440, 960)->click('[aria-label="Add Pizza Set"]')->assertSee('2x French Fries') // nothing to choose: straight into the cart
        ->click('[aria-label="Add Garden Salad"]')->click('internal:role=radio[name="Takeaway"s]')->fill('internal:label="Name for pickup"i', 'Dimas');
    MenuItem::firstWhere('name', 'Margherita Pizza')->update(['is_available' => false]);

    $page->click('button:has-text("Pay now")')->assertSee('Pizza Set: Margherita Pizza is sold out. Remove Pizza Set from the order')->screenshot(false, 'bundle-soldout-1440');
    $page->click('[aria-label="Remove one Pizza Set"]')->click('button:has-text("Pay now")')->assertSee('Add menu items to start an order.')->assertNoJavaScriptErrors();
    expect(Order::sole()->lines()->pluck('name')->all())->toBe(['Garden Salad']);
});

it('voids a bundle as one choice, names it when splitting, and reports it', function () {
    $b = gameNight();
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Lia',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]], 'bundles' => [gameNightReq($b), gameNightReq($b, 2)]], $tazrin, (string) Str::uuid());

    $page = visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('[role=dialog] button[aria-expanded]')->assertSee('2x Game Night');
    $page->screenshot(false, 'bundle-open-bill-1440');
    $page->click('button:has-text("Void")')->assertSee('Voids the whole bundle')->click('internal:role=checkbox[name="1x Game Night"i]')->screenshot(false, 'bundle-void-1440');
    $page->fill('internal:label="Reason"s', 'Guest changed mind')->click('button[form="void-form"]')->assertSee('Void saved');
    expect($order->lines()->whereNotNull('voided_at')->count())->toBe(4);

    actingAsDemo('hendra');
    $history = visit('/orders')->resize(1440, 960)->click("[aria-label=\"Open order {$order->number}\"]")->assertSee('Game Night');
    $history->screenshot(false, 'bundle-history-1440');
    $history->click('Void item')->assertSee('Voids the whole bundle')->screenshot(false, 'bundle-history-void-1440');

    actingAsDemo('tazrin');
    $page->navigate('/pos')->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')->click('internal:role=switch[name="Split bill"i]')->assertSee('· Game Night');
    $page->screenshot(false, 'bundle-split-1440');

    PaymentService::pay($order->bill->fresh(), $order->lines()->whereNull('voided_at')->pluck('id')->all(), [], null, 500_000, (string) Str::uuid(), $tazrin);
    actingAsDemo('hendra');
    $report = visit('/reports/sales')->resize(1440, 960)->assertSee('The items inside also count in Top items');
    foreach ([[1440, 960], [1024, 768], [390, 844]] as [$w, $h]) {
        $report->resize($w, $h)->screenshot(true, "bundle-report-$w");
    }
    $items = visit('/menu');
    foreach ([[1440, 960], [1024, 768], [390, 844]] as [$w, $h]) {
        $items->resize($w, $h)->screenshot(false, "bundle-items-tab-$w");
    }
    $list = visit('/menu')->resize(1440, 960)->click('role=tab[name=/Bundles/]')->assertSee('Game Night');
    foreach ([[1440, 960], [1024, 768], [390, 844]] as [$w, $h]) {
        $list->resize($w, $h)->screenshot(false, "bundle-list-$w");
        // Status and edit are in view, without scrolling the table sideways.
        $list->assertScript("(() => { const r = document.querySelector('[aria-label=\"Edit Game Night\"]').getBoundingClientRect(); return r.right <= innerWidth && r.left > 0; })()");
    }
    $list->resize(1024, 768)->click('[aria-label="Edit Game Night"]')->assertSee('Edit bundle')->click('[aria-label="Edit choice group Sides"]')->screenshot(false, 'bundle-form-edit-1024');
    $list->assertNoJavaScriptErrors();
});

/** Game Night whose pizza takes an optional Extra cheese (+5.000). */
function gameNightWithExtras(): Bundle
{
    MenuItem::firstWhere('name', 'Margherita Pizza')->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000]);

    return gameNight();
}

it('picks an optional extra inside a bundle on the guest phone and at the POS', function (string $where, int $w, int $h) {
    gameNightWithExtras();
    $page = $where === 'qr'
        ? visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize($w, $h)
        : (function () use ($w, $h) {
            ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

            return visit('/pos')->resize($w, $h);
        })();
    $page->click('[aria-label="Add Game Night"]')->click('[role=dialog] button:has-text("Iced") >> nth=0')
        ->click('[aria-label="Add one French Fries"]')->click('[aria-label="Add one French Fries"]')
        ->assertSeeIn('[role=dialog]', 'Add · Rp 99.000')->assertDontSeeIn('[role=dialog]', 'Extra cheese')
        ->click('[role=dialog] button:has-text("Add extras")')->assertSeeIn('[role=dialog]', 'Extra cheese')
        ->click('[role=dialog] button:has-text("Extra cheese")')->assertSeeIn('[role=dialog]', 'Add · Rp 104.000');
    $page->screenshot(false, "bundle-extras-$where-$w");
    // Touch targets of 40px and up below 1280.
    $w < 1280 && $page->assertScript("[...document.querySelectorAll('[role=dialog] button')].filter((b) => b.offsetParent).every((b) => b.getBoundingClientRect().height >= 40)");
    $page->click('[role=dialog] button:has-text("Add ·")');
    $where === 'qr' && $page->click('button:has-text("Cart · 1")');
    $page->assertSee('1x Margherita Pizza · Extra cheese')->assertSee('Rp 104.000')->assertNoJavaScriptErrors();
})->with([
    'QR phone' => ['qr', 375, 812],
    'POS desktop' => ['pos', 1440, 960],
]);

it('opens the sheet for a bundle with only fixed items when one of them takes extras, charging the extra per unit', function () {
    $b = Bundle::create(['name' => 'Burger Combo', 'price' => 80000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 2]); // its Extras group is optional
    $b->items()->create(['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]);
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    $page = visit('/pos')->resize(1024, 768)->click('[aria-label="Add Burger Combo"]')
        ->assertSeeIn('[role=dialog]', 'Add · Rp 80.000')
        ->click('[role=dialog] button:has-text("Add extras")')
        ->assertSeeIn('[role=dialog] button:has-text("Extra cheese")', '+Rp 10.000') // 2 burgers × 5.000
        ->click('[role=dialog] button:has-text("Extra cheese")')->assertSeeIn('[role=dialog]', 'Add · Rp 90.000')
        ->click('[role=dialog] button:has-text("Add extras")')->assertSeeIn('[role=dialog]', 'Add extras · 1 added')
        ->assertDontSeeIn('[role=dialog]', 'Extra cheese');
    $page->screenshot(false, 'bundle-extras-fixed-1024');
    $page->click('[role=dialog] button:has-text("Add ·")')->assertSee('2x Cheese Burger · Extra cheese')->assertSee('Rp 90.000')->assertNoJavaScriptErrors();
});

it('adds an extra to one of two identical picks in the sheet', function () {
    MenuItem::firstWhere('name', 'French Fries')->optionGroups()->create(['name' => 'Sauce', 'min_select' => 0, 'max_select' => 1])
        ->choices()->create(['name' => 'Extra sauce', 'price_delta' => 3000]);
    gameNight();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    $page = visit('/pos')->resize(1440, 960)->click('[aria-label="Add Game Night"]')->click('[role=dialog] button:has-text("Iced") >> nth=0')
        ->click('[aria-label="Add one French Fries"]')->click('[aria-label="Add one French Fries"]')
        ->click('[role=dialog] button:has-text("Add extras")')->assertSeeIn('[role=dialog]', 'French Fries · pick 2')
        ->click('[role=dialog] button:has-text("Extra sauce") >> nth=0')->assertSeeIn('[role=dialog]', 'Add · Rp 102.000')
        ->click('[role=dialog] button:has-text("Add ·")')->assertSee('1x French Fries · Extra sauce')->assertSee('1x French Fries')->assertNoJavaScriptErrors();
});
