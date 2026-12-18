<?php

use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;
use Pest\Browser\Playwright\Playwright;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

it('blocks Kasir and Dapur from Owner pages', function () {
    visit('/login')->resize(1024, 768)
        ->fill('username', 'tazrin')->type('input[aria-label="Digit 1 of 6"]', '123456')
        ->assertPathIsNot('/login')
        ->navigate('/users')->assertSee('403');

    actingAsDemo('budi');
    visit('/menu')->assertSee('403');
});

it('keeps a guest to their own table', function () {
    $t4 = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], null, (string) Str::uuid());

    visit('/t/'.Table::firstWhere('name', 'T1')->qr_token."/orders/{$t4->id}")->resize(390, 844)->assertSee('404');
});

it('stops a guest page calmly once the table QR code changes', function () {
    $t4 = Table::firstWhere('name', 'T4');
    $page = visit("/t/{$t4->qr_token}")->resize(390, 844)
        ->click('[aria-label="Add French Fries"]')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 1")')->fill('internal:label="Your name"i', 'Rina')->click('Send order')
        ->assertSee('Sent to the cashier, waiting to be accepted');

    $t4->regenerateToken();

    // The status page polls every 10 s: wait for that poll (no sleep), then it stops with a message, no error modal.
    $timeout = Playwright::timeout();
    Playwright::setTimeout(15_000);
    try {
        $page->assertSee("This table's QR code changed. Please ask the staff.");
    } finally {
        Playwright::setTimeout($timeout);
    }
    $page->assertNotPresent('iframe')->assertNoJavaScriptErrors();
});

it('records one payment when Pay is double-clicked', function () {
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], $tazrin, (string) Str::uuid());

    visit('/pos')->resize(1024, 768)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')->click('Exact')
        ->click('button:has-text("Pay Rp")', ['clickCount' => 2])
        ->assertSee('PAID');

    expect(Payment::count())->toBe(1);
});
