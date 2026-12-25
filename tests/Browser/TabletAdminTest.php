<?php

use App\Models\Setting;
use Database\Seeders\DemoSeeder;

// No sideways page scroll, and every visible interactive element in the main area sits wholly inside the viewport.
const NO_OVERFLOW = 'document.documentElement.scrollWidth <= window.innerWidth && [...document.querySelectorAll("main input:not(.sr-only), main button, main [role=combobox]")].filter((e) => e.getClientRects().length && !e.closest("table")).every((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; })';
// Taps outside table scrollers are at least 40px tall; icon-only buttons at least 40px wide.
const TAPS_40 = '(() => { const els = [...document.querySelectorAll("main button:not([role=switch],[role=checkbox]), main [role=tab], main a[data-slot=button], main input:not([type=checkbox],[type=radio],.sr-only)")].filter((e) => e.getClientRects().length && !e.closest("table")); return els.length > 0 && els.every((e) => e.getBoundingClientRect().height >= 39.5) && els.filter((e) => e.matches("button") && e.children.length === 1 && e.firstElementChild.matches("svg") && !e.textContent.trim()).every((e) => e.getBoundingClientRect().width >= 39.5); })()';

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

it('gives master and settings pages 40px touch targets on a tablet', function (string $url, int $width, int $height) {
    actingAsDemo('hendra');

    visit($url)->resize($width, $height)
        ->assertScript($url === '/settings' ? 'true' : NO_OVERFLOW) // Settings overflow is covered by its own test below
        ->assertScript(TAPS_40)
        ->assertNoJavaScriptErrors();
})->with([
    '/menu', '/menu?view=bundles', '/ingredients', '/suppliers', '/users', '/access', '/parameters', '/tables', '/operating-costs', '/customers', '/settings', '/promotions',
])->with([[800, 1280], [1024, 768]]);

it('makes the supplier WhatsApp link a 40px target on a tablet', function () {
    actingAsDemo('hendra');

    visit('/suppliers')->resize(800, 1280)
        ->assertScript('(() => { const els = [...document.querySelectorAll("[aria-label^=\"WhatsApp \"]")]; return els.length > 0 && els.every((e) => { const r = e.getBoundingClientRect(); return r.width >= 39.5 && r.height >= 39.5; }); })()');
});

it('leaves the desktop sizes unchanged at 1440', function () {
    actingAsDemo('hendra');

    visit('/menu')->resize(1440, 960)
        ->assertScript('(() => { const b = [...document.querySelectorAll("main button")].find((x) => x.textContent.includes("Add")); return Math.round(b.getBoundingClientRect().height) === 38; })()')
        ->assertScript('[...document.querySelectorAll("main [role=tab]")].every((t) => Math.round(t.getBoundingClientRect().height) === 28)');
});

const TABLE_BOX = 'document.querySelector("main table").parentElement';

it('signals the sideways scroll of wide master tables on a tablet and keeps rows editable', function (string $url, int $width, int $height) {
    actingAsDemo('hendra');

    $page = visit($url)->resize($width, $height)
        ->assertScript('(() => { const w = '.TABLE_BOX.'; return w.scrollWidth > w.clientWidth && getComputedStyle(w).maskImage !== "none"; })()')
        // Scrolled to the end, the first row's Edit button is on screen and opens the sheet.
        ->assertScript('(() => { const w = '.TABLE_BOX.'; w.scrollLeft = w.scrollWidth; const b = document.querySelector("main tbody [aria-label^=\"Edit \"]").getBoundingClientRect(); return b.right <= innerWidth && b.left >= 0; })()')
        ->click('main tbody [aria-label^="Edit "] >> nth=0')
        ->assertVisible('[role=dialog]');
    $page->assertScript('document.querySelector("[role=dialog]").getBoundingClientRect().left >= 144');

    // A tap on the name cell opens the sheet too.
    visit($url)->resize($width, $height)
        ->click('main tbody tr:has([aria-label^="Edit "]) >> nth=0 >> td:first-child')
        ->assertVisible('[role=dialog]')
        ->assertNoJavaScriptErrors();
})->with(['/menu', '/ingredients', '/suppliers', '/users', '/parameters'])->with([[800, 1280], [1024, 768]]);

it('leaves the table wrapper unmasked at 1440', function (string $url) {
    actingAsDemo('hendra');

    visit($url)->resize(1440, 960)->assertScript('getComputedStyle('.TABLE_BOX.').maskImage === "none"');
})->with(['/menu', '/ingredients', '/suppliers', '/users', '/parameters']);

it('keeps Settings controls inside the viewport and reachable below 1280', function (int $width, int $height) {
    actingAsDemo('hendra');
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]);

    $page = visit('/settings')->resize($width, $height)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('(() => { const bs = [...document.querySelectorAll("[aria-pressed]")]; return bs.length === 7 && bs.every((b) => { const r = b.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }); })()')
        ->assertScript('(() => { const bs = [...document.querySelectorAll("main button")].filter((b) => b.textContent.includes("Replace")); return bs.length > 0 && bs.every((b) => { const r = b.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; }); })()');
    if ($width < 800) {
        $page->assertScript('(() => { const n = document.querySelector("nav[aria-label=\"Settings sections\"]"); return n.scrollWidth > n.clientWidth && getComputedStyle(n).maskImage !== "none"; })()');
    }
    $page->click('[aria-pressed]:has-text("Su")')->click('button:has-text("Save changes")')->assertSee('Settings saved')->assertNoJavaScriptErrors();
    expect(Setting::get('open_days'))->toContain(7);

    visit('/settings')->resize($width, $height)->click('nav[aria-label="Settings sections"] button:has-text("Appearance")')->assertSee('Stored on this device only');
})->with([[375, 812], [744, 1133], [800, 1280], [1024, 768]]);

it('puts the Settings navigation in a 260px column beside the form at 1440', function () {
    actingAsDemo('hendra');

    visit('/settings')->resize(1440, 960)
        ->assertScript('(() => { const n = document.querySelector("nav[aria-label=\"Settings sections\"]").getBoundingClientRect(), f = document.querySelector("main form").getBoundingClientRect(); return Math.round(n.width) === 260 && n.right <= f.left && n.top < f.bottom && f.top < n.bottom; })()');
});

it('keeps the Ingredients and Users header and filters inside a phone viewport', function (string $url, string $add, string $filter) {
    actingAsDemo('hendra');

    visit($url)->resize(375, 812)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('[...document.querySelectorAll("main button, main [role=combobox]")].filter((e) => e.textContent.includes("'.$add.'") || e.getAttribute("aria-label") === "'.$filter.'").length === 2')
        ->assertScript('[...document.querySelectorAll("main button, main [role=combobox]")].filter((e) => e.textContent.includes("'.$add.'") || e.getAttribute("aria-label") === "'.$filter.'").every((e) => { const r = e.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth; })')
        ->click("[aria-label=\"{$filter}\"]")->assertVisible('[data-slot=select-item][data-state=checked]')->keys("[aria-label=\"{$filter}\"]", 'Escape')
        ->click("button:has-text(\"{$add}\")")->assertVisible('[role=dialog]')
        ->assertNoJavaScriptErrors();
})->with([['/ingredients', 'Add ingredient', 'Filter by category'], ['/users', 'Add user', 'Filter by role']]);
