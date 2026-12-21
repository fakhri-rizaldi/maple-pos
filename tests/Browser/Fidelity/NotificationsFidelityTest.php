<?php

use App\Models\User;
use App\Services\Notify;
use Database\Seeders\FidelitySeeder;
use Illuminate\Support\Facades\Auth;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: owner bell', function () {
    FidelitySeeder::state('notifications-owner-bell');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/dashboard')->resize(1440, 960);
    $page->script('new Promise((r) => setTimeout(r, 1500))'); // the hourly chart lays itself out after load
    // Dashboard cards replace the banner; the design still draws the banner in that slot (same swap as DashboardFidelityTest).
    $page->script(<<<'JS'
    (() => {
        const row = document.querySelector('[data-test=card-promos]').parentElement;
        row.style.display = 'block';
        row.innerHTML = '<div class="relative flex h-[253px] flex-col items-start gap-3 overflow-hidden rounded-xl bg-[#FCEFE3] pt-10 pl-8 text-neutral-950"><h2 class="text-display">Good Food,<br>Good <span class="text-maple-700">Mood!</span></h2><p class="text-body-lg">Delicious meals, delivered with love.</p><span class="inline-flex h-11 items-center gap-2 rounded-full bg-primary px-6 text-body-strong text-primary-foreground">View Menu →</span></div>';
    })()
    JS);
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
        ->click('internal:role=button[name="Takeaway"s]')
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
    // R4 #3a: badge not in the design
    $page->script("document.querySelectorAll('[aria-label\$=\"open bills\"]').forEach((e) => e.style.display = 'none')");
    Fidelity::assertMatches($page, 'notifications-cashier-popups');
});

it('matches the design: settings notifications', function () {
    FidelitySeeder::state('settings-notifications');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/settings')->resize(1440, 1640)->click('button:has-text("Notifications")')->assertSee('Who gets told about what');
    // R4 #3b: events not in the design
    $page->script("document.querySelectorAll('[aria-label^=\"New open bill:\"], [aria-label^=\"Items added to an open bill:\"]').forEach((e) => e.closest('tr').style.display = 'none')");
    Fidelity::assertMatches($page, 'settings-notifications');
});
