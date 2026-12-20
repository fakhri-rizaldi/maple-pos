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
    alwaysOpen();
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

    // Cashier serves it, then someone at T4 orders fries at the counter.
    actingAsDemo('tazrin');
    $pos->navigate('/pos')
        ->click('button:has-text("Ready")')->click('Mark as served')->assertSee('Nothing ready')
        ->keys('[role=dialog]', 'Escape')
        ->click('[aria-label="Add French Fries"]')
        ->click('[aria-label="Table"]')->click('internal:role=option[name="T4 ● Rina"s]')
        ->assertSee("Open bill · this order is added to Rina's bill") // T4 is Rina's: no name to type
        ->click('Send to kitchen')->assertSee('Add menu items to start an order.');

    // Split by item: Rina's two lines go to Guest 1, Andi's fries to Guest 2 (no discounts once a bill is split).
    $assign = fn (string $line, int $guest) => "internal:role=button[name=\"Assign $line (1 of 1) to Guest $guest\"s]";
    $rina = BillMath::quote([['amount' => 25_000, 'discount' => 0], ['amount' => 40_000, 'discount' => 0]], null, 0, 10, 0, 100);
    $andi = BillMath::quote([['amount' => 22_000, 'discount' => 0]], null, 0, 10, 0, 100);
    $pos->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=switch[name="Split bill"i]')
        ->click($assign('Iced Orange', 1))->click($assign('Cheese Burger', 1))->click($assign('French Fries', 2))
        ->click('internal:role=button[name="Pay Guest 1"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('Paid · Cash')->assertSee('Pay Guest 2');
    expect($rina['total'])->toBe(71_500);

    // Andi pays his share; the bill closes and the summary lists both payments.
    $pos->click('internal:role=button[name="Pay Guest 2"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('T4 bill is paid')->assertSee('Rp '.number_format($rina['total'], 0, ',', '.'))->assertSee('Rp '.number_format($andi['total'], 0, ',', '.'))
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
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->assertSee('Total due')->assertDontSee('Discount (whole bill)')
        // Split bill: the fries go to Guest 1 and the salad to Guest 2; Guest 1 pays Rp 22.000 + 10% = Rp 24.200 and the dialog stays open.
        ->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign French Fries (1 of 1) to Guest 1"s]')->click('internal:role=button[name="Assign Garden Salad (1 of 1) to Guest 2"s]')
        ->click('internal:role=button[name="Pay Guest 1"s]')->assertSee('Rp 24.200')
        ->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('Pay Guest 2')->assertNoJavaScriptErrors();

    expect(Payment::sum('total'))->toBe(24_200);
});

it('splits a table bill by item: each guest pays their own items, the last guest closes the bill', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1], ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1]]], $tazrin, (string) Str::uuid());

    visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=switch[name="Split bill"i]')
        ->click('internal:role=button[name="Assign French Fries (1 of 1) to Guest 1"s]')->click('internal:role=button[name="Assign Garden Salad (1 of 1) to Guest 2"s]')
        ->click('internal:role=button[name="Pay Guest 1"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('Paid · Cash')
        ->assertPresent('[aria-label="Assign Garden Salad (1 of 1) to Guest 1"]:disabled') // a guest who paid takes no more items
        ->click('internal:role=button[name="Pay Guest 2"s]')->click('Exact')->click('button:has-text("Confirm")')
        ->assertSee('bill is paid')->assertNoJavaScriptErrors();

    expect(Payment::pluck('total')->all())->toBe([24_200, 35_200])->and(Bill::firstWhere('type', 'dine_in')->status)->toBe('paid');
});

it('makes the cashier start a shift on the POS before an order can go to the kitchen', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('tazrin');

    // The prompt opens on entry; closing it leaves the banner, whose button is the path under test.
    $page = visit('/pos')->resize(1440, 900)
        ->keys('[role=dialog]', 'Escape')
        ->assertSee('No shift is open. Start one to take orders.')
        ->click('button:has-text("Start shift")')
        ->fill('internal:label="Opening cash in the drawer"i', '500000')
        ->click('internal:role=dialog >> button:has-text("Start shift")')
        ->assertDontSee('No shift is open');

    expect(ShiftService::current()->opening_cash)->toBe(500_000);
    $page->click('button:has-text("Add") >> nth=0')->assertSee('Send to kitchen');
});

it('shows QRIS and Debit as disabled methods next to Cash, with and without discounts', function (bool $discount) {
    $this->seed(DemoSeeder::class);
    $discount || Role::findByName('Kasir')->revokePermissionTo('pos.discount');
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => MenuItem::firstWhere('name', 'Garden Salad')->id, 'qty' => 1, 'choice_ids' => []]]], $tazrin, (string) Str::uuid());

    $page = visit('/pos')->resize(1024, 768)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')->assertSee('Payment method');
    $radios = "[...document.querySelectorAll('[role=dialog] [aria-label=\\'Payment method\\'] [role=radio]')]"; // R2 #16: the discount fields hold Rp / % radios too
    $page->assertScript("$radios.map((r) => r.textContent.trim().match(/QRIS|Cash|Debit/)[0] + (r.disabled ? ' off' : ' on')).join() === 'QRIS off,Cash on,Debit off'")
        // The pay button stays reachable without scrolling on a landscape tablet.
        ->assertScript("(() => { const d = document.querySelector('[role=dialog]'); return d.scrollHeight <= d.clientHeight + 1; })()");
    $page->screenshot(false, 'payment-methods-'.($discount ? 'discount' : 'recap'));
})->with(['with discounts' => true, 'without' => false]);

it('fills and locks the guest of a table in use, and frees them on a free table', function () {
    $this->seed(DemoSeeder::class);
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T1')->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1, 'choice_ids' => []]]], $tazrin, (string) Str::uuid());
    $field = "document.querySelector('aside input[maxlength=\"100\"]')";
    $pick = fn ($page, string $table) => $page->click('[aria-label="Table"]')->click('internal:role=option[name="'.$table.'"s]');

    $page = $pick(visit('/pos')->resize(1440, 900), 'T1 ● Rina')
        ->assertScript("$field.value === 'Rina' && $field.disabled")->assertSee("added to Rina's bill");
    $pick($page, 'T2 · Main hall')->assertScript("$field.value === '' && !$field.disabled")->assertDontSee('is added to');
    $pick($page, 'T1 ● Rina')->click('[aria-label="Add Garden Salad"]')->click('Send to kitchen')->assertSee('Add menu items to start an order.');

    expect(Bill::where('status', 'open')->sole()->orders()->count())->toBe(2);
});

it('takes an optional phone for a dine-in guest and shows it on the next order', function () {
    $this->seed(DemoSeeder::class);
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $phone = 'internal:label="Phone (optional)"i';
    $value = "document.querySelector('aside input[type=tel]')";

    $page = visit('/pos')->resize(1440, 900)->click('[aria-label="Table"]')->click('internal:role=option[name="T1 ·"i]')
        ->fill('internal:label="Guest name"i', 'Fakhri')->fill($phone, '123')->assertSee('Use 08')->fill($phone, '0812 7788 9900')
        ->click('[aria-label="Add Garden Salad"]')->click('Send to kitchen')->assertSee('Add menu items to start an order.');
    expect(App\Models\Customer::firstWhere('phone', '6281277889900')->name)->toBe('Fakhri');

    $page->click('[aria-label="Table"]')->click('internal:role=option[name="T1 ● Fakhri"s]')->assertScript("$value.value === '•••• 9900' && $value.disabled");
});

it('keeps every menu card in line, and shows the category icon for items without a photo', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    MenuItem::firstWhere('name', 'Iced Orange')->update(['description' => null]);
    MenuItem::whereIn('name', ['Garden Salad', 'Iced Orange', 'French Fries', 'Strawberry Cupcake'])->update(['photo_path' => null]);
    actingAsDemo('tazrin');
    $icons = fn (string $card) => "Object.fromEntries([...document.querySelectorAll('[aria-label^=\"Add \"]')].filter((b) => b.closest('$card').querySelector('[data-test=no-photo]')).map((b) => [b.ariaLabel.slice(4), b.closest('$card').querySelector('[data-test=no-photo] svg').getAttribute('class').match(/lucide-(cup-soda|cake-slice|popcorn)/)?.[1] ?? 'cutlery']))";
    $expected = ['French Fries' => 'popcorn', 'Garden Salad' => 'cutlery', 'Iced Orange' => 'cup-soda', 'Strawberry Cupcake' => 'cake-slice'];

    $page = visit('/pos')->resize(1440, 900)->assertSee('Garden Salad');
    // Distance from the Add button to the bottom of its card, the same on every card.
    $page->assertScript("new Set([...document.querySelectorAll('[aria-label^=\"Add \"]')].map((b) => Math.round(b.closest('.shadow-e1').getBoundingClientRect().bottom - b.getBoundingClientRect().bottom))).size === 1");
    $seen = (array) $page->script($icons('.shadow-e1'));
    ksort($seen);
    expect($seen)->toBe($expected);
    $page->assertNoJavaScriptErrors();

    $guest = visit('/t/'.Table::firstWhere('name', 'T4')->qr_token)->resize(390, 844)->assertSee('Garden Salad');
    $seen = (array) $guest->script($icons('.shadow-e1'));
    ksort($seen);
    expect($seen)->toBe($expected);
});

it('counts the open bills on the Open bills button', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    $kasir = actingAsDemo('tazrin');
    ShiftService::open($kasir, 500_000, (string) Str::uuid());
    $item = MenuItem::firstWhere('name', 'French Fries');
    foreach (['T1', 'T2'] as $t) {
        OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', $t)->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $item->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());
    }

    visit('/pos')->resize(1024, 768)->assertPresent('[aria-label="2 open bills"]')->assertNoJavaScriptErrors();
});

it('asks before taking payment on a bill whose food is not served yet', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $o = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $tazrin, (string) Str::uuid());
    $o->forceFill(['status' => 'cooking'])->save();

    visit('/pos')->resize(1440, 960)
        ->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')
        ->assertSee('Not served yet')->assertSee('2 items not served yet (2 Cooking). Take payment now?')
        ->click('Cancel')->assertDontSee('Not served yet')->assertDontSee('Payment method')
        ->click('internal:role=button[name="Pay bill"s]')
        ->click('Take payment')->assertSee('Payment method')->assertNoJavaScriptErrors();
});
