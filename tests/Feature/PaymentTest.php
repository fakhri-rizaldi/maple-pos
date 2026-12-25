<?php

use App\Events\OrderUpdated;
use App\Models\Bill;
use App\Models\MenuDiscount;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\BillMath;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->shift = ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->bun = stocked('Bun', 20);
    $price = fn ($item, int $p) => tap($item)->update(['price' => $p]);
    $this->burger = $price(dish('Cheese Burger', [$this->bun->id => 1]), 35000);
    $this->orange = $price(dish('Iced Orange', []), 25000);
    $this->cupcake = $price(dish('Strawberry Cupcake', []), 28000);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
});

/** The design bill: 2 × burger (70.000), 2 × orange (50.000), 1 × cupcake (28.000), already in the kitchen. */
function designOrder(string $type = 'dine_in', ?User $by = null): Order
{
    $lines = [[test()->burger, 2], [test()->orange, 2], [test()->cupcake, 1]];

    return OrderService::place([
        'type' => $type, 'table_id' => $type === 'dine_in' ? test()->table->id : null, 'guest_name' => 'Dimas',
        'lines' => array_map(fn ($l) => ['menu_item_id' => $l[0]->id, 'qty' => $l[1], 'choice_ids' => []], $lines),
    ], $by ?? test()->kasir, (string) Str::uuid());
}

function payPost(Order $order, array $over = [], ?User $as = null)
{
    return test()->actingAs($as ?? test()->kasir)->postJson("/bills/{$order->bill_id}/payments", [
        'idempotency_key' => (string) Str::uuid(),
        'line_ids' => $order->lines->modelKeys(),
        'line_discounts' => [],
        'bill_discount' => null,
        'received' => 200000,
        ...$over,
    ]);
}

/** 10% on the burger line and 10% on the whole bill, as in the design. */
function designDiscounts(Order $order): array
{
    return [
        'line_discounts' => [['line_id' => $order->lines[0]->id, 'type' => 'percent', 'value' => 10]],
        'bill_discount' => ['type' => 'percent', 'value' => 10],
    ];
}

it('pays the whole bill in cash and returns change', function () {
    $order = designOrder();
    payPost($order, [...designDiscounts($order), 'received' => 150000])->assertRedirect();

    $p = Payment::sole();
    expect($p->only('subtotal', 'bill_discount_type', 'bill_discount_value', 'bill_discount_amount', 'tax', 'service', 'rounding', 'total', 'received', 'change'))
        ->toBe(['subtotal' => 141000, 'bill_discount_type' => 'percent', 'bill_discount_value' => 10, 'bill_discount_amount' => 14100, 'tax' => 12690, 'service' => 0, 'rounding' => 10, 'total' => 139600, 'received' => 150000, 'change' => 10400])
        ->and($p->shift_id)->toBe($this->shift->id)
        ->and($order->bill->fresh())->status->toBe('paid')->closed_at->not->toBeNull()
        ->and($order->lines[0]->fresh()->only('discount_type', 'discount_value', 'discount_amount', 'payment_id'))->toBe(['discount_type' => 'percent', 'discount_value' => 10, 'discount_amount' => 7000, 'payment_id' => $p->id])
        ->and(OrderLine::where('payment_id', $p->id)->count())->toBe(3)
        ->and(ShiftService::expectedCash($this->shift))->toBe(139600);
});

it('splits by item: first payment leaves the bill open, last closes it', function () {
    $order = designOrder();
    [$burger, $orange, $cupcake] = $order->lines;

    payPost($order, ['line_ids' => [$burger->id]])->assertRedirect();
    expect(Payment::sole()->total)->toBe(77000)->and($order->bill->fresh()->status)->toBe('open');

    // The whole-bill discount applies only to the lines in this payment: (50.000 + 28.000) − 10% = 70.200, + 10% tax = 77.220 → 77.200.
    payPost($order, ['line_ids' => [$orange->id, $cupcake->id], 'bill_discount' => ['type' => 'percent', 'value' => 10]])->assertRedirect();
    expect(Payment::latest('id')->first())->bill_discount_amount->toBe(7800)->total->toBe(77200)
        ->and($order->bill->fresh()->status)->toBe('paid');
});

it('ignores discount amounts sent by the browser and recomputes', function () {
    $order = designOrder();
    $d = designDiscounts($order);
    $d['line_discounts'][0]['discount_amount'] = 69999;
    payPost($order, [...$d, 'total' => 1, 'subtotal' => 1, 'bill_discount_amount' => 1, 'change' => 1, 'received' => 150000])->assertRedirect();

    expect(Payment::sole())->total->toBe(139600)->change->toBe(10400)
        ->and($order->lines[0]->fresh()->discount_amount)->toBe(7000);
});

it('rejects a payment without an open shift', function () {
    $order = designOrder();
    ShiftService::close($this->shift, $this->kasir, 0, null);

    payPost($order)->assertStatus(422)->assertJsonValidationErrors(['shift' => 'Open a shift first']);
    expect(Payment::count())->toBe(0);
});

it('rejects received below total', function () {
    $order = designOrder();

    payPost($order, ['received' => 162799])->assertStatus(422)->assertJsonValidationErrors('received'); // total 162.800
    payPost($order, ['received' => -1])->assertStatus(422)->assertJsonValidationErrors('received');
    expect(Payment::count())->toBe(0)->and($order->bill->fresh()->status)->toBe('open');
});

it('records one payment for the same idempotency key', function () {
    $order = designOrder();
    $key = (string) Str::uuid();

    payPost($order, ['idempotency_key' => $key])->assertRedirect();
    payPost($order, ['idempotency_key' => $key])->assertRedirect();
    $again = PaymentService::pay($order->bill->fresh(), $order->lines->modelKeys(), [], null, 200000, $key, $this->kasir);

    expect(Payment::count())->toBe(1)->and($again->id)->toBe(Payment::sole()->id);

    // A key may not replay a payment of another bill.
    $other = designOrder('takeaway');
    payPost($other, ['idempotency_key' => $key])->assertStatus(409);
});

it('needs pos.discount to apply any discount', function () {
    $waiter = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Waiter'])->givePermissionTo('pos.order')));
    $order = designOrder();

    payPost($order, ['bill_discount' => ['type' => 'amount', 'value' => 1000]], $waiter)->assertForbidden();
    payPost($order, ['line_discounts' => [['line_id' => $order->lines[0]->id, 'type' => 'percent', 'value' => 5]]], $waiter)->assertForbidden();
    expect(Payment::count())->toBe(0);

    payPost($order, ['bill_discount' => ['type' => 'amount', 'value' => 0]], $waiter)->assertRedirect();
    expect(Payment::sole()->total)->toBe(162800);

    $nobody = User::factory()->create();
    payPost(designOrder('takeaway'), [], $nobody)->assertForbidden();
});

it('rejects a discount above 100% or above the line', function () {
    $order = designOrder();
    $line = $order->lines[1]->id; // 50.000

    payPost($order, ['line_discounts' => [['line_id' => $line, 'type' => 'percent', 'value' => 101]]])->assertStatus(422);
    payPost($order, ['line_discounts' => [['line_id' => $line, 'type' => 'amount', 'value' => 50001]]])->assertStatus(422);
    payPost($order, ['line_discounts' => [['line_id' => $line, 'type' => 'amount', 'value' => -1]]])->assertStatus(422);
    payPost($order, ['bill_discount' => ['type' => 'amount', 'value' => 148001]])->assertStatus(422);
    expect(Payment::count())->toBe(0);

    // 100% everywhere: total 0, nothing below zero.
    $all = array_map(fn ($id) => ['line_id' => $id, 'type' => 'percent', 'value' => 100], $order->lines->modelKeys());
    payPost($order, ['line_discounts' => $all, 'bill_discount' => ['type' => 'percent', 'value' => 100], 'received' => 0])->assertRedirect();
    expect(Payment::sole())->total->toBe(0)->tax->toBe(0)->change->toBe(0);
});

it('pays a takeaway first, then sends it to the kitchen with T-001', function () {
    Event::fake([OrderUpdated::class]);
    $order = designOrder('takeaway');
    expect($order->status)->toBe('waiting')->and(StockMovement::count())->toBe(0);

    payPost($order)->assertRedirect();

    expect($order->fresh()->status)->toBe('pending')
        ->and($order->bill->fresh())->pickup_number->toBe('T-001')->status->toBe('paid')
        ->and((float) $this->bun->fresh()->stock_qty)->toBe(18.0)
        ->and(StockMovement::where('type', 'sale')->count())->toBe(1);
    Event::assertDispatched(OrderUpdated::class, fn ($e) => $e->forQueue && $e->order->bill->pickup_number === 'T-001' && $e->order->status === 'pending');
});

it('refuses a takeaway when stock ran out before payment, and a partly paid takeaway', function () {
    $order = designOrder('takeaway');
    $this->bun->forceFill(['stock_qty' => 1])->save();

    payPost($order)->assertStatus(422)->assertJsonValidationErrors('lines');
    payPost($order, ['line_ids' => [$order->lines[1]->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
    expect(Payment::count())->toBe(0)->and($order->fresh()->status)->toBe('waiting')->and($order->bill->fresh()->pickup_number)->toBeNull();
});

it('rejects lines from another bill, paid or voided lines', function () {
    $order = designOrder();
    [$burger, $orange, $cupcake] = $order->lines;
    $other = designOrder('takeaway');
    OrderService::voidLines($order, [$cupcake->id], 'Wrong item', $this->kasir);
    payPost($order, ['line_ids' => [$burger->id]])->assertRedirect();

    payPost($order, ['line_ids' => [$orange->id, $other->lines[0]->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
    payPost($order, ['line_ids' => [$orange->id, $burger->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
    payPost($order, ['line_ids' => [$orange->id, $cupcake->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
    payPost($order, ['line_ids' => [$orange->id], 'line_discounts' => [['line_id' => $burger->id, 'type' => 'amount', 'value' => 1]]])->assertStatus(422);
    expect(Payment::count())->toBe(1);

    // A guest QR order not yet accepted cannot be paid.
    $qr = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Rafi', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
    payPost($qr, ['line_ids' => [$qr->lines[0]->id]])->assertStatus(422)->assertJsonValidationErrors('lines');
});

it('closes a bill once every order is rejected or voided, freeing the table', function () {
    $qr = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Rafi', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
    OrderService::reject($qr, $this->kasir, 'Out of oranges');
    expect($qr->bill->fresh())->status->toBe('cancelled')->closed_at->not->toBeNull();

    $order = designOrder();
    expect($order->bill_id)->not->toBe($qr->bill_id);
    OrderService::voidLines($order, $order->lines->modelKeys(), 'Guest left', $this->kasir);
    expect($order->bill->fresh()->status)->toBe('cancelled')
        ->and(Bill::where('table_id', $this->table->id)->where('status', 'open')->exists())->toBeFalse();

    // Paid part plus the rest voided: the bill is paid, not cancelled.
    $order = designOrder();
    payPost($order, ['line_ids' => [$order->lines[0]->id]])->assertRedirect();
    OrderService::voidLines($order, [$order->lines[1]->id, $order->lines[2]->id], 'Guest left', $this->kasir);
    expect($order->bill->fresh()->status)->toBe('paid');
});

it('lists an unpaid takeaway and part-paid lines in open bills, with the rates', function () {
    $order = designOrder();
    payPost($order, ['line_ids' => [$order->lines[0]->id]])->assertRedirect();
    $takeaway = designOrder('takeaway');

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p
        ->where('rates', ['tax' => 10, 'service' => 0, 'rounding' => 100, 'service_takeaway' => false, 'service_takeaway_orders' => true, 'tax_included' => false, 'service_taxed' => true])
        ->where('open_bills.0.id', $order->bill_id)
        ->where('open_bills.0.orders.0.lines.0.paid', true)
        ->where('open_bills.0.orders.0.lines.1.paid', false)
        ->where('open_bills.1.id', $takeaway->bill_id)
        ->where('open_bills.1.type', 'takeaway'));
});

it('returns the first payment to a same-key retry that waited on the bill lock', function () {
    $order = designOrder();
    $key = (string) Str::uuid();
    $first = null;
    // Simulate the race: the retry passes the early key check, then the first request commits its payment before the retry reads the locked bill.
    $fired = false;
    Bill::retrieved(function () use (&$first, &$fired, $order, $key) {
        if (! $fired && $fired = true) {
            $first = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, $key, test()->kasir);
        }
    });

    $retry = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, $key, $this->kasir);

    expect($first)->not->toBeNull()->and($retry->id)->toBe($first->id)->and(Payment::count())->toBe(1);
});

it('needs an active cash payment method', function () {
    $order = designOrder();
    DB::table('payment_methods')->update(['is_active' => false]);

    payPost($order)->assertStatus(422)->assertJsonValidationErrors(['payment_method' => 'No active cash payment method']);
    expect(Payment::count())->toBe(0);
});

it('keeps a paid takeaway on the POS with the pickup details, and sends dine-in to the receipt', function () {
    $take = designOrder('takeaway');
    payPost($take)->assertRedirect(url()->previous());
    $p = Payment::latest('id')->first();
    expect(session('inertia.flash_data.paid_takeaway'))->toBe(['payment_id' => $p->id, 'pickup' => 'T-001', 'name' => 'Dimas', 'items' => 5, 'total' => $p->total, 'change' => 200000 - $p->total, 'method' => 'Cash']);

    $p2 = payPost(designOrder('dine_in'))->assertRedirect();
    expect($p2->headers->get('Location'))->toContain('/receipt?print=auto');
});

it('lets a QR guest at a table held by an early-paid bill keep the name and phone they typed, or none', function () {
    payPost(designOrder())->assertRedirect();
    $qr = fn (string $name, ?string $phone) => OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => $name, 'guest_phone' => $phone,
        'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());

    expect($qr('Sari', null)->bill->only('guest_name', 'guest_phone'))->toBe(['guest_name' => 'Sari', 'guest_phone' => null]);
    Bill::where('status', 'open')->update(['status' => 'cancelled']); // that bill gone, the table is held by the early-paid bill again
    expect($qr('Andi', '081234567890')->bill->only('guest_name', 'guest_phone'))->toBe(['guest_name' => 'Andi', 'guest_phone' => '081234567890']);
});

it('keeps the table in use after an early payment until every order is served, and the same guest can still order', function () {
    $order = designOrder();
    payPost($order)->assertRedirect();

    // Paid while pending: POS still shows the guest, the tables page says in use, and the table cannot be deactivated.
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('tables', fn ($t) => collect($t)->firstWhere('name', 'T4')['guest'] === 'Dimas' && collect($t)->firstWhere('name', 'T4')['paid'] === true));
    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($owner)->get('/tables')->assertInertia(fn ($p) => $p->where('tables', fn ($t) => collect($t)->firstWhere('name', 'T4')['in_use'] === true));
    $this->putJson("/tables/{$this->table->id}", ['name' => 'T4', 'area' => 'Main hall', 'seats' => 4, 'is_active' => false])
        ->assertStatus(422)->assertJsonValidationErrors(['table' => 'Table T4 is in use']);

    // A new order at the table lands on a new bill under the same guest.
    $more = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Someone else', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    expect($more->bill_id)->not->toBe($order->bill_id)->and($more->bill->guest_name)->toBe('Dimas');

    // Serving the paid order does not free the table while the new bill is open; once both are done it is free.
    Order::where('id', $order->id)->update(['status' => 'served']);
    expect($this->table->isOccupied())->toBeTrue();
    Bill::where('id', $more->bill_id)->update(['status' => 'paid']);
    Order::where('id', $more->id)->update(['status' => 'served']);
    expect($this->table->isOccupied())->toBeFalse();
});

it('charges service on a whole takeaway order only while service_on_takeaway_orders is on; dine-in is unaffected', function (bool $on, int $takeawayService) {
    Setting::put('service_rate', 5);
    Setting::put('service_on_takeaway_orders', $on);
    $takeaway = designOrder('takeaway');
    $dineIn = designOrder();

    $t = PaymentService::pay($takeaway->bill, $takeaway->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    $d = PaymentService::pay($dineIn->bill, $dineIn->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);

    expect($t->service)->toBe($takeawayService)->and($d->service)->toBe(7400); // 5% of 148.000
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('rates.service_takeaway_orders', $on));
})->with([[true, 7400], [false, 0]]);

/** 3 × Promo Tea at Rp 8.000 with 20% off at order time: line 24.000, discount 4.800. */
function promoBill(string $type = 'dine_in'): Order
{
    $tea = tap(dish('Promo Tea', []))->update(['price' => 8000]);
    MenuDiscount::create(['name' => 'Tea week', 'type' => 'percent', 'value' => 20, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->attach($tea->id);

    return OrderService::place([
        'type' => $type, 'table_id' => $type === 'dine_in' ? test()->table->id : null, 'guest_name' => 'Dimas',
        'lines' => [['menu_item_id' => $tea->id, 'qty' => 3, 'choice_ids' => []]],
    ], test()->kasir, (string) Str::uuid())->load('lines');
}

function waiter(): User
{
    return tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Waiter'])->givePermissionTo('pos.order')));
}

it('keeps the order-time promo when the line is left out of the payment, even after the promo is switched off', function () {
    $order = promoBill();
    MenuDiscount::query()->update(['is_active' => false]);
    payPost($order)->assertRedirect();

    $l = $order->lines[0]->fresh();
    expect($l->only('discount_type', 'discount_value', 'discount_amount'))->toBe(['discount_type' => 'percent', 'discount_value' => 20, 'discount_amount' => 4800])
        ->and($l->menu_discount_id)->not->toBeNull()
        ->and(Payment::sole()->subtotal)->toBe(24000 - 4800);
});

const PROMO_LOCKED = "Promo discounts can't be changed. Edit the promo in Promotions → Discounts.";

it('lets a cashier without pos.discount pay a promo line unchanged or omitted, and forbids any other discount', function () {
    $w = waiter();
    $order = promoBill();
    $id = $order->lines[0]->id;
    $send = fn (array $d, array $over = []) => payPost($order, ['line_discounts' => $d] + $over, $w);

    $send([['line_id' => $id, 'type' => 'percent', 'value' => 30]])->assertStatus(422)->assertJsonValidationErrors(['line_discounts' => PROMO_LOCKED]);
    $send([['line_id' => $id, 'type' => null, 'value' => 0]])->assertStatus(422);
    $send([], ['bill_discount' => ['type' => 'percent', 'value' => 5]])->assertForbidden();
    expect(Payment::count())->toBe(0)->and($order->lines[0]->fresh())->discount_amount->toBe(4800)->menu_discount_id->not->toBeNull();

    $send([['line_id' => $id, 'type' => 'percent', 'value' => 20]])->assertRedirect();
    expect(Payment::sole()->subtotal)->toBe(19200);

    $o2 = promoBill();
    payPost($o2, [], $w)->assertRedirect();
    expect(Payment::latest('id')->first()->subtotal)->toBe(19200);
});

it('locks a promo line for every role: Owner and Kasir cannot change or clear it', function (string $role) {
    $user = User::factory()->create()->assignRole($role);
    $order = promoBill();
    $id = $order->lines[0]->id;

    foreach ([['percent', 10], ['amount', 1000], [null, 0]] as [$type, $value]) {
        payPost($order, ['line_discounts' => [['line_id' => $id, 'type' => $type, 'value' => $value]]], $user)->assertStatus(422)->assertJsonValidationErrors(['line_discounts' => PROMO_LOCKED]);
    }
    expect(Payment::count())->toBe(0)->and($order->lines[0]->fresh()->only('discount_type', 'discount_amount'))->toBe(['discount_type' => 'percent', 'discount_amount' => 4800])
        ->and($order->lines[0]->fresh()->menu_discount_id)->not->toBeNull();

    payPost($order, ['line_discounts' => [['line_id' => $id, 'type' => 'percent', 'value' => 20]]], $user)->assertRedirect();
    expect(Payment::sole()->subtotal)->toBe(19200);
})->with(['Owner', 'Kasir']);

it('still lets a pos.discount user give a manual discount on a non-promo line', function () {
    $order = designOrder();
    $id = $order->lines[0]->id;
    payPost($order, ['line_discounts' => [['line_id' => $id, 'type' => 'amount', 'value' => 1000]]])->assertRedirect();
    expect($order->lines[0]->fresh()->only('discount_type', 'discount_amount'))->toBe(['discount_type' => 'amount', 'discount_amount' => 1000]);
});

it('pays a promo line by units at its stored shares, adding up to the original', function () {
    $order = promoBill();
    $line = $order->lines[0];
    // The browser sends the stored % for the line: the copy keeps its stored share, never recomputed from the %.
    $pay = fn (int $guest, array $units, array $d = []) => payPost($order, ['line_ids' => [$line->id], 'line_discounts' => $d, 'split' => ['guest' => $guest, 'parts' => 2, 'units' => $units]]);

    $pay(1, [$line->id => 1], [['line_id' => $line->id, 'type' => 'percent', 'value' => 20]])->assertRedirect();
    expect(Payment::sole()->subtotal)->toBe(8000 - 1600)
        ->and($line->fresh())->qty->toBe(2)->discount_amount->toBe(3200);

    $pay(2, [])->assertRedirect();
    expect(Payment::latest('id')->first()->subtotal)->toBe(16000 - 3200)
        ->and(OrderLine::where('order_id', $order->id)->sum('discount_amount'))->toBe(4800)
        ->and(Payment::sum('subtotal'))->toBe(24000 - 4800);
});

it('pays a promo line by item split with its remaining discount', function () {
    $order = promoBill();
    $line = $order->lines[0];
    OrderService::splitLine($line, 1);
    $copy = OrderLine::where('split_from_id', $line->id)->sole();
    payPost($order, ['line_ids' => [$copy->id], 'split' => ['guest' => 1, 'parts' => 2]])->assertRedirect();
    payPost($order, ['line_ids' => [$line->id], 'split' => ['guest' => 2, 'parts' => 2]])->assertRedirect();

    expect(Payment::orderBy('id')->pluck('subtotal')->all())->toBe([6400, 12800]);
});

it('rejects a changed discount on a split bill but pays the stored promo', function () {
    $order = promoBill();
    $line = $order->lines[0];
    payPost($order, ['line_ids' => [$line->id], 'line_discounts' => [['line_id' => $line->id, 'type' => 'percent', 'value' => 10]], 'split' => ['guest' => 1, 'parts' => 2, 'units' => [$line->id => 1]]])
        ->assertStatus(422)->assertJsonValidationErrors('line_discounts');
    expect(OrderLine::where('order_id', $order->id)->count())->toBe(1);
});

it('refunds a paid takeaway with a promo for exactly what was paid', function () {
    $order = promoBill('takeaway');
    payPost($order)->assertRedirect();
    $p = Payment::sole();
    expect($p->subtotal)->toBe(19200);

    $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo('pos.approve_refund')));
    $this->actingAs($this->kasir)->postJson("/payments/{$p->id}/refund", ['reason' => 'Guest changed their mind', 'approver_username' => $manager->username, 'approver_pin' => '123456'])->assertRedirect();
    expect($p->fresh())->refunded_at->not->toBeNull()->total->toBe($p->total)
        ->and($order->lines[0]->fresh())->discount_amount->toBe(4800);
});

it('counts payment subtotal net of promo lines in the net sales figure', function () {
    payPost(promoBill())->assertRedirect();
    $day = now()->toDateString();
    $sales = \App\Services\Insights\Forecast::salesByDay(\Carbon\CarbonImmutable::parse($day)->subDay(), \Carbon\CarbonImmutable::parse($day)->addDay());
    expect(array_sum($sales))->toBe(19200);
});

it('gives a voided unit of a promo line its share of the discount', function () {
    $order = promoBill();
    $line = $order->lines[0];
    $this->actingAs($this->kasir)->post("/orders/{$order->id}/void", ['line_ids' => [$line->id], 'reason' => 'Guest changed mind', 'before_kitchen' => true, 'units' => 1])->assertSessionHasNoErrors();

    expect(OrderLine::whereNotNull('voided_at')->sole())->qty->toBe(1)->discount_amount->toBe(1600)
        ->and($line->fresh())->qty->toBe(2)->discount_amount->toBe(3200);
});

it('adds an order to a held takeaway; one payment pays both and the kitchen gets both then', function () {
    $first = designOrder('takeaway');
    $place = fn (array $over = []) => $this->actingAs($this->kasir)->postJson('/orders', [
        'idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'guest_name' => 'Dimas', 'bill_id' => $first->bill_id,
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]], ...$over,
    ]);

    $place()->assertRedirect();
    $bill = $first->bill->fresh();
    expect($bill->orders)->toHaveCount(2)->and($bill->orders->pluck('status')->unique()->all())->toBe(['waiting'])
        ->and(StockMovement::count())->toBe(0);

    // A dine-in bill is not reachable this way.
    $dine = designOrder();
    $place(['bill_id' => $dine->bill_id])->assertUnprocessable()->assertJsonValidationErrors('bill_id');

    $this->postJson("/bills/{$bill->id}/payments", [
        'idempotency_key' => (string) Str::uuid(), 'line_ids' => $bill->orders->flatMap->lines->pluck('id')->all(),
        'line_discounts' => [], 'bill_discount' => null, 'received' => 500000,
    ])->assertRedirect();
    expect($bill->orders()->pluck('status')->unique()->all())->toBe(['pending'])->and(Payment::count())->toBe(1);

    $place()->assertUnprocessable()->assertJsonValidationErrors(['bill_id' => 'This takeaway is already paid. Start a new takeaway.']);
});

it('prices payments made after the switch to Include tax with tax inside the prices, and leaves older payments and receipts as they were', function () {
    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    Setting::put('tax_rate', 11);
    $old = designOrder();
    $before = PaymentService::pay($old->bill, $old->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    $receipt = fn (Payment $p) => $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertOk()->json();
    $oldReceipt = $receipt($before);
    $oldRow = $before->fresh()->getAttributes();

    $this->actingAs($owner)->put('/settings', ['tax_included' => true, 'service_taxed' => false])->assertSessionHasNoErrors();
    expect(Setting::get('tax_included'))->toBeTrue()->and(Setting::get('service_taxed'))->toBeFalse();

    $new = designOrder();
    $after = PaymentService::pay($new->bill, $new->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);

    // 148.000 includes 11% PPN: 148.000 × 11 ÷ 111 = 14.666; nothing is added to the total.
    expect($after->fresh())->tax_included->toBeTrue()->tax_rate->toBe(11)->subtotal->toBe(148000)->tax->toBe(14666)->rounding->toBe(0)->total->toBe(148000)
        ->and($before->fresh())->tax_included->toBeFalse()->tax->toBe(16280)->total->toBe(164300)
        ->and($before->fresh()->getAttributes())->toBe($oldRow)
        ->and($receipt($before))->toBe($oldReceipt)
        ->and($oldReceipt['receipt'])->toMatchArray(['tax_included' => false, 'tax' => 16280, 'total' => 164300]);
    $this->actingAs($this->kasir)->get("/payments/{$after->id}/receipt")->assertInertia(fn ($p) => $p
        ->where('receipt.tax_included', true)->where('receipt.tax_rate', 11)->where('receipt.tax', 14666)->where('receipt.total', 148000));
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('rates.tax_included', true)->where('rates.service_taxed', false));
});

it('adds up the equal shares of a bill priced with tax included to the bill total, no rupiah lost', function () {
    Setting::put('tax_rate', 11);
    Setting::put('service_rate', 5);
    Setting::put('tax_included', true);
    $order = designOrder();
    // 148.000 incl. 14.666 PPN; service 5% of 133.334 = 6.666, its PPN 733; 155.399 → 155.400.
    $q = BillMath::quote($order->lines->map(fn ($l) => ['amount' => $l->qty * $l->unit_price, 'discount' => 0])->all(), null, 0, 11, 5, 100, false, true, true);
    expect($q)->toBe(['subtotal' => 148000, 'bill_discount' => 0, 'service' => 6666, 'tax' => 15399, 'rounding' => 1, 'total' => 155400]);
    $order->bill->forceFill(['split_mode' => 'equal', 'split_parts' => 3, 'split_total' => $q['total']])->save();

    collect(range(1, 3))->each(fn () => PaymentService::payShare($order->bill->fresh(), 3, 500000, (string) Str::uuid(), $this->kasir));
    $shares = Payment::where('bill_id', $order->bill_id)->orderBy('id')->get();

    expect($shares->pluck('total')->all())->toBe([51800, 51800, 51800])
        ->and($shares->sum('total'))->toBe(155400)
        ->and($shares->sum('subtotal'))->toBe(148000)
        ->and($shares->sum('service'))->toBe(6666)
        ->and($shares->sum('tax'))->toBe(15399)
        ->and($shares->sum('rounding'))->toBe(1)
        ->and($shares->every(fn ($p) => $p->tax_included))->toBeTrue()
        ->and($order->bill->fresh()->status)->toBe('paid');
});
