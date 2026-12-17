<?php

use App\Models\BannerSlide;
use App\Models\MenuCategory;
use App\Models\Setting;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    foreach (['good-food' => 'Slide one', 'weekend-marathon' => 'Slide two', 'christmas' => 'Slide three'] as $builtin => $title) {
        BannerSlide::create(['builtin' => $builtin, 'title' => $title, 'sort' => BannerSlide::count(), 'target_type' => 'pos', 'button_label' => 'Order now', 'is_active' => true]);
    }
    Setting::put('banner_interval', 1); // a second, so the test does not wait; the server only offers 4 to 10
});

/** Which dot is current, 1-based, as the dashboard shows it. */
const CURRENT = '[...document.querySelectorAll(\'[data-slot=banner] button[aria-label^="Show slide"]\')].findIndex((b) => b.getAttribute("aria-current") === "true") + 1';

it('rotates, pauses on hover, jumps by dot, and stops with reduced motion', function () {
    actingAsDemo('hendra');
    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Slide one')->assertNoJavaScriptErrors();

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
    $page->hover('h1:has-text("Dashboard")')->wait(1.8);
    expect($page->script(CURRENT))->not->toBe(2);

    // Reduced motion, as a SPA visit so the patched query is what the carousel reads on mount.
    $page->navigate('/settings');
    $page->script('(() => { const real = window.matchMedia.bind(window); window.matchMedia = (q) => (q.includes("prefers-reduced-motion") ? { matches: true, media: q, addEventListener() {}, removeEventListener() {} } : real(q)); })()');
    $page->click('a[data-sidebar=menu-button][href="/dashboard"]')->assertSee('Slide one');
    expect($page->script(CURRENT))->toBe(1);
    $page->wait(2.2);
    expect($page->script(CURRENT))->toBe(1);
});

it('keeps the light face in dark mode and reorders slides with the keyboard', function () {
    actingAsDemo('hendra');
    $page = visit('/dashboard')->inDarkMode()->resize(1440, 960)->assertSee('Slide one');
    // Light face: the banner's own background stays cream and its words dark.
    $page->assertScript('getComputedStyle(document.querySelector("[data-slot=banner] h2").parentElement).backgroundColor === "rgb(252, 239, 227)"');
    $page->assertScript('(() => { const p = document.createElement("i"); p.style.color = "var(--color-neutral-950)"; document.body.append(p); const same = getComputedStyle(p).color === getComputedStyle(document.querySelector("[data-slot=banner] h2")).color; p.remove(); return same; })()');

    $page->navigate('/settings?section=banner')->assertSee('Dashboard banner');
    $page->script('document.querySelector(\'[data-handle]\').focus()');
    $page->keys('[data-handle]:focus', 'ArrowDown')->wait(0.6);
    expect(BannerSlide::orderBy('sort')->pluck('title')->all())->toBe(['Slide two', 'Slide one', 'Slide three']);
});

it('opens the POS on the category the button points to', function () {
    BannerSlide::query()->delete();
    $drinks = MenuCategory::where('name', 'Drinks')->value('id');
    BannerSlide::create(['builtin' => 'good-food', 'title' => 'Cold drinks', 'sort' => 0, 'target_type' => 'category', 'target_id' => $drinks, 'button_label' => 'Order drinks', 'is_active' => true]);
    actingAsDemo('hendra');

    visit('/dashboard')->resize(1440, 960)->click('a:has-text("Order drinks")')
        ->assertScript('document.querySelector("[role=tab][aria-selected=true]")?.textContent.trim() === "Drinks"');
});
