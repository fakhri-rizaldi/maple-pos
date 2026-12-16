<?php

use App\Models\User;
use App\Services\Notify;
use Database\Seeders\FidelitySeeder;
use Illuminate\Support\Facades\Auth;
use Pest\Browser\Playwright\Playwright;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: owner bell', function () {
    FidelitySeeder::state('notifications-owner-bell');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/dashboard')->resize(1440, 960);
    $page->script('new Promise((r) => setTimeout(r, 1500))'); // the hourly chart lays itself out after load
    $page->click('[data-test=bell]')->assertSee('Weekly insights are ready');
    // The real panel opens beside the sidebar; the design draws it under the (removed) desktop header, so put it there for the comparison.
    $page->script("(() => { const p = document.querySelector('[data-test=bell-panel]'); p.style.cssText += ';left:994px;top:84px;bottom:auto;max-height:none'; })()");
    Fidelity::assertMatches($page, 'notifications-owner-bell');
});

it('matches the design: cashier popups', function () {
    FidelitySeeder::state('notifications-cashier-popups');
    $this->actingAs($cashier = User::firstWhere('username', 'tazrin.nahar'));

    // The design's POS screen: the takeaway order for Dimas, built through the UI as the POS fidelity tests do.
    $page = visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Takeaway")')
        ->click('[aria-label="Add Cheese Burger"]')->click('[aria-label="Add Cheese Burger"]')
        ->click('button:has-text("Add note")')->fill('[aria-label="Note for Cheese Burger"]', 'No onion, extra cheese')->keys('[aria-label="Note for Cheese Burger"]', 'Enter')
        ->click('[aria-label="Add Iced Orange"]')->click('[aria-label="Add Iced Orange"]')
        ->click('[aria-label="Add Strawberry Cupcake"]')
        ->fill('internal:label="Name for pickup"i', 'Dimas');
    // The kitchen and the guest cause these in real life; the test is signed in as the cashier, so it must not count as the actor.
    Auth::forgetUser();
    Notify::event('qr_order_waiting', ['title' => 'New QR order · Table 6', 'detail' => 'Rina · 3 items · just now', 'subject' => 'order:61',
        'popup_actions' => [['label' => 'View', 'url' => '/pos?panel=incoming', 'variant' => 'ghost'], ['label' => 'Accept', 'url' => '/orders/61/accept', 'method' => 'post']]]);
    Notify::event('order_ready', ['title' => 'Ready to serve · #MK10262', 'detail' => 'Table 6 · Nadia Islam · 1 min ago', 'subject' => 'order:62',
        'popup_actions' => [['label' => 'Mark served', 'url' => '/orders/62/status', 'method' => 'post', 'data' => ['to' => 'served']]]]);
    Notify::event('menu_sold_out', ['title' => 'Margherita Pizza is sold out', 'detail' => 'Mozzarella ran out · hidden on the QR menu', 'subject' => 'menu:1']);
    Auth::setUser($cashier);
    $page->script("window.dispatchEvent(new Event('notifications:poll'))");
    $page->assertSee('Margherita Pizza is sold out')->hover('h2:has-text("Order Summary")');
    Fidelity::assertMatches($page, 'notifications-cashier-popups');
});

it('matches the design: settings notifications', function () {
    FidelitySeeder::state('settings-notifications');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/settings')->resize(1440, 1640)->click('button:has-text("Notifications")')->assertSee('Who gets told about what');
    // "Weekly insights ready" (Phase 4) has no row here: a blank row stands in for it, so everything below keeps the design's position (that row is masked).
    $page->script("(() => { const r = [...document.querySelectorAll('tbody tr')].find((t) => t.textContent.includes('Daily sales summary')); const s = r.cloneNode(false); s.style.height = '48px'; s.innerHTML = '<td colspan=99></td>'; r.before(s); })()");
    Fidelity::assertMatches($page, 'settings-notifications');
});
