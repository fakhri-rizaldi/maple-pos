<?php

use App\Models\Bill;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Table;
use App\Services\BillMath;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

it('takes a guest QR order through the kitchen to a split cash payment', function () {
    $this->seed(DemoSeeder::class);
    $cheddar = Ingredient::firstWhere('name', 'Cheddar slice');
    $cheddarBefore = (float) $cheddar->stock_qty;
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());

    // Guest at T4 on a phone: Iced Orange (Iced) + Cheese Burger (Extra cheese).
    visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(390, 844)
        ->click('[aria-label="Add Iced Orange"]')->click('Iced')->click('[role=dialog] button:has-text("Add ·")')
        ->click('[aria-label="Add Cheese Burger"]')->click('Extra cheese')->click('[role=dialog] button:has-text("Add ·")')
        ->click('button:has-text("Cart · 2")')
        ->fill('internal:label="Your name"i', 'Rina')
        ->click('Send order')
        ->assertSee('Sent to the cashier, waiting to be accepted')
        ->assertNoJavaScriptErrors();

    // Cashier accepts on a landscape tablet.
    actingAsDemo('tazrin');
    $pos = visit('/pos')->resize(1024, 768)
        ->click('button:has-text("Incoming")')->assertSee('Rina · first order')
        ->click('button:has-text("Accept")')->assertSee('No new orders');

    // Kitchen starts and readies it.
    actingAsDemo('budi');
    visit('/kitchen')->resize(1024, 768)
        ->click('button:has-text("Start")')->assertSeeIn('[aria-label="Cooking"]', 'Extra cheese')
        ->click('[aria-label="Cooking"] button:has-text("Ready")')->assertSeeIn('[aria-label="Ready"]', 'Extra cheese');

    // Cashier serves it, then a second guest at T4 orders fries at the counter.
    actingAsDemo('tazrin');
    $pos->navigate('/pos')
        ->click('button:has-text("Ready")')->click('Mark as served')->assertSee('Nothing ready')
        ->keys('[role=dialog]', 'Escape')
        ->click('[aria-label="Add French Fries"]')
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T4 · Main hall"s]')
        ->fill('internal:label="Guest name"i', 'Andi')
        ->click('Send to kitchen')->assertSee('Add menu items to start an order.');

    // Split by item: Rina's two lines with 10% off the burger and 10% off the bill.
    $pos->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s]')
        ->click('internal:role=switch[name="Split bill"i]')->click('internal:role=checkbox[name="French Fries"i]')
        ->fill('[aria-label="Discount for Cheese Burger"]', '10%')
        ->fill('[aria-label="Discount for the whole bill"]', '10%')
        ->click('internal:role=radio[name="Cash"i]')->click('Exact')->click('button:has-text("Pay Rp")');

    $rina = BillMath::quote([['amount' => 25_000, 'discount' => 0], ['amount' => 40_000, 'discount' => 4_000]], 'percent', 10, 10, 0, 100);
    expect($rina['total'])->toBe(60_400);
    $pos->assertSee('PAID')
        ->assertSee('-4.000')->assertSee('-'.number_format($rina['bill_discount'], 0, ',', '.'))
        ->assertSee('Rp '.number_format($rina['total'], 0, ',', '.'));

    // Andi pays the rest; the bill closes.
    $pos->navigate('/pos')->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s]')
        ->click('internal:role=radio[name="Cash"i]')->click('Exact')->click('button:has-text("Pay Rp")')
        ->assertSee('Rp '.number_format(BillMath::quote([['amount' => 22_000, 'discount' => 0]], null, 0, 10, 0, 100)['total'], 0, ',', '.'))
        ->assertNoJavaScriptErrors();

    expect(Bill::firstWhere('type', 'dine_in')->status)->toBe('paid')
        ->and((float) $cheddar->fresh()->stock_qty)->toBe($cheddarBefore - 2);
});

it('pays a table bill from the recap when the cashier cannot give discounts', function () {
    $this->seed(DemoSeeder::class);
    Role::findByName('Kasir')->revokePermissionTo('pos.discount');
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1], ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1]]], $tazrin, (string) Str::uuid());

    visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('internal:role=button[name="Pay"s]')
        ->assertSee('Total due')->assertDontSee('Discount (whole bill)')
        // Split bill: untick the salad and the fries alone are due (Rp 22.000 + 10% = Rp 24.200).
        ->click('internal:role=switch[name="Split bill"i]')->click('internal:role=checkbox[name="Garden Salad"i]')->assertSee('Rp 24.200')
        ->click('Exact')->click('button:has-text("Confirm cash payment")')
        ->assertSee('PAID')->assertNoJavaScriptErrors();

    expect(Payment::sum('total'))->toBe(24_200);
});
