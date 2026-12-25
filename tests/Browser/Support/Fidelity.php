<?php

namespace Tests\Browser\Support;

use Pest\Browser\Support\Screenshot;

/** Pixel-diffs a live page against the FigCraft reference PNG (docs/design/1x) of the same key. */
class Fidelity
{
    /** Gate per key: default 1%; a key may go up to 2% only for font rasterisation, with the reason beside it. */
    private const DEFAULT_THRESHOLD = 0.01;

    private const THRESHOLDS = [
    ];

    /** The POS toolbar as the design draws it (copied from the app before R2); its open-bill badge, never drawn, stays hidden. */
    private const DESIGN_POS_TOOLBAR = '<span class="flex items-center gap-3 max-xl:relative"><button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans text-button whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 border border-border bg-card text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900 h-[38px] max-md:min-h-10 gap-2 px-6 [&amp;_svg]:size-4 max-lg:px-3 max-lg:[&amp;_svg]:hidden"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 2 L4 22 L7 20 L10 22 L12 20 L14 22 L17 20 L20 22 L20 2 L17 4 L14 2 L12 4 L10 2 L7 4 Z M8 8 L16 8 M8 12 L16 12 M8 16 L13 16"></path></svg> Open bills</button><span data-slot="badge" class="inline-flex shrink-0 items-center justify-center gap-1 rounded-full whitespace-nowrap [&amp;_svg]:size-3 text-primary-foreground h-6 px-3 text-body-sm font-semibold bg-info max-xl:pointer-events-none max-xl:absolute max-xl:-top-2 max-xl:-right-2" aria-label="4 open bills" style="display: none;">4</span></span><span class="flex items-center gap-3 max-xl:relative"><button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans text-button whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 border border-border bg-card text-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900 h-[38px] max-md:min-h-10 gap-2 px-6 [&amp;_svg]:size-4 max-lg:px-3 max-lg:[&amp;_svg]:hidden"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12 A9 9 0 1 1 21 12 A9 9 0 1 1 3 12 Z M8 12.5 L11 15.5 L16 9.5"></path></svg> Ready</button><span data-slot="badge" class="inline-flex shrink-0 items-center justify-center gap-1 rounded-full whitespace-nowrap [&amp;_svg]:size-3 text-primary-foreground h-6 px-3 text-body-sm font-semibold bg-success dark:text-background max-xl:pointer-events-none max-xl:absolute max-xl:-top-2 max-xl:-right-2" aria-label="3 ready">3</span></span><span class="flex items-center gap-3 max-xl:relative"><button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans text-button whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 bg-primary text-primary-foreground shadow-glow hover:bg-primary-hover active:bg-maple-800 active:shadow-none h-[38px] max-md:min-h-10 gap-2 px-6 [&amp;_svg]:size-4 max-lg:px-3 max-lg:[&amp;_svg]:hidden"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3 L9 3 L9 9 L3 9 Z M15 3 L21 3 L21 9 L15 9 Z M3 15 L9 15 L9 21 L3 21 Z M14 14 L17 14 L17 17 L14 17 Z M20 14 L21 14 M14 20 L14 21 M17 20 L21 20 L21 17 M6 6 L6.01 6 M18 6 L18.01 6 M6 18 L6.01 18"></path></svg> Incoming</button><span data-slot="badge" class="inline-flex shrink-0 items-center justify-center gap-1 rounded-full whitespace-nowrap [&amp;_svg]:size-3 text-primary-foreground h-6 px-3 text-body-sm font-semibold bg-destructive dark:text-background max-xl:pointer-events-none max-xl:absolute max-xl:-top-2 max-xl:-right-2" aria-label="2 incoming">2</span></span>';

    /** The order-type card as the design draws it (copied from the app before R3): dine in, takeaway. */
    private const DESIGN_TYPE_CARDS = [
        '<div class="flex items-center gap-3 rounded-md bg-primary-soft px-3 py-2.5"><span class="grid size-9 shrink-0 place-items-center rounded-full bg-card text-primary"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 2 L3 9 C3 10.1 3.9 11 5 11 L9 11 C10.1 11 11 10.1 11 9 L11 2 M7 2 L7 22 M21 15 L21 2 C18.2 2 16 4.2 16 7 L16 13 C16 14.1 16.9 15 18 15 L21 15 M21 15 L21 22"></path></svg></span><div class="min-w-0 flex-1"><p class="text-body-strong">Dine in · at the cashier</p><p class="text-caption text-subtle-foreground">Takeaway guests pay up front</p></div><button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 px-0! text-link hover:underline h-[26px] max-md:min-h-10 gap-1.5 px-3 text-body-sm font-semibold [&amp;_svg]:size-3">Takeaway</button></div>',
        '<div class="flex items-center gap-3 rounded-md bg-primary-soft px-3 py-2.5"><span class="grid size-9 shrink-0 place-items-center rounded-full bg-card text-primary"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 L3 6 L3 20 C3 21.1 3.9 22 5 22 L19 22 C20.1 22 21 21.1 21 20 L21 6 L18 2 Z M3 6 L21 6 M16 10 A4 4 0 0 1 8 10"></path></svg></span><div class="min-w-0 flex-1"><p class="text-body-strong">Takeaway · at the cashier</p><p class="text-caption text-subtle-foreground">Dine-in guests order from the table QR</p></div><button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 px-0! text-link hover:underline h-[26px] max-md:min-h-10 gap-1.5 px-3 text-body-sm font-semibold [&amp;_svg]:size-3">Dine in</button></div>',
    ];

    /** Hold as the design draws it beside Pay now (copied from the app before R3). */
    private const DESIGN_HOLD = '<button data-slot="button" class="inline-flex shrink-0 items-center justify-center rounded-full font-sans text-button whitespace-nowrap transition-colors outline-none select-none focus-visible:ring-3 focus-visible:ring-ring/30 disabled:pointer-events-none disabled:opacity-50 aria-busy:pointer-events-none aria-busy:opacity-100! aria-busy:shadow-none [&amp;_svg]:pointer-events-none [&amp;_svg]:shrink-0 bg-secondary text-secondary-foreground hover:bg-accent hover:text-accent-foreground active:bg-maple-200 dark:active:bg-maple-900 h-11 gap-2 px-6 [&amp;_svg]:size-4 max-lg:px-3"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4 L10 4 L10 20 L6 20 Z M14 4 L18 4 L18 20 L14 20 Z"></path></svg> <span class="max-lg:sr-only">Hold</span></button>';

    /** Sidebar sub-items in the design's order (the app sorts them A–Z). */
    private const DESIGN_SUB_ORDER = ['POS Menu', 'Menu List', 'Order TV Display', 'Kitchen Display', 'Order History', 'Shift Logs', 'Sales Report', 'Attendance', 'Insights & Forecast', 'Master Ingredients', 'Suppliers', 'Users', 'Customers', 'Tables', 'User Access (RBAC)', 'Parameters', 'Stock', 'Goods Receipt', 'Stock Opname', 'Stock History'];

    /** component-<name> keys resolve to components/<name>.png; a manifest entry may point at another key's PNG with "reference". */
    private static function reference(string $root, string $key, ?string $alias = null): string
    {
        $key = $alias ?? $key;

        return str_starts_with($key, 'component-') ? "$root/docs/design/1x/components/".substr($key, 10).'.png' : "$root/docs/design/1x/$key.png";
    }

    public static function assertMatches($page, string $key): void
    {
        $root = dirname(__DIR__, 3);
        $manifest = json_decode(file_get_contents("$root/docs/design/1x/manifest.json"), true)[$key];
        [$w, $h] = $manifest['viewport'];

        $page->resize($w, $h)->waitForEvent('networkidle');
        $blur = ($manifest['keep_focus'] ?? false) ? '' : 'document.activeElement?.blur();'; // references show no focus ring unless the set focuses a control itself
        $page->script("(async () => { await document.fonts.ready; $blur return true })()");
        // User-approved shell revision (2026-12-16): the app dropped the references' 76px desktop header and shows the user at the sidebar bottom. Undo both here, so the rest stays comparable; ShellFidelityTest covers the real shell.
        $page->script("(() => { const m = document.querySelector('[data-slot=sidebar-inset]'); if (!m || innerWidth < 768) return; document.documentElement.style.setProperty('--shell-header', '76px'); m.style.paddingTop = parseFloat(getComputedStyle(m).paddingTop) + 76 + 'px'; document.querySelectorAll('[data-sidebar=footer]').forEach((f) => f.style.visibility = 'hidden'); })()");
        // R11 (25 Dec): Operating costs in the sidebar (Master Data); the design does not draw it.
        $page->script("document.querySelectorAll('[data-sidebar=menu-sub-button] span').forEach((s) => { if (s.textContent === 'Operating costs') s.closest('li').style.display = 'none'; })");
        // R5 (25 Dec): Promotions in the sidebar (POS); the design does not draw it.
        $page->script("document.querySelectorAll('[data-sidebar=menu-sub-button] span').forEach((s) => { if (s.textContent === 'Promotions') s.closest('li').style.display = 'none'; })");
        // R5 (25 Dec): the banner moved to Promotions; the design's Settings navigation still lists it after General.
        $page->script(<<<'JS'
            (() => { const nav = document.querySelector('nav[aria-label="Settings sections"]'); if (!nav || nav.textContent.includes('Menu banner')) return;
                const b = nav.children[0].cloneNode(true); b.removeAttribute('aria-current'); b.className = 'flex flex-col rounded-md px-3 py-2.5 text-left hover:bg-secondary';
                b.children[0].textContent = 'Menu banner'; b.children[1].textContent = 'Carousel slides'; nav.children[0].after(b); })()
            JS);
        // User request (25 Dec): sidebar sub-items sorted A–Z; FigCraft keeps the design's order.
        $order = json_encode(self::DESIGN_SUB_ORDER);
        $page->script("document.querySelectorAll('[data-sidebar=menu-sub]').forEach((ul) => { const at = (li) => $order.indexOf(li.querySelector('[data-sidebar=menu-sub-button] span').textContent); ul.append(...[...ul.children].sort((a, b) => at(a) - at(b))); })");
        // R2 (25 Dec): toolbar revised for clarity; FigCraft keeps the old design. The live counts are carried over.
        $design = json_encode(self::DESIGN_POS_TOOLBAR);
        $page->script(<<<JS
            (() => { const t = document.querySelector('[data-pos-toolbar]'); if (!t) return;
                const chip = (k) => t.querySelector('[aria-label$=" ' + k + '"]'), live = ['ready', 'incoming'].map((k) => [k, chip(k).textContent]);
                t.innerHTML = $design;
                live.forEach(([k, n]) => { chip(k).textContent = n; chip(k).setAttribute('aria-label', n + ' ' + k); }); })()
            JS);
        // R3 (25 Dec): pill replaces the type card; FigCraft keeps the card.
        // R3 (25 Dec): Hold removed; FigCraft keeps it.
        $cards = json_encode(self::DESIGN_TYPE_CARDS);
        $hold = json_encode(self::DESIGN_HOLD);
        $page->script(<<<JS
            document.querySelectorAll('[aria-label="Order type"][data-slot=segmented-toggle]').forEach((pill) => {
                const dineIn = pill.querySelector('[role=radio]').ariaChecked === 'true';
                pill.insertAdjacentHTML('afterend', {$cards}[dineIn ? 0 : 1]);
                if (!dineIn) pill.closest('aside').lastElementChild.insertAdjacentHTML('afterbegin', $hold);
                pill.style.display = 'none';
            })
            JS);
        // R3 (25 Dec): Hold removed; the payment dialog's pays-later link replaces it and FigCraft does not draw it.
        $page->script("[...document.querySelectorAll('[role=dialog] button')].filter((b) => b.textContent.startsWith('Customer pays later')).forEach((b) => b.style.display = 'none')");
        // R8 (25 Dec): each paid guest's print button and "Print all receipts (n)"; FigCraft draws neither the former nor the new label.
        $page->script("document.querySelectorAll('[data-split-print]').forEach((b) => b.style.display = 'none')");
        $page->script("document.querySelectorAll('[role=dialog] a[href*=\"/receipts?print=1\"]').forEach((a) => a.replaceChildren(a.querySelector('svg'), ' Print receipt'))");
        // R9 (25 Dec): the pencil that renames a split guest; FigCraft does not draw it.
        $page->script("document.querySelectorAll('[data-split-rename]').forEach((i) => i.style.display = 'none')");
        // Generic hook for decorative chrome the references never had (reasons: Sidebar toggle tab; POS drawer: quantity badge); not a mask, the rest of the page still compares.
        $page->script("document.querySelectorAll('[data-fidelity-hide]').forEach((e) => e.style.visibility = 'hidden')");
        $page->screenshot(false, "fidelity-$key");
        $actual = Screenshot::path("fidelity-$key");

        @mkdir("$root/tests/Browser/Fidelity/diffs", 0755, true);
        $masks = tempnam(sys_get_temp_dir(), 'masks');
        file_put_contents($masks, json_encode($manifest['masks']));
        $diff = "$root/tests/Browser/Fidelity/diffs/$key.png";
        exec(sprintf('node %s %s %s %s %s 2>&1', ...array_map('escapeshellarg', ["$root/scripts/visual-diff.mjs", self::reference($root, $key, $manifest['reference'] ?? null), $actual, $masks, $diff])), $out, $code);
        unlink($masks);

        expect($code)->toBe(0, implode("\n", $out));
        $result = json_decode($out[0], true);
        expect($result['compared'])->toBeGreaterThan(0, "$key: every pixel is masked");
        $threshold = self::THRESHOLDS[$key] ?? self::DEFAULT_THRESHOLD;
        file_put_contents("$root/tests/Browser/Fidelity/diffs/ratios.jsonl", json_encode(['key' => $key, 'ratio' => $result['ratio'], 'threshold' => $threshold])."\n", FILE_APPEND); // read by docs/design/1x/REPORT.md
        expect($result['ratio'])->toBeLessThanOrEqual($threshold, sprintf('%s: %.2f%% differs (limit %.2f%%), diff at %s', $key, $result['ratio'] * 100, $threshold * 100, $diff));
    }
}
