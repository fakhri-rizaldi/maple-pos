<?php

use App\Models\BannerSlide;
use App\Models\MenuDiscount;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
});

it('holds discounts and the banner under POS, and both left their old screens', function (int $w, int $h) {
    $small = "[...document.querySelectorAll('main [role=tab], main button:not([role=switch]):not([role=checkbox]):not([data-handle])')].filter((e) => { const r = e.getBoundingClientRect(); return r.height > 0 && r.height < 39.5 && !e.closest('table, ul[aria-label=Slides], [aria-hidden=true]'); }).map((e) => e.textContent.trim() + ' ' + Math.round(e.getBoundingClientRect().height)).join('|')";
    $page = visit('/promotions')->resize($w, $h)->assertSee('No discounts yet');
    // Phones open the sidebar as a sheet; tablets have icons only, and the POS icon opens its items as a flyout.
    if ($w >= 768 && $w < 1280) {
        $page->click('[data-sidebar=menu-button][aria-label="POS"]')->assertVisible('[role=menuitem]:has-text("Promotions")');
    } else {
        if ($w < 768) {
            $page->click('[data-sidebar=trigger]');
        }
        $pos = "[...document.querySelectorAll('[data-sidebar=menu-item]')].find((li) => li.querySelector('[data-sidebar=menu-button]')?.textContent.trim() === 'POS')";
        $page->assertScript('[...'.$pos.".querySelectorAll('[data-sidebar=menu-sub-button]')].some((a) => a.textContent.trim() === 'Promotions')");
    }
    $page->navigate('/promotions')->assertSee('No discounts yet')->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    if ($w < 1280) {
        $page->assertScript($small, '');
    }
    $page->screenshot(true, "promotions-discounts-{$w}")
        ->click('button:has-text("Add discount")')
        ->fill('internal:label="Name"s', 'Happy hour')->fill('internal:label="Value"s', '20')
        ->click('internal:label="Iced Orange"i')
        ->click('[role=dialog] button[type=submit]')->assertSee('Discount added')->assertSee('−20%');
    expect(MenuDiscount::sole()->name)->toBe('Happy hour');

    $page->click('role=tab[name="Banner"]')->assertSee('Menu banner')->assertSee('Add slide')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    if ($w < 1280) {
        $page->assertScript($small, '');
    }
    // The switches and the interval beside the preview stay inside their panel.
    $page->assertScript("(() => { const b = document.querySelector('#banner-interval'), box = b.closest('.rounded-2xl').getBoundingClientRect(); return [...b.closest('.rounded-2xl').querySelectorAll('button, [role=switch]')].every((e) => e.getBoundingClientRect().right <= box.right) && b.getBoundingClientRect().width >= 200; })()");
    $page->screenshot(true, "promotions-banner-{$w}");

    $page->navigate('/menu')->assertSee('Add item')->assertDontSee('Discounts');
    $page->navigate('/settings')->assertSee('Outlet settings')->assertDontSee('Menu banner')->assertNoJavaScriptErrors();
})->with([[375, 812], [800, 1280], [1024, 768], [1440, 900]]);

it('gives the slide drag handle a 40px tap area on touch sizes', function () {
    BannerSlide::create(['builtin' => 'good-food', 'title' => 'Slide one', 'sort' => 0, 'target_type' => 'none', 'is_active' => true]);
    $page = visit('/promotions?tab=banner')->resize(800, 1280)->assertSee('Slide one');
    // The handle's glyph stays 14px; a pseudo element around it takes the tap.
    $page->assertScript("(() => { const h = document.querySelector('[data-handle]'); const r = h.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2; return [[0, -19], [0, 19], [-19, 0], [19, 0]].every(([dx, dy]) => document.elementFromPoint(x + dx, y + dy) === h); })()");
});
