<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample Admin and opens Settings. */
function settingsPage(string $key, string $query = '')
{
    FidelitySeeder::state($key);
    test()->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    return visit('/settings'.$query)->resize(1440, 960);
}

it('matches the design: general', function () {
    Fidelity::assertMatches(settingsPage('settings-general')->hover('h1:has-text("Settings")'), 'settings-general');
});

it('matches the design: printer and receipt', function () {
    Fidelity::assertMatches(settingsPage('settings-printer-receipt')->click('button:has-text("Printer & receipt")')->hover('h1:has-text("Settings")'), 'settings-printer-receipt');
});

/**
 * R5 (25 Dec): the banner moved to Promotions; the design draws it in Settings. The card under test is the app's own,
 * set into the Settings page's header, section navigation and sidebar, which are taken from the live /settings.
 */
function bannerPage(string $key)
{
    $page = settingsPage($key);
    $sidebar = $page->script("document.querySelector('[data-sidebar=content]').innerHTML");
    $header = $page->script("document.querySelector('main h1').parentElement.outerHTML");
    $nav = $page->script("document.querySelector('nav[aria-label=\\\"Settings sections\\\"]').outerHTML");

    return [$page->navigate('/promotions?tab=banner')->assertSee('Menu banner'), json_encode([$sidebar, $header, $nav])];
}

function asSettings($page, string $chrome)
{
    $page->script(<<<JS
        (([sidebar, header, nav]) => {
            document.querySelector('[data-sidebar=content]').innerHTML = sidebar;
            const card = document.querySelector('[data-handle]').closest('ul').parentElement.parentElement, root = card.parentElement;
            root.querySelector(':scope > div:first-child').outerHTML = header;
            root.querySelector('[role=tablist]').parentElement.style.display = 'none';
            const row = document.createElement('div');
            row.className = 'flex flex-1 flex-col gap-4 xl:flex-row';
            root.append(row);
            row.innerHTML = nav;
            const buttons = [...row.firstChild.children];
            buttons.forEach((b) => { const on = b.textContent.startsWith('General'); if (on) { const banner = b.cloneNode(true); banner.children[0].textContent = 'Menu banner'; banner.children[1].textContent = 'Carousel slides'; b.className = 'flex flex-col rounded-md px-3 py-2.5 text-left hover:bg-secondary'; b.removeAttribute('aria-current'); b.after(banner); } });
            row.append(card);
        })({$chrome})
        JS);

    return $page;
}

it('matches the design: dashboard banner', function () {
    [$page, $chrome] = bannerPage('settings-banner');
    Fidelity::assertMatches(asSettings($page, $chrome)->hover('li:has-text("Weekend Game Marathon")'), 'settings-banner');
});

it('matches the design: edit slide', function () {
    [$page, $chrome] = bannerPage('settings-banner-edit-slide');
    $page->hover('li:has-text("Weekend Game Marathon")');
    Fidelity::assertMatches(asSettings($page, $chrome)->click('[aria-label="Edit Weekend Game Marathon"]')->assertSee('Edit slide'), 'settings-banner-edit-slide');
});
