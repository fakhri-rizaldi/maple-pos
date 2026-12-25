<?php

use App\Models\Setting;
use Database\Seeders\DemoSeeder;

it('pays a takeaway and follows its pickup number on the TV until it is picked up', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen(); // the TV lists orders in opening hours only
    actingAsDemo('tazrin');

    $page = visit('/dashboard')->resize(1024, 768)
        ->click('button:has-text("Start shift")')->click('Rp 500.000')->click('[role=dialog] button:has-text("Start shift")')->assertSee('Shift active');

    $page->navigate('/pos')
        ->click('internal:role=button[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")')
        ->fill('internal:label="Name for pickup"i', 'Dimas')
        ->click('button:has-text("Pay now")')
        ->click('Exact')->click('button:has-text("Pay Rp")')
        ->assertSee('Pickup number')->assertSee('T-001')->click('Print receipt') // the dialog stays on /pos; its Print action opens the receipt
        ->assertSee('T-001 · Dimas')->assertSee('PAID');

    $tv = visit('/queue?token='.Setting::get('queue_display_token'))->resize(1920, 1080)
        ->assertSeeIn('[aria-label="Preparing"]', 'T-001');

    actingAsDemo('budi');
    visit('/kitchen')->click('button:has-text("Start")')->click('[aria-label="Cooking"] button:has-text("Ready")')
        ->assertSeeIn('[aria-label="Ready"]', 'Dimas');

    $tv->refresh()->assertSeeIn('[aria-label="Ready for pickup"]', 'T-001')->assertDontSeeIn('[aria-label="Preparing"]', 'T-001');

    actingAsDemo('tazrin');
    $page->navigate('/pos')->click('button:has-text("Ready")')->assertSee('Call "T-001, Dimas" at the counter')
        ->click('Picked up')->assertSee('Nothing ready');

    $tv->refresh()->assertDontSee('T-001')->assertNoJavaScriptErrors();
});

it('shows no Service row on a takeaway order when service on takeaway orders is off, and one when on', function (bool $on) {
    $this->seed(DemoSeeder::class);
    Setting::put('service_rate', 5);
    Setting::put('service_on_takeaway_orders', $on);
    actingAsDemo('tazrin');

    $page = visit('/dashboard')->resize(1024, 768)
        ->click('button:has-text("Start shift")')->click('Rp 500.000')->click('[role=dialog] button:has-text("Start shift")')->assertSee('Shift active');
    $page->navigate('/pos')
        ->click('internal:role=button[name="Takeaway"s]')
        ->click('[aria-label="Add Cheese Burger"]')->click('[role=dialog] button:has-text("Add ·")');
    $on ? $page->assertSee('Service 5%') : $page->assertDontSee('Service 5%');
    $page->fill('internal:label="Name for pickup"i', 'Dimas')->click('button:has-text("Pay now")');
    $on ? $page->assertSee('Service 5%') : $page->assertDontSee('Service 5%');
    $page->assertNoJavaScriptErrors();
})->with([true, false]);
