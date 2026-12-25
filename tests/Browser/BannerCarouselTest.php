<?php

use App\Models\BannerSlide;
use App\Models\MenuCategory;
use App\Models\MenuDiscount;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Models\Table;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    foreach (['good-food' => 'Slide one', 'weekend-marathon' => 'Slide two', 'christmas' => 'Slide three'] as $builtin => $title) {
        BannerSlide::create(['builtin' => $builtin, 'title' => $title, 'sort' => BannerSlide::count(), 'target_type' => 'pos', 'button_label' => 'Order now', 'is_active' => true]);
    }
    $this->guest = '/t/'.Table::firstWhere('name', 'T4')->qr_token;
    Setting::put('banner_interval', 1); // a second, so the test does not wait; the server only offers 4 to 10
});

/** Which dot is current, 1-based, as the guest menu shows it. */
const CURRENT = '[...document.querySelectorAll(\'[data-slot=banner] button[aria-label^="Show slide"]\')].findIndex((b) => b.getAttribute("aria-current") === "true") + 1';

it('rotates, pauses on hover, jumps by dot, and stops with reduced motion', function () {
    $page = visit($this->guest)->resize(1440, 960)->assertSee('Slide one')->assertNoJavaScriptErrors();

    // Real buttons, at least 24 px, one label each; the carousel announces itself.
    $page->assertScript('document.querySelectorAll(\'[data-slot=banner] button[aria-label^="Show slide"]\').length === 3');
    $page->assertScript('[...document.querySelectorAll(\'[data-slot=banner] button[aria-label^="Show slide"]\')].every((b) => b.getBoundingClientRect().width >= 24 && b.getBoundingClientRect().height >= 24)');
    $page->assertScript('document.querySelector("[data-slot=banner]").getAttribute("aria-roledescription") === "carousel"');
    expect($page->script(CURRENT))->toBe(1);

    // The height never changes between slides.
    $height = $page->script('document.querySelector("[data-slot=banner]").getBoundingClientRect().height');
    $page->wait(1.6);
    expect($page->script(CURRENT))->not->toBe(1)->and($page->script('document.querySelector("[data-slot=banner]").getBoundingClientRect().height'))->toBe($height);

    // A dot chooses its slide; only that slide is exposed to assistive technology.
    $page->click('[aria-label="Show slide 3: Slide three"]');
    expect($page->script(CURRENT))->toBe(3);
    $page->assertScript('document.querySelectorAll("[data-slot=banner] [aria-roledescription=slide]:not([aria-hidden=true])").length === 1');

    // Hovering the banner holds the slide; leaving lets it go on.
    $page->click('[aria-label="Show slide 2: Slide two"]')->hover('[data-slot=banner]')->wait(1.8);
    expect($page->script(CURRENT))->toBe(2);
    $page->hover('[role=tablist]')->wait(1.8);
    expect($page->script(CURRENT))->not->toBe(2);
});

it('keeps the light face in dark mode and reorders slides with the keyboard', function () {
    $page = visit($this->guest)->inDarkMode()->resize(1440, 960)->assertSee('Slide one');
    // Light face: the banner's own background stays cream and its words dark.
    $page->assertScript('getComputedStyle(document.querySelector("[data-slot=banner] h2").parentElement).backgroundColor === "rgb(252, 239, 227)"');
    $page->assertScript('(() => { const p = document.createElement("i"); p.style.color = "var(--color-neutral-950)"; document.body.append(p); const same = getComputedStyle(p).color === getComputedStyle(document.querySelector("[data-slot=banner] h2")).color; p.remove(); return same; })()');

    actingAsDemo('hendra');
    $page->navigate('/promotions?tab=banner')->assertSee('Menu banner');
    $page->script('document.querySelector(\'[data-handle]\').focus()');
    $page->keys('[data-handle]:focus', 'ArrowDown')->wait(0.6);
    expect(BannerSlide::orderBy('sort')->pluck('title')->all())->toBe(['Slide two', 'Slide one', 'Slide three']);
});

it('opens the category the button points to inside the guest menu, compact and without sideways scroll', function (int $w, int $h) {
    BannerSlide::query()->delete();
    $drinks = MenuCategory::where('name', 'Drinks')->value('id');
    BannerSlide::create(['builtin' => 'good-food', 'title' => 'Cold drinks', 'sort' => 0, 'target_type' => 'category', 'target_id' => $drinks, 'button_label' => 'Order drinks', 'is_active' => true]);

    $page = visit($this->guest)->resize($w, $h)->assertSee('Cold drinks')->assertNoJavaScriptErrors();
    // Above the category tabs, short enough to leave menu cards on the first screen, nothing wider than the viewport.
    $page->assertScript('document.querySelector("[data-slot=banner]").getBoundingClientRect().bottom <= document.querySelector("[role=tablist]").getBoundingClientRect().top');
    $page->assertScript('document.querySelector("[data-slot=banner]").getBoundingClientRect().height <= 210');
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    // The slide picture shows on phones too (the dashboard used to hide it below md).
    $page->assertScript('(() => { const i = document.querySelector("[data-slot=banner] img"); return !!i && getComputedStyle(i).display !== "none" && i.getBoundingClientRect().width > 0; })()');
    $w < 1280 && $page->assertScript('document.querySelector("[data-slot=banner] button").getBoundingClientRect().height >= 40');
    $page->click('button:has-text("Order drinks")')
        ->assertScript('document.querySelector("[role=tab][aria-selected=true]")?.textContent.trim() === "Drinks"')
        ->assertScript('location.pathname === new URL(location.href).pathname && location.pathname.startsWith("/t/")');
})->with([[375, 812], [1440, 900]]);

it('shows only the slides made in Promotions, even while a promo runs', function () {
    BannerSlide::query()->delete();
    alwaysOpen();
    MenuDiscount::create(['name' => 'Happy Hour', 'type' => 'percent', 'value' => 20, 'days' => [1, 2, 3, 4, 5, 6, 7], 'is_active' => true])->items()->attach(MenuItem::firstWhere('name', 'Iced Orange'));
    visit($this->guest)->assertSee('Iced Orange')->assertMissing('[data-slot=banner]');

    actingAsDemo('hendra');
    visit('/promotions?tab=banner')->click('button:has-text("Add slide")')
        ->fill('internal:label="Title"s', 'Made by hand')->fill('internal:label="Button label"s', 'Order now')
        ->click('[role=dialog] [aria-label="Good food"]')
        ->click('[role=dialog] button[type=submit]')->assertSee('Made by hand');
    visit($this->guest)->assertSee('Made by hand')->assertDontSeeIn('[data-slot=banner]', 'Happy Hour')->assertNoJavaScriptErrors();
});

it('has no Menu banner checkbox on the bundle form', function () {
    actingAsDemo('hendra');
    visit('/menu')->click('role=tab[name=/Bundles/]')->click('button:has-text("Add bundle")')->assertSee('QR menu')->assertDontSee('Menu banner');
});
