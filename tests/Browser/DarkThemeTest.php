<?php

use Database\Seeders\DemoSeeder;

beforeEach(fn () => $this->seed(DemoSeeder::class));

// Every staff screen reachable from the sidebar; add new routes here.
const STAFF_ROUTES = ['/dashboard', '/pos', '/kitchen', '/menu', '/ingredients', '/suppliers', '/users', '/tables', '/access', '/goods-receipts', '/stock/history', '/settings'];

// Visible text nodes whose colour is under 3:1 against the first opaque background behind them.
const LOW_CONTRAST = <<<'JS'
(() => {
    // Computed colours may come back as oklch()/color(srgb ...): let a canvas turn them into 0-255 RGBA.
    const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const parse = (c) => { ctx.clearRect(0, 0, 1, 1); ctx.fillStyle = '#000'; ctx.fillStyle = c; ctx.fillRect(0, 0, 1, 1); const d = ctx.getImageData(0, 0, 1, 1).data; return { rgb: [d[0], d[1], d[2]], a: d[3] / 255 }; };
    const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
    const bgOf = (el) => { for (let e = el; e; e = e.parentElement) { const c = parse(getComputedStyle(e).backgroundColor); if (c.a > 0.9) return c.rgb; } return [255, 255, 255]; };
    const bad = [], walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n; (n = walker.nextNode()); ) {
        const el = n.parentElement, text = n.textContent.trim();
        if (!text || ['SCRIPT', 'STYLE'].includes(el.tagName) || el.closest('[aria-hidden=true],[disabled],.sr-only')) continue;
        const r = el.getBoundingClientRect(), s = getComputedStyle(el);
        if (r.width < 1 || r.height < 1 || s.visibility === 'hidden' || s.opacity === '0') continue;
        const fg = parse(s.color), [l1, l2] = [lum(fg.rgb), lum(bgOf(el))].sort((a, b) => b - a);
        const ratio = (l1 + 0.05) / (l2 + 0.05);
        if (ratio < 3) bad.push(`${text.slice(0, 30)} (${ratio.toFixed(2)}) <${el.tagName.toLowerCase()} class="${el.className}">`);
    }
    return bad.join(' | ');
})()
JS;

it('keeps text readable in dark mode on every staff screen', function (string $path) {
    actingAsDemo('hendra');
    $page = visit($path)->resize(1440, 960)->assertNoJavaScriptErrors();
    // No transitions, so colours are sampled after the switch, not mid-fade.
    $page->script("document.head.insertAdjacentHTML('beforeend', '<style>*{transition:none!important}</style>'); document.documentElement.classList.add('dark')");
    $page->assertScript('document.documentElement.classList.contains("dark")');

    expect($page->script(LOW_CONTRAST))->toBe('');
})->with(STAFF_ROUTES);

it('switches theme from Settings and remembers it', function () {
    actingAsDemo('hendra');

    visit('/settings')->resize(1440, 960)->click('button:has-text("Appearance")')->click('internal:role=tab[name="Dark"i]')
        ->assertScript('document.documentElement.classList.contains("dark")')
        ->navigate('/dashboard')->assertScript('document.documentElement.classList.contains("dark")');
});
