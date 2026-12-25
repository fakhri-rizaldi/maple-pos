<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Opname;
use App\Models\SharedReplacement;
use App\Models\Supplier;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

// Every visible interactive element in the main area is wholly inside the viewport horizontally.
const NO_OVERFLOW = 'document.documentElement.scrollWidth <= window.innerWidth && [...document.querySelectorAll("main input, main button, main [role=combobox]")].filter((e) => e.getClientRects().length).every((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; })';
const MIN_40 = 'document.querySelectorAll(`%s`).length > 0 && [...document.querySelectorAll(`%s`)].every((e) => e.getBoundingClientRect().height >= 39.5)';

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

it('edits a goods receipt draft as line cards on a tablet', function (int $width, int $height) {
    actingAsDemo('budi');
    $gr = GoodsReceipt::create(['number' => 'GR-9001', 'supplier_id' => Supplier::firstOrFail()->id, 'received_on' => now()->toDateString(), 'user_id' => auth()->id()]);
    $ing = Ingredient::whereHas('purchaseUnits')->firstOrFail();

    $page = visit("/goods-receipts/{$gr->id}")->resize($width, $height)
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->fill('[aria-label="Line 1 qty"]', '2')
        ->fill('[aria-label="Line 1 price per unit"]', '10000')
        ->assertScript(NO_OVERFLOW)
        ->assertScript(sprintf(MIN_40, '[aria-label^="Line 1 "], [aria-label="Remove line 1"]', '[aria-label^="Line 1 "], [aria-label="Remove line 1"]'))
        ->assertSeeIn('ul[aria-label="Receipt lines"]', '20.000');
    $page->click('[aria-label="Remove line 1"]')->assertMissing('[aria-label="Line 1 qty"]')
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->fill('[aria-label="Line 1 qty"]', '3')->fill('[aria-label="Line 1 price per unit"]', '5000')
        ->click('button:has-text("Save draft")')->assertNoJavaScriptErrors();

    expect($gr->fresh()->lines()->count())->toBe(1);
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('keeps the purchase unit arrow clear of the qty field on the desktop table', function () {
    actingAsDemo('budi');
    $gr = GoodsReceipt::create(['number' => 'GR-9002', 'supplier_id' => Supplier::firstOrFail()->id, 'received_on' => now()->toDateString(), 'user_id' => auth()->id()]);
    $ing = Ingredient::whereHas('purchaseUnits', fn ($q) => $q, '>', 1)->first();
    if (! $ing) {
        $ing = Ingredient::firstOrFail();
        $ing->purchaseUnits()->create(['name' => 'Extra long carton name', 'contains_qty' => 7]);
    }

    visit("/goods-receipts/{$gr->id}")->resize(1440, 960)
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->assertScript('(() => { const t = document.querySelector("[aria-label=\"Line 1 purchase unit\"]").getBoundingClientRect(), q = document.querySelector("[aria-label=\"Line 1 qty\"]").getBoundingClientRect(); return t.right <= q.left; })()');
});

it('counts stock on cards on a tablet', function (int $width, int $height) {
    actingAsDemo('budi');
    visit('/stock-opname')->resize($width, $height)->click('button:has-text("Start count")')
        ->assertScript(NO_OVERFLOW)
        ->assertScript(sprintf(MIN_40, 'main input, main [role=tab]', 'main input, main [role=tab]'));
    $name = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail()->name;
    visit('/stock-opname/'.Opname::firstOrFail()->id)->resize($width, $height)
        ->fill("internal:label=\"Counted {$name}\"i", '0')
        ->fill("internal:label=\"Note for {$name}\"i", 'spilled')
        ->assertSeeIn('ul[aria-label="Count lines"] li:first-child', 'Difference −')
        ->click('button:has-text("Save draft")')->assertNoJavaScriptErrors();

    expect(Opname::firstOrFail()->lines()->where('note', 'spilled')->count())->toBe(1);
})->with([[744, 1133], [800, 1280], [1024, 768]]);

it('shows the kitchen display on a tablet with reachable statuses and clear actions', function (int $width, int $height) {
    $cashier = actingAsDemo('tazrin');
    ShiftService::open($cashier, 500_000, (string) Str::uuid());
    OrderService::place([
        'type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1, 'choice_ids' => []]],
    ], $cashier, (string) Str::uuid());
    actingAsDemo('budi');

    $portrait = $width < 1024;
    $page = visit('/kitchen')->resize($width, $height)->assertSee('Kitchen Display')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript($width < 1280 ? sprintf(MIN_40, 'header button, header [role=tab]', 'header button, header [role=tab]') : 'true')
        // The Start button sits wholly inside the viewport and the sound banner (if any) is not on top of it.
        ->assertScript('(() => { const b = [...document.querySelectorAll("[aria-label=Pending] button")].find((x) => x.textContent.includes("Start")), r = b.getBoundingClientRect(), t = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2); return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth && b.contains(t); })()');
    // Muted until a tap: the banner is shown (a fresh headless page has had no user activation).
    $page->assertSee('Tap to enable sound for new orders');
    if ($portrait) {
        // The last Start/Ready button, scrolled to the bottom, is not under the sound banner or anything else.
        $page->script('window.scrollTo(0, document.body.scrollHeight)');
        $page->assertScript('(() => { const bs = [...document.querySelectorAll("[aria-label=Pending] button")].filter((x) => /Start|Ready/.test(x.textContent)), b = bs.at(-1), r = b.getBoundingClientRect(), t = document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2); return r.bottom <= innerHeight && b.contains(t); })()');
        $page->assertScript(sprintf(MIN_40, '[role=tab]', '[role=tab]'))
            ->assertScript('[...document.querySelectorAll("section[aria-label=Pending], section[aria-label=Cooking], section[aria-label=Ready]")].filter((s) => s.getClientRects().length).length === 1')
            ->click('[role=tab]:has-text("Ready")')
            ->assertScript('[...document.querySelectorAll("[aria-label=Status] [role=tab]")].map((t) => t.textContent).join() === "Pending 1,Cooking 0,Ready 0"')
            ->click('[role=tab]:has-text("Cooking")')
            ->assertScript('[...document.querySelectorAll("section[aria-label=Pending], section[aria-label=Cooking], section[aria-label=Ready]")].filter((s) => s.getClientRects().length).map((s) => s.ariaLabel).join() === "Cooking"');
    } else {
        $page->assertScript('[...document.querySelectorAll("section[aria-label=Pending], section[aria-label=Cooking], section[aria-label=Ready]")].filter((s) => s.getClientRects().length).length === 3');
    }
    $page->assertNoJavaScriptErrors();
})->with([[744, 1133], [800, 1280], [1024, 768], [1280, 800]]);

it('offers Undo after a replacement as a 40px button on a tablet', function () {
    $oil = Ingredient::firstOrFail();
    $oil->forceFill(['shared_batch_qty' => 1, 'stock_qty' => 10])->save();
    actingAsDemo('budi');

    visit('/kitchen')->resize(800, 1280)
        ->click('header button:has-text("Replace")')->click('[role=dialog] button:has-text("Replace")')
        ->assertSee('replaced')
        // One confirmation only: the dialog is gone, not followed by a second one.
        ->assertMissing('[role=dialog]')->assertMissing('[role=alertdialog]')
        ->assertScript(sprintf(MIN_40, '[data-sonner-toast] [data-button]', '[data-sonner-toast] [data-button]'))
        ->assertNoJavaScriptErrors();

    expect(SharedReplacement::where('ingredient_id', $oil->id)->count())->toBe(1)->and($oil->fresh()->stock_qty)->toBe(9.0);
});

it('shows each note under its own line', function () {
    $cashier = actingAsDemo('tazrin');
    ShiftService::open($cashier, 500_000, (string) Str::uuid());
    $burger = MenuItem::firstWhere('name', 'Cheese Burger')->id;
    OrderService::place([
        'type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina',
        'lines' => [
            ['menu_item_id' => $burger, 'qty' => 1, 'choice_ids' => [], 'note' => 'no onion'],
            ['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1, 'choice_ids' => []],
            ['menu_item_id' => $burger, 'qty' => 1, 'choice_ids' => [], 'note' => 'extra spicy'],
        ],
    ], $cashier, (string) Str::uuid());
    actingAsDemo('budi');

    // Each line row holds its own note (and only that one); nothing is grouped after the list.
    visit('/kitchen')->resize(1024, 768)
        ->assertScript('(() => { const li = [...document.querySelectorAll("article ul > li")].map((e) => e.textContent); return li.length === 3 && li[0].includes("Cheese Burger") && li[0].includes("no onion") && !li[0].includes("extra spicy") && li[1].includes("French Fries") && !/no onion|extra spicy/.test(li[1]) && li[2].includes("Cheese Burger") && li[2].includes("extra spicy") && !li[2].includes("no onion"); })()')
        ->assertScript('!/no onion|extra spicy/.test((() => { const a = document.querySelector("article ul"); let t = ""; for (let n = a.nextElementSibling; n; n = n.nextElementSibling) t += n.textContent; return t; })())')
        ->assertNoJavaScriptErrors();
});
