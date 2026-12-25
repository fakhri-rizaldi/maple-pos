<?php

use App\Models\Bill;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    alwaysOpen();
    $this->bun = stocked('Bun', 10);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1]);
    $this->extra = $this->burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift(User::factory()->create()); // staff orders below need one
    $this->other = Table::create(['name' => 'T5', 'area' => 'Main hall', 'seats' => 4]);
});

function guestPost(Table $table, array $over = [], ?string $key = null)
{
    return test()->postJson("/t/{$table->qr_token}/orders", $over + [
        'idempotency_key' => $key ?? (string) Str::uuid(),
        'guest_name' => 'Budi',
        'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []]],
    ]);
}

it('shows the menu for an active table token and 404 for unknown or inactive', function () {
    $this->get("/t/{$this->table->qr_token}")->assertOk()
        ->assertInertia(fn ($p) => $p->component('guest/menu')->where('table.name', 'T4')->has('categories'));
    $this->get('/t/nope')->assertNotFound();
    $this->table->update(['is_active' => false]);
    $this->get("/t/{$this->table->qr_token}")->assertNotFound();
});

it('lists only show_in_qr items and flags sold out ones', function () {
    $hidden = dish('Staff Meal', []);
    $hidden->update(['show_in_qr' => false]);
    $this->burger->update(['is_available' => false]);

    $this->get("/t/{$this->table->qr_token}")->assertInertia(function ($p) use ($hidden) {
        $items = collect($p->toArray()['props']['categories'])->flatMap(fn ($c) => $c['items']);
        expect($items->pluck('id'))->toContain($this->burger->id)->not->toContain($hidden->id)
            ->and($items->firstWhere('id', $this->burger->id)['sold_out'])->toBeTrue();
    });
});

it('places a waiting QR order on that table', function () {
    $key = (string) Str::uuid();
    $res = guestPost($this->table, ['guest_phone' => '+6281234567890', 'price' => 1, 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => [$this->extra->id], 'unit_price' => 1]]], $key);
    $order = Order::firstWhere('idempotency_key', $key);

    $res->assertRedirect("/t/{$this->table->qr_token}/orders/{$order->id}");
    expect($order)->source->toBe('qr')->status->toBe('waiting')
        ->and($order->bill->table_id)->toBe($this->table->id)->and($order->bill->guest_phone)->toBe('+6281234567890')
        ->and($order->lines->first()->unit_price)->toBe(40000);
    // the same key twice on the same table: one order
    guestPost($this->table, [], $key)->assertRedirect();
    expect(Order::count())->toBe(1);
});

it('validates name, phone, qty, note and line count', function (array $over, string $field) {
    guestPost($this->table, $over)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Order::count())->toBe(0);
})->with([
    'no name' => [['guest_name' => '  '], 'guest_name'],
    'long name' => [['guest_name' => str_repeat('a', 41)], 'guest_name'],
    'bad phone' => [['guest_phone' => '12345'], 'guest_phone'],
    'short phone' => [['guest_phone' => '0812345'], 'guest_phone'],
    'long phone' => [['guest_phone' => '0812345678901234'], 'guest_phone'],
    'letters phone' => [['guest_phone' => '08123abc456'], 'guest_phone'],
    'qty 0' => [['lines' => [['menu_item_id' => 1, 'qty' => 0]]], 'lines.0.qty'],
    'qty 21' => [['lines' => [['menu_item_id' => 1, 'qty' => 21]]], 'lines.0.qty'],
    'long note' => [['lines' => [['menu_item_id' => 1, 'qty' => 1, 'note' => str_repeat('x', 141)]]], 'lines.0.note'],
    'no key' => [['idempotency_key' => 'abc'], 'idempotency_key'],
    '31 lines' => [['lines' => array_fill(0, 31, ['menu_item_id' => 1, 'qty' => 1])], 'lines'],
]);

it('rejects a sold-out item and an option id from another item', function () {
    $this->burger->update(['is_available' => false]);
    guestPost($this->table)->assertUnprocessable();

    $this->burger->update(['is_available' => true]);
    $fries = dish('Fries', []);
    $foreign = $fries->optionGroups()->create(['name' => 'Salt', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Extra salt', 'price_delta' => 0, 'sort' => 0, 'is_active' => true]);
    guestPost($this->table, ['lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$foreign->id]]]])->assertUnprocessable();

    expect(Order::count())->toBe(0)->and(Bill::count())->toBe(0);
});

it('rejects an item hidden from QR', function () {
    $this->burger->update(['show_in_qr' => false]);
    guestPost($this->table)->assertUnprocessable()->assertJsonValidationErrors('lines.0.menu_item_id');
    expect(Order::count())->toBe(0);
});

it('answers 409 when the key belongs to another table or a cashier order', function () {
    $key = (string) Str::uuid();
    guestPost($this->table, [], $key)->assertRedirect();
    guestPost($this->other, [], $key)->assertConflict();

    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $cashierKey = (string) Str::uuid();
    OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'X', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1]]], $kasir, $cashierKey);
    guestPost($this->table, [], $cashierKey)->assertConflict();
    expect(Order::count())->toBe(2);
});

it('floors the unit price at zero for a large negative option delta', function () {
    $this->extra->update(['price_delta' => -999999]);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'X', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id]]]], null, (string) Str::uuid());
    expect($order->lines->first()->unit_price)->toBe(0);
});

it('shows an order\'s status only to the phone that placed it, at its own table, on its business day', function () {
    $this->withCredentials()->withCookie('maple_guest_device', 'phone-a');
    $key = (string) Str::uuid();
    guestPost($this->other, [], $key);
    $order = Order::firstWhere('idempotency_key', $key);

    $this->get("/t/{$this->table->qr_token}/orders/{$order->id}")->assertNotFound();
    $this->get("/t/{$this->other->qr_token}/orders/{$order->id}")->assertOk()
        ->assertInertia(fn ($p) => $p->component('guest/status')->where('order.status', 'waiting'));
    // Another phone at the same table guesses the id.
    $this->withCookie('maple_guest_device', 'phone-b')->get("/t/{$this->other->qr_token}/orders/{$order->id}")->assertNotFound();
    // The next business day, not even the ordering phone.
    $this->travel(1)->days();
    $this->withCookie('maple_guest_device', 'phone-a')->get("/t/{$this->other->qr_token}/orders/{$order->id}")->assertNotFound();
});

// The table's bill is never shown to guests (anyone with the table's QR can order on it): each phone sees only its own orders.
it('lists only this phone\'s orders at this table, without any phone number', function () {
    $this->withCredentials()->withCookie('maple_guest_device', 'phone-a'); // JSON requests send cookies only with credentials
    guestPost($this->table, ['guest_phone' => '081234567890']);
    guestPost($this->other); // same phone, another table
    $this->withCookie('maple_guest_device', 'phone-b');
    guestPost($this->table, ['guest_name' => 'Ani', 'guest_phone' => '089999999999']);

    $budi = Order::where('device_id', 'phone-a')->whereHas('bill', fn ($q) => $q->where('table_id', $this->table->id))->first();
    expect($budi->ordered_by)->toBe('Budi')->and(Order::firstWhere('device_id', 'phone-b')->ordered_by)->toBe('Ani');

    $this->withCookie('maple_guest_device', 'phone-a');
    $res = $this->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->has('my_orders', 1)
        ->where('my_orders.0.id', $budi->id)->where('my_orders.0.total', 70000)->where('my_orders.0.lines.0.qty', 2)->missing('my_orders.0.device_id'));
    expect(json_encode($res->viewData('page')))->not->toContain('0812345')->not->toContain('0899999')->not->toContain('Ani');
    $this->get("/t/{$this->table->qr_token}/orders/{$budi->id}")->assertInertia(fn ($p) => $p->has('my_orders', 1));
    $this->get("/t/{$this->table->qr_token}/bill")->assertNotFound();

    $this->withCookie('maple_guest_device', 'phone-c');
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->has('my_orders', 0));
});

it('gives a new phone a device cookie and remembers its order', function () {
    $cookie = collect($this->get("/t/{$this->table->qr_token}")->headers->getCookies())->first(fn ($c) => $c->getName() === 'maple_guest_device');
    expect($cookie)->not->toBeNull();
    guestPost($this->table); // a phone that somehow has no cookie still orders; it gets one with the answer
    expect(Order::first()->device_id)->toBeString()->not->toBe('');
});

it('takes takeaway lines from the phone and charges no service on them', function () {
    Setting::put('service_rate', 5);
    $key = (string) Str::uuid();
    guestPost($this->table, ['lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [], 'takeaway' => true], ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $key)->assertRedirect();
    $order = Order::firstWhere('idempotency_key', $key);
    expect($order->lines()->orderBy('id')->pluck('takeaway')->all())->toBe([true, false]);

    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    OrderService::accept($order, $kasir);
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $kasir);
    expect($payment)->subtotal->toBe(70000)->service->toBe(1750); // 5% of the dine-in 35.000 only
});

it('tells the cashier who placed each order on a bill', function () {
    $kasir = tap(User::factory()->create(['name' => 'Tazrin']), fn ($u) => $u->assignRole('Kasir'));
    $first = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());
    guestPost($this->table, ['guest_name' => 'Andi']);
    OrderService::accept(Order::where('source', 'qr')->first(), $kasir);

    expect($first->ordered_by)->toBe('Tazrin')->and($first->device_id)->toBeNull();
    $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('open_bills.0.guest_name', 'Budi')
        ->where('open_bills.0.orders.0.ordered_by', 'Tazrin')->where('open_bills.0.orders.0.source', 'cashier')
        ->where('open_bills.0.orders.1.ordered_by', 'Andi')->where('open_bills.0.orders.1.source', 'qr'));
});

it('tells the cashier a QR order is still waiting on an open bill', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());
    guestPost($this->table, ['guest_name' => 'Andi']);

    $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('open_bills.0.waiting_qr', 1)->has('open_bills.0.orders', 1));
    OrderService::accept(Order::where('source', 'qr')->first(), $kasir);
    $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('open_bills.0.waiting_qr', 0)->has('open_bills.0.orders', 2));
});

it('throttles guest orders', function () {
    foreach (range(1, 10) as $_) {
        guestPost($this->table, ['guest_name' => ''])->assertUnprocessable();
    }
    guestPost($this->table)->assertTooManyRequests();
    // another table's token has its own budget
    guestPost($this->other)->assertRedirect();
});

it('shows a promo line and total net of the discount, equal to the POS card', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $d = \App\Models\MenuDiscount::create(['name' => 'Burger week', 'type' => 'percent', 'value' => 10, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $d->items()->attach($this->burger->id);
    $this->withCredentials()->withCookie('maple_guest_device', 'phone-p');
    guestPost($this->table)->assertRedirect();
    $order = Order::sole();
    $net = 2 * $order->lines[0]->unit_price - $order->lines[0]->discount_amount;
    expect($order->lines[0]->discount_amount)->toBeGreaterThan(0);

    $this->withCookie('maple_guest_device', 'phone-p')->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->where('my_orders.0.total', $net)->where('my_orders.0.lines.0.discount_amount', $order->lines[0]->discount_amount));
    $this->get("/t/{$this->table->qr_token}/orders/{$order->id}")->assertInertia(fn ($p) => $p->where('order.lines.0.discount_amount', $order->lines[0]->discount_amount));
    $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('incoming.0.total', $net)->where('incoming.0.lines.0.promo', 'Burger week'));
    // Accepted, then paid: the payment charges exactly what the guest saw.
    $order->forceFill(['status' => 'pending'])->save();
    $res = $this->actingAs($kasir)->postJson("/bills/{$order->bill_id}/payments", ['idempotency_key' => (string) Str::uuid(), 'line_ids' => $order->lines->modelKeys(), 'line_discounts' => [], 'bill_discount' => null, 'received' => 500000]);
    $res->assertRedirect();
    $p = \App\Models\Payment::sole();
    expect($p->subtotal)->toBe($net)->and($p->total)->toBeGreaterThanOrEqual($net);
});

it('tells the menu who is seated on the open bill, with the phone masked', function () {
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->where('seated', null)->where('joining', null));

    $this->withCookie('maple_guest_device', 'phone-a');
    guestPost($this->table, ['guest_phone' => '+6281234567890'])->assertRedirect();
    Order::latest('id')->first()->forceFill(['device_id' => 'phone-a'])->save();
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->where('seated', ['name' => 'Budi', 'phone_masked' => '•••• 7890'])->where('joining', null));
    $this->get("/t/{$this->other->qr_token}")->assertInertia(fn ($p) => $p->where('seated', null));
    // another phone: only the bill's name, no lock, no phone
    $this->withCookie('maple_guest_device', 'phone-b')->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->where('seated', null)->where('joining', ['name' => 'Budi']));

    guestPost($this->table, ['guest_name' => 'Someone else'])->assertRedirect();
    expect(Bill::count())->toBe(1)->and(Bill::first()->guest_name)->toBe('Budi');
});

it('accepts the same option on two lines, and refuses an option picked twice on one line', function () {
    // Two burgers with Extra cheese, one with a note: Laravel's nested `distinct` used to compare across lines and refuse this.
    $two = [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id]], ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id], 'note' => 'no onion']];
    guestPost($this->table, ['lines' => $two])->assertRedirect();
    $staff = OrderService::place(['type' => 'dine_in', 'table_id' => $this->other->id, 'guest_name' => 'Rina', 'lines' => $two], User::factory()->create(), (string) Str::uuid());
    expect($staff->lines()->count())->toBe(2);

    guestPost($this->table, ['lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id, $this->extra->id]]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['lines.0.choice_ids' => 'An option was picked twice for one item.']);
});

it('refuses an oversized order before checking each line against the database', function () {
    $lines = array_fill(0, 5000, ['menu_item_id' => 1, 'qty' => 1]);
    DB::enableQueryLog();
    $this->postJson("/t/{$this->table->qr_token}/orders", ['idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi', 'lines' => $lines])->assertJsonValidationErrors('lines');
    expect(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'menu_items'))->count())->toBeLessThan(5);
});

// Fakhri paid at T4 and left with the link still open; Agus sits at T4 and orders. Fakhri's phone must not add to Agus's bill.
it('keeps a phone whose visit is over off the next guest\'s bill at the same table', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $as = fn (string $device) => $this->withCredentials()->withCookie('maple_guest_device', $device);
    $as('fakhri-phone');
    guestPost($this->table, ['guest_name' => 'Fakhri'])->assertRedirect();
    $fakhri = Order::firstWhere('device_id', 'fakhri-phone');
    OrderService::accept($fakhri, $kasir);
    PaymentService::pay($fakhri->bill->fresh(), $fakhri->lines->modelKeys(), [], null, 1_000_000, (string) Str::uuid(), $kasir);

    $as('agus-phone');
    guestPost($this->table, ['guest_name' => 'Agus'])->assertRedirect();
    $agus = Bill::where('status', 'open')->sole();

    $as('fakhri-phone');
    guestPost($this->table, ['guest_name' => 'Agus'])->assertJsonValidationErrors(['table' => 'This table has new guests. Please ask the cashier.']);
    expect($agus->orders()->count())->toBe(1);

    // A friend of Agus scanning for the first time still joins his bill; Agus himself still orders more.
    $as('friend-phone');
    guestPost($this->table, ['guest_name' => 'Rina'])->assertRedirect();
    $as('agus-phone');
    guestPost($this->table, ['guest_name' => 'Agus'])->assertRedirect();
    expect($agus->orders()->count())->toBe(3);
});

it('flags a QR order from a phone new to the bill', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $order = function (string $phone, string $name) {
        $this->travel(1)->seconds(); // incoming is oldest first, to the second
        $this->withCredentials()->withCookie('maple_guest_device', $phone);
        guestPost($this->table, ['guest_name' => $name])->assertRedirect();
    };
    $incoming = fn (array $flags) => $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => expect(array_column($p->toArray()['props']['incoming'], 'new_phone'))->toBe($flags));

    $order('agus-phone', 'Agus');
    $incoming([false]); // first order on a free table: new_table covers it
    OrderService::accept(Order::sole(), $kasir);

    $order('rina-phone', 'Rina');
    $order('agus-phone', 'Agus');
    $incoming([true, false]);

    $order('rina-phone', 'Rina');
    $incoming([true, false, true]); // nothing of hers is on the bill yet: both her waiting orders are flagged
    OrderService::accept(Order::where('device_id', 'rina-phone')->oldest('id')->first(), $kasir);

    $order('rina-phone', 'Rina');
    $incoming([false, false, false]);
});

it('only counts another phone\'s accepted orders when flagging a new phone', function () {
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $order = function (string $phone) {
        $this->travel(1)->seconds();
        $this->withCredentials()->withCookie('maple_guest_device', $phone);
        guestPost($this->table)->assertRedirect();

        return Order::where('device_id', $phone)->latest('id')->first();
    };
    $incoming = fn (array $flags) => $this->actingAs($kasir)->get('/pos')->assertInertia(fn ($p) => expect(array_column($p->toArray()['props']['incoming'], 'new_phone'))->toBe($flags));
    OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());

    $first = $order('budi-phone');
    $incoming([false]); // the cashier opened the bill: no other phone on it
    OrderService::accept($first, $kasir);

    // A rejected or voided order never makes a phone known on the bill.
    $order('rina-phone')->forceFill(['status' => 'rejected'])->save();
    $voided = $order('rina-phone');
    $incoming([true]);
    $voided->forceFill(['status' => 'voided'])->save();
    $order('rina-phone');
    $incoming([true]);
});
