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

it('keeps the cashier\'s cart, typed name and dialogs when a QR popup is used: View twice, then Accept', function () {
    $this->seed(Database\Seeders\DemoSeeder::class);
    alwaysOpen();
    App\Services\ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Illuminate\Support\Str::uuid());
    $table = fn (string $n) => App\Models\Table::firstWhere('name', $n);
    $burger = App\Models\MenuItem::firstWhere('name', 'Cheese Burger');
    $qr = fn (string $guest, string $t) => App\Services\OrderService::place(['type' => 'dine_in', 'table_id' => $table($t)->id, 'guest_name' => $guest, 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1]]], null, (string) Illuminate\Support\Str::uuid());
    $poll = fn ($page) => $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $intact = fn ($page) => $page->script("Array.from(document.querySelectorAll('input')).some((i) => i.value === 'Dimas') && document.body.innerText.includes('Cheese Burger')");

    $page = visit('/pos')->resize(1280, 800)
        ->click('internal:role=button[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimas');
    expect($intact($page))->toBeTrue();

    $qr('Rina', 'T4');
    $poll($page);
    $page->assertSee('New QR order')->click('[data-test=popup] button:has-text("View")')->assertSee('Rina · first order');
    expect($intact($page))->toBeTrue();

    // A second View, after the panel was closed, opens it again.
    $page->keys('[role=dialog]', 'Escape')->assertDontSee('Rina · first order');
    $qr('Sari', 'T3');
    $poll($page);
    $page->assertSee('New QR order')->click('[data-test=popup] button:has-text("View")')->assertSee('Sari · first order');
    expect($intact($page))->toBeTrue();

    // Accepting from a popup changes the order, not the cashier's screen.
    $page->keys('[role=dialog]', 'Escape');
    $qr('Tono', 'T2');
    $poll($page);
    $page->assertSee('New QR order')->click('[data-test=popup] button:has-text("Accept")')->assertSee('sent to the kitchen');
    expect($intact($page))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('shows a second popup for the same subject (a restock, then sold out again)', function () {
    $this->actingAs($this->owner);
    $poll = fn ($page) => $page->script("window.dispatchEvent(new Event('notifications:poll'))");

    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    Notify::event('menu_sold_out', ['title' => 'Mozzarella is sold out', 'subject' => 'soldout:5'], 'soldout:5:1');
    $poll($page);
    $page->assertSee('Mozzarella is sold out')->click('[data-test=popup] button:has-text("OK")');
    Notify::event('menu_sold_out', ['title' => 'Mozzarella is sold out again', 'subject' => 'soldout:5'], 'soldout:5:2');
    $poll($page);
    $page->assertSee('Mozzarella is sold out again');
});

it('picks up a push that arrives while a poll is still running, without waiting for the next tick', function () {
    $this->actingAs($this->owner);
    $page = visit('/dashboard')->resize(1440, 960)->assertSee('Dashboard');
    // The first poll's answer is held back: the push comes in while it runs.
    $page->script("(() => { const f = window.fetch; window.fetch = (...a) => f(...a).then((r) => new Promise((ok) => setTimeout(() => ok(r), 1500))); })()");
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $page->script('new Promise((r) => setTimeout(r, 400))'); // lets the server answer (empty); the browser keeps holding that answer
    Notify::event('menu_sold_out', ['title' => 'Arrived during a poll'], 'during');
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");

    $page->assertSee('Arrived during a poll'); // the regular tick is 10 s away
});

it('shows the highlight and the banner for a new ticket to everyone on the Kitchen Display; only the sound follows the matrix', function () {
    $this->seed(Database\Seeders\DemoSeeder::class);
    alwaysOpen();
    $tazrin = actingAsDemo('tazrin');
    App\Services\ShiftService::open($tazrin, 500_000, (string) Illuminate\Support\Str::uuid());
    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    expect(NotifyEvents::receives($owner, 'new_order_to_cook'))->toBeFalse();
    $this->actingAs($owner);

    $page = visit('/kitchen')->resize(1280, 800)->assertSee('Kitchen Display');
    App\Services\OrderService::place(['type' => 'dine_in', 'table_id' => App\Models\Table::firstWhere('name', 'T2')->id, 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => App\Models\MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1]]], $tazrin, (string) Illuminate\Support\Str::uuid());
    foreach ([1, 2, 3] as $_) {
        $page->script('new Promise((r) => setTimeout(r, 4000))'); // the list is polled every 10 s
    }

    $page->assertSee('New order ·');
});
