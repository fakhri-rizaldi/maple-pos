<?php

use App\Models\BannerSlide;
use App\Models\MenuDiscount;
use App\Models\MenuItem;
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
    // The handle itself is at least 40px (pos-touch), takes the tap across that area, and does not spill past its row.
    $page->assertScript("(() => { const h = document.querySelector('[data-handle]'); const r = h.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2; return r.width >= 40 && r.height >= 40 && [[0, -19], [0, 19], [-19, 0], [19, 0]].every(([dx, dy]) => h.contains(document.elementFromPoint(x + dx, y + dy))) && [[0, -25], [0, 25], [-25, 0]].every(([dx, dy]) => !h.contains(document.elementFromPoint(x + dx, y + dy))); })()");
});

it('wraps the empty slide list text inside its box', function (int $w) {
    BannerSlide::query()->delete();
    visit('/promotions?tab=banner')->resize($w, 900)->assertSee('No slides yet')
        ->assertScript("(() => { const box = document.querySelector('ul[aria-label=Slides]').parentElement; return box.scrollWidth <= box.clientWidth; })()");
})->with([375, 800]);

it('keeps the slide position number visible beside the drag handle on touch sizes', function () {
    BannerSlide::create(['builtin' => 'good-food', 'title' => 'Slide one', 'sort' => 0, 'target_type' => 'none', 'is_active' => true]);
    $page = visit('/promotions?tab=banner')->resize(800, 1280)->assertSee('Slide one');
    // The number is the text after the handle: it takes its own point (nothing paints over it) and ends before the thumbnail.
    $page->assertScript("(() => { const h = document.querySelector('[data-handle]'); h.scrollIntoView({ block: 'center' }); const range = document.createRange(); range.selectNodeContents(h.nextSibling); const r = range.getBoundingClientRect(), img = h.closest('li').querySelector('img').getBoundingClientRect(); return r.width > 0 && r.left >= h.getBoundingClientRect().right && r.right <= img.left && document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) === h.parentElement; })()");
    $page->screenshot(true, 'promotions-banner-slide-800');
});

it('switches the picker with the scope pill and counts the items covered', function (int $w, int $h) {
    $live = fn (?string $cat = null) => MenuItem::whereNull('archived_at')->when($cat, fn ($q) => $q->whereHas('category', fn ($c) => $c->where('name', $cat)))->count();
    $label = fn (int $n) => $n.' '.($n === 1 ? 'item' : 'items').' covered';
    $page = visit('/promotions')->resize($w, $h)->click('button:has-text("Add discount")')
        ->fill('internal:label="Name"s', 'Drinks 10%')->fill('internal:label="Value"s', '10')
        ->assertSee('0 items covered')->assertVisible('internal:label="Iced Orange"i');

    $page->click('[role=dialog] [role=radio]:has-text("All items")')->assertSee($label($live()))->assertDontSee('Iced Orange');
    $page->click('[role=dialog] [role=radio]:has-text("Categories")')->assertSee('0 items covered')
        ->click('[role=dialog] label:has-text("Drinks")')->assertSee($label($live('Drinks')));
    if ($w < 1280) {
        $page->assertScript("[...document.querySelectorAll('[role=dialog] [role=radiogroup][aria-label=\"Applies to\"] [role=radio]')].every((e) => e.getBoundingClientRect().height >= 40)")
            ->assertScript("[...document.querySelectorAll('[role=dialog] [role=checkbox]')].every((e) => e.closest('label').getBoundingClientRect().height >= 40)");
    }
    $page->assertScript("(() => { const d = document.querySelector('[role=dialog]'); return d.scrollWidth <= d.clientWidth; })()");
    $page->click('[role=dialog] button[type=submit]')->assertSee('Discount added')->assertSee('Drinks')->assertNoJavaScriptErrors();

    $d = MenuDiscount::with('categories')->sole();
    expect($d->scope)->toBe('categories')->and($d->categories->pluck('name')->all())->toBe(['Drinks']);
})->with([[375, 812], [800, 1280], [1440, 900]]);
