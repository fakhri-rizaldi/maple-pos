<?php

use Database\Seeders\DemoSeeder;

it('shows the cards in the banner slot without sideways scroll, with touch-sized links on small screens', function (int $w, int $h) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    $page = visit('/dashboard')->resize($w, $h)
        ->assertSee('Active promos & bundles')->assertSee('Needs attention')->assertSee("Today's profit")
        ->assertNoJavaScriptErrors();
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $page->assertScript('[...document.querySelectorAll("[data-test^=card-]")].every((c) => { const r = c.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; })');
    $page->assertScript('document.querySelector("[data-slot=banner]") === null');
    $w < 1280 && $page->assertScript('[...document.querySelectorAll("[data-test=card-attention] a")].every((a) => a.getBoundingClientRect().height >= 40)');
})->with([[375, 812], [800, 1280], [1024, 768], [1440, 900]]);
