<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Notify;
use App\Services\NotifyEvents;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->owner = tap(User::factory()->create(['name' => 'Boss Owner']), fn ($u) => $u->assignRole('Owner'));
});

it('opens the bell with the right items and count, and marks everything read', function () {
    Notify::event('opname_waiting', ['title' => 'Stock opname waiting for approval', 'detail' => 'SO-0012', 'subject' => 'opname:12', 'action' => ['label' => 'Review', 'url' => '/stock-opname/12']]);
    Notify::event('daily_summary', ['title' => 'Daily sales summary', 'detail' => 'Rp 1.200.000'], 'd');
    $this->actingAs($this->owner);

    $page = visit('/dashboard')->resize(1440, 960)
        ->assertSeeIn('[data-test=bell-count]', '2')
        ->click('[data-test=bell]')
        ->assertSee('2 unread')->assertSee('Stock opname waiting for approval')->assertSee('Daily sales summary')
        ->assertSee('Needs action 1')->assertSee('Review')
        ->click('button:has-text("Mark all read")')
        ->assertSee('All caught up')
        ->assertMissing('[data-test=bell-count]');
    $page->assertNoJavaScriptErrors();
    expect(DB::table('notifications')->whereNull('read_at')->count())->toBe(0);
});

it('keeps the bell inside the screen on a phone', function () {
    Notify::event('daily_summary', ['title' => 'Daily sales summary'], 'd');
    $this->actingAs($this->owner);

    $page = visit('/dashboard')->resize(390, 800)->click('[data-test=bell]')->assertSee('Daily sales summary');
    $box = json_decode($page->script("(() => { const r = document.querySelector('[data-test=bell-panel]').getBoundingClientRect(); return JSON.stringify([r.left, r.right, r.top, r.bottom, innerWidth, innerHeight]); })()"), true);
    expect($box[0])->toBeGreaterThanOrEqual(0)->and($box[1])->toBeLessThanOrEqual($box[4])->and($box[2])->toBeGreaterThanOrEqual(0)->and($box[3])->toBeLessThanOrEqual($box[5]);
});

it('shows a popup only to a ticked role', function () {
    $kasir = tap(User::factory()->create(['name' => 'Kay Kasir']), fn ($u) => $u->assignRole('Kasir'));
    $this->actingAs($kasir);
    $fire = function ($page) {
        Auth::forgetUser();
        Notify::event('menu_sold_out', ['title' => 'Margherita Pizza is sold out', 'detail' => 'Mozzarella ran out'], 'x'.microtime());
        Auth::setUser(test()->kasir);
        $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    };
    $this->kasir = $kasir;

    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    $fire($page);
    $page->assertSee('Margherita Pizza is sold out')->assertPresent('[data-test=popup]');

    // The Owner takes Kasir off the sold-out tick: the same event no longer reaches this cashier.
    DB::table('notifications')->delete();
    Setting::put('notify_matrix', [...NotifyEvents::matrix(), 'menu_sold_out' => ['Owner', 'Dapur']]);
    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    $fire($page);
    $page->script("new Promise((r) => setTimeout(r, 800))");
    $page->assertDontSee('Margherita Pizza is sold out')->assertMissing('[data-test=popup]');
});

it('announces each fresh item once, across page changes, and loses none between visits', function () {
    $this->actingAs($this->owner);
    $poll = fn ($page) => $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $popups = fn ($page) => (int) $page->script("document.querySelectorAll('[data-test=popup]').length");
    $go = fn ($page, $href) => $page->script("document.querySelector('a[href$=\"$href\"]').click()");

    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    Notify::event('menu_sold_out', ['title' => 'Sold out A'], 'a');
    $poll($page);
    $page->assertSee('Sold out A');
    $page->click('[data-test=popup] button:has-text("OK")')->assertMissing('[data-test=popup]');

    // Navigate (the host remounts or stays), something happens in between, nothing is lost and A does not come back.
    $go($page, '/settings');
    $page->assertSee('Outlet');
    Notify::event('menu_sold_out', ['title' => 'Sold out B'], 'b');
    $poll($page);
    $page->assertSee('Sold out B');
    $poll($page);
    $page->script('new Promise((r) => setTimeout(r, 500))');
    expect($popups($page))->toBe(1);
    $page->assertDontSee('Sold out A')->assertNoJavaScriptErrors();

    // A full page load keeps the position too (sessionStorage): C, created in between, shows once; B does not replay.
    $page->click('[data-test=popup] button:has-text("OK")');
    Notify::event('menu_sold_out', ['title' => 'Sold out C'], 'c');
    $page->navigate('/dashboard');
    $poll($page);
    $page->assertSee('Sold out C')->assertDontSee('Sold out B');
});

it('does not chime or pop up for items from before the device slept', function () {
    Notify::event('menu_sold_out', ['title' => 'Sold out long ago'], 'old');
    DB::table('notifications')->update(['created_at' => now()->subHours(2)]);
    $this->actingAs($this->owner);

    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $page->script('new Promise((r) => setTimeout(r, 600))');
    $page->assertMissing('[data-test=popup]')->assertSeeIn('[data-test=bell-count]', '1');
});

it('refreshes an open bell list when an action is done elsewhere', function () {
    Notify::event('opname_waiting', ['title' => 'Opname waiting', 'subject' => 'opname:7', 'action' => ['label' => 'Review', 'url' => '/stock-opname/7']], 'o7');
    $this->actingAs($this->owner);

    $page = visit('/dashboard')->resize(1440, 960)->click('[data-test=bell]')->click('button[role=tab]:has-text("Needs action 1")')->assertSee('Opname waiting');
    Notify::done('opname:7');
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $page->assertSee('Nothing needs action.')->assertSee('Needs action 0');
});
