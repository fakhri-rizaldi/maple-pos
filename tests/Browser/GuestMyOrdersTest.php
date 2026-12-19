<?php

use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($this->tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $this->t4 = Table::firstWhere('name', 'T4');
});

it('adds from anywhere on a guest card, takes takeaway from the phone and lists only this phone\'s orders', function () {
    MenuItem::firstWhere('name', 'Garden Salad')->update(['is_available' => false]);
    $noDialog = "document.querySelector('[role=dialog]') === null";

    $phone = visit("/t/{$this->t4->qr_token}")->resize(390, 844)->assertDontSee("My table's bill")->assertDontSee('My orders')
        // A sold-out card does not react.
        ->click('p:text-is("Garden Salad")')->assertScript($noDialog)
        // Tapping the card (its name, not the Add button) is the same as Add: one tap, one line.
        ->click('p:text-is("French Fries")')->click('[role=dialog] button:has-text("Add ·")')
        ->assertSee('Cart · 1')
        ->click('button:has-text("Cart · 1")')->click('internal:role=switch[name="Takeaway French Fries"i]')
        ->fill('internal:label="Your name"i', 'Rina')->click('Send order')->assertSee('waiting to be accepted');

    expect(OrderLine::where('name', 'French Fries')->sole())->qty->toBe(1)->takeaway->toBeTrue();
    $rina = Order::firstWhere('ordered_by', 'Rina');
    expect($rina->device_id)->not->toBeNull();

    // A second phone at the same table orders too.
    $andi = OrderService::place(['type' => 'dine_in', 'table_id' => $this->t4->id, 'guest_name' => 'Andi', 'device_id' => 'another-phone',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Strawberry Cupcake')->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
    OrderService::accept($rina, $this->tazrin);
    OrderService::accept($andi, $this->tazrin);

    $phone->navigate("/t/{$this->t4->qr_token}")->assertSee('My orders')->assertSee('1 × French Fries')->assertSee('Takeaway')->assertSee('Your total')
        ->assertDontSee('1 × Strawberry Cupcake')->assertDontSee("My table's bill")->assertNoJavaScriptErrors();

    // The cashier sees who placed each order on the bill.
    actingAsDemo('tazrin');
    visit('/pos')->resize(1440, 960)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')
        ->assertSee('Order 1 · Rina · ')->assertSee("Order 2 · Andi · {$andi->created_at->setTimezone('Asia/Jakarta')->format('H:i')} · QR")->assertNoJavaScriptErrors();
});
