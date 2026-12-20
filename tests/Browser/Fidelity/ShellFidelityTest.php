<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: app shell at 1440', function () {
    FidelitySeeder::state('shell-dashboard');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(visit('/dashboard'), 'shell-dashboard');
});

// The nav list is masked in the screen diff (hidden items shift it), so its geometry is asserted against the numbers in the design:
// card 232 at (18,19), nav starts at y=131, items 52 high, sub items 40 high, 2px between rows, sub label at +66 from the card padding.
it('lays out the sidebar with the design measurements at 1440 and starts pages at the top', function () {
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/dashboard')->resize(1440, 960);
    $m = json_decode($page->script(<<<'JS'
(() => {
    const box = (e) => { const r = e.getBoundingClientRect(); return [r.x, r.y, r.width, r.height].map(Math.round); };
    const q = (s) => [...document.querySelectorAll(s)];
    return JSON.stringify({
        card: box(document.querySelector('[data-sidebar=sidebar]')),
        header: getComputedStyle(document.querySelector('header')).display,
        title: box(document.querySelector('main h1'))[1],
        user: box(document.querySelector('[data-test=sidebar-menu-button]')),
        items: q('[data-sidebar=menu-button]').map(box),
        subs: q('[data-sidebar=menu-sub-button]').map(box),
        subLabel: Math.round(document.querySelector('[data-sidebar=menu-sub-button] span').getBoundingClientRect().x),
    });
})()
JS), true);

    expect($m['card'])->toBe([18, 19, 232, 922])
        ->and($m['header'])->toBe('none')                        // phones only
        ->and($m['title'])->toBeLessThan(40)
        ->and($m['user'][1] + $m['user'][3])->toBeBetween(900, 941) // the user sits at the bottom of the card
        ->and($m['items'][0])->toBe([30, 131, 208, 52])
        ->and($m['items'][1])->toBe([30, 185, 208, 52])          // POS: 2px under Dashboard
        ->and($m['subs'][0])->toBe([30, 239, 208, 40])           // first sub item: 2px under the group
        ->and($m['items'][2][1])->toBe(365)                       // Settings: 2px under the last sub item (the cashier sees POS Menu, Order History and Shift Logs)
        ->and($m['subLabel'])->toBe(96);                          // 12 card padding + 18 + 66 indent
});

it('fills the screen with the POS order panel', function () {
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $bottom = visit('/pos')->resize(1440, 960)->script("Math.round(document.querySelector('main aside').getBoundingClientRect().bottom)");

    expect($bottom)->toBeBetween(940, 946);
});

it('shows the sidebar toggle tab without hover and toggles it', function (int $w) {
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));
    $tab = "document.querySelector('[data-sidebar=header] [data-sidebar=trigger]')";
    $state = "document.querySelector('[data-slot=sidebar]').dataset.state";

    $page = visit('/dashboard')->resize($w, 960);
    $page->script('new Promise((r) => setTimeout(r, 400))');
    $initial = $page->script("$state");
    $m = json_decode($page->script("(() => { const r = $tab.getBoundingClientRect(); const s = document.querySelector('[data-sidebar=sidebar]').getBoundingClientRect(); return JSON.stringify({ w: r.width, h: r.height, out: Math.round(r.right - s.right), op: getComputedStyle($tab).opacity, vis: getComputedStyle($tab).visibility }); })()"), true);
    expect($m)->toMatchArray(['w' => 24, 'h' => 48, 'out' => 12, 'op' => '1', 'vis' => 'visible']);
    $label = $page->script("$tab.getAttribute('aria-label')");
    expect($label)->toBe($initial === 'expanded' ? 'Collapse sidebar' : 'Expand sidebar');

    $page->click('[data-sidebar=header] [data-sidebar=trigger]');
    $page->script('new Promise((r) => setTimeout(r, 400))');
    expect($page->script("$state"))->not->toBe($initial);
    expect($page->script("$tab.getAttribute('aria-label')"))->not->toBe($label);

    // keyboard: focusable, Enter toggles back
    $page->script("$tab.focus()");
    expect($page->script("document.activeElement === $tab"))->toBeTrue();
    $page->keys('[data-sidebar=header] [data-sidebar=trigger]', 'Enter');
    $page->script('new Promise((r) => setTimeout(r, 400))');
    expect($page->script("$state"))->toBe($initial);
})->with([1440, 1024]);

it('collapses the sidebar to icons on tablets and opens it as a sheet on phones', function (int $w, int $h) {
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/dashboard')->resize($w, $h);
    $page->script("new Promise((r) => setTimeout(r, 400))");
    $card = fn () => json_decode($page->script("(() => { const e = document.querySelector('[data-sidebar=sidebar]'); if (!e) return 'null'; const r = e.getBoundingClientRect(); return JSON.stringify([r.x, r.width].map(Math.round)); })()"), true);

    if ($w >= 768) {
        expect($card())->toBe([18, 80]);
    } else {
        expect($card())->toBeNull();
        $page->click('[data-sidebar=trigger]');
        $page->script("new Promise((r) => setTimeout(r, 600))");
        expect($card())->toBe([0, 280]);
    }
})->with([[1024, 768], [768, 1024], [390, 844]]);

// Icon mode hides the sub menus, so each group icon opens a flyout with the group's links.
it('reaches group children from the collapsed tablet sidebar', function (string $role, string $group, string $link, string $path) {
    $user = User::factory()->create(['username' => "{$role}-tablet"])->assignRole($role);
    $this->actingAs($user);

    $page = visit('/dashboard')->resize(1024, 768);
    $page->script('new Promise((r) => setTimeout(r, 400))');
    $page->click("button[aria-label=\"{$group}\"]")->click("[role=menuitem]:has-text(\"{$link}\")")->assertPathIs($path);
})->with([
    'kasir POS menu' => ['Kasir', 'POS', 'POS Menu', '/pos'],
    'owner stock history' => ['Owner', 'Master Data', 'Stock History', '/stock-history'],
]);
