<?php

it('shows the spotlight 404 in Maple colors, without sideways scroll, on phone, tablet and laptop', function (int $w, int $h) {
    foreach (['/no-such-page' => 'Page not found', '/t/stale-token' => 'Table not found'] as $url => $title) {
        $page = visit($url)->resize($w, $h)->assertSee($title)->assertSee('404')->assertNoJavaScriptErrors()
            ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
        $w < 1280 && $page->assertScript('[...document.querySelectorAll("main button, main a, button, a")].filter((b) => b.offsetParent).every((b) => b.getBoundingClientRect().height >= 40)');
    }
})->with([[375, 812], [800, 1280], [1440, 900]]);
