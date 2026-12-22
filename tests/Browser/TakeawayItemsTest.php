<?php

use App\Models\Bill;
use App\Models\Bundle;
use App\Models\MenuItem;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** JS: the digits of the Service row in the visible Order Summary ('' when there is none). */
const SERVICE_DIGITS = "[...document.querySelectorAll('aside[aria-label=\"Order summary\"]')].filter((a) => a.offsetParent).flatMap((a) => [...a.querySelectorAll('span')]).find((s) => s.textContent.startsWith('Service '))?.nextElementSibling?.textContent.replace(/\\D/g, '') ?? ''";

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    Setting::put('service_rate', 5);
    $this->price = fn (string $n) => MenuItem::firstWhere('name', $n)->price;
    $this->service = fn (int $base) => (string) intdiv($base * (int) Setting::get('service_rate'), 100);
});

it('takes the service charge off a line marked Takeaway and sends it to the kitchen as takeaway', function () {
    $summary = 'aside[aria-label="Order summary"]:visible';
    $page = visit('/pos')->resize(1440, 960)
        ->click('[aria-label="Add French Fries"]')->click('[aria-label="Add Garden Salad"]')
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T4 ·"i]')->fill('internal:label="Guest name"i', 'Rina')
        ->assertScript(SERVICE_DIGITS, ($this->service)(($this->price)('French Fries') + ($this->price)('Garden Salad')))
        ->click('internal:role=switch[name="Takeaway Garden Salad"i]')
        ->assertScript(SERVICE_DIGITS, ($this->service)(($this->price)('French Fries')))
        ->click('button:has-text("Takeaway all")')->assertSee('Dine in all')->assertDontSeeIn($summary, 'Service')
        ->click('button:has-text("Dine in all")')->click('internal:role=switch[name="Takeaway Garden Salad"i]')
        ->click('Send to kitchen')->assertSee('Sent')->assertNoJavaScriptErrors();

    expect(OrderLine::where('name', 'Garden Salad')->value('takeaway'))->toBeTrue()
        ->and(OrderLine::where('name', 'French Fries')->value('takeaway'))->toBeFalse();
    actingAsDemo('budi');
    visit('/kitchen')->resize(1024, 768)->assertSee('TAKEAWAY');
});

it('toggles ordered lines in bill mode, locks served ones', function () {
    $bill = fn (string $table, string $guest, string $status) => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', $table)->id, 'guest_name' => $guest,
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid())->forceFill(['status' => $status])->save();
    $joko = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());
    $bill('T2', 'Sari', 'served');

    $page = visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]')
        ->assertScript(SERVICE_DIGITS, ($this->service)(($this->price)('French Fries') * 2))
        ->click('internal:role=switch[name="Takeaway French Fries"i]')->click('[role=dialog] button:has-text("All 2")')->assertScript(SERVICE_DIGITS, '');
    expect($joko->lines()->value('takeaway'))->toBeTrue();

    // Every line is on, so the button offers the way back.
    $page->assertSee('Dine in all')->click('button:has-text("Dine in all")')->assertScript(SERVICE_DIGITS, ($this->service)(($this->price)('French Fries') * 2));
    expect($joko->lines()->value('takeaway'))->toBeFalse();

    $page->click('internal:role=button[name="Close bill"s]')->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T2 Sari, Open bill, Rp "i]')
        ->assertScript("[...document.querySelectorAll('aside[aria-label=\"Order summary\"] [role=switch]')].find((e) => e.offsetParent).disabled", true)->assertNoJavaScriptErrors();
});

it('says so when an order was served before its line was toggled, and keeps the row as the server has it', function () {
    $joko = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $this->tazrin, (string) Str::uuid());

    $page = visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]');
    $joko->forceFill(['status' => 'served'])->save(); // on another device, after the page loaded
    $page->click('internal:role=switch[name="Takeaway French Fries"i]')->click('[role=dialog] button:has-text("All 2")')->assertSee("This item can't change any more.")
        ->assertScript("[...document.querySelectorAll('aside[aria-label=\"Order summary\"] [role=switch]')].find((e) => e.offsetParent).getAttribute('aria-checked')", 'false')->assertNoJavaScriptErrors();
    expect($joko->lines()->value('takeaway'))->toBeFalse();
});

it('marks what it can on Takeaway all and lists the lines that were refused', function () {
    $place = fn (string $item) => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', $item)->id, 'qty' => 1]]], $this->tazrin, (string) Str::uuid());
    $fries = $place('French Fries');
    $salad = $place('Garden Salad');

    $page = visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Open bill T3 Joko, Open bill, Rp "i]');
    $fries->forceFill(['status' => 'served'])->save();
    $page->click('button:has-text("Takeaway all")')->assertSee("Some items couldn't change: French Fries")->assertNoJavaScriptErrors();
    expect($salad->lines()->value('takeaway'))->toBeTrue()->and($fries->lines()->value('takeaway'))->toBeFalse();
});

it('toggles a bundle in the cart as one line', function () {
    $id = fn (string $name) => MenuItem::firstWhere('name', $name)->id;
    $b = Bundle::create(['name' => 'Duo', 'price' => 50000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $id('French Fries'), 'qty' => 1]);
    $b->items()->create(['menu_item_id' => $id('Garden Salad'), 'qty' => 1]);

    visit('/pos')->resize(1440, 960)->click('role=tab[name="Bundles"]')->click('[aria-label="Add Duo"]')
        ->assertScript("document.querySelectorAll('aside[aria-label=\"Order summary\"] [role=switch]').length", 1)
        ->click('internal:role=switch[name="Takeaway Duo"i]')
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T4 ·"i]')->fill('internal:label="Guest name"i', 'Rina')
        ->click('Send to kitchen')->assertSee('Sent')->assertNoJavaScriptErrors();
    expect(OrderLine::count())->toBe(2)->and(OrderLine::where('takeaway', true)->count())->toBe(2);
});
