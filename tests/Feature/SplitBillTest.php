<?php

use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo(['pos.approve_refund', 'pos.approve_void'])));
    $this->shift = ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    $this->cupcake = tap(dish('Strawberry Cupcake', []))->update(['price' => 28000]);
});

/** The design bill as five single-unit lines (2 burgers, 2 oranges, 1 cupcake): 148.000, Rp 162.800 with 10% tax. */
function splitOrder(string $type = 'dine_in', int $burgerQty = 1): Order
{
    $item = fn ($m, $q = 1) => ['menu_item_id' => $m->id, 'qty' => $q, 'choice_ids' => []];

    return OrderService::place([
        'type' => $type, 'table_id' => $type === 'dine_in' ? Table::create(['name' => 'T'.Str::random(4), 'area' => 'Main', 'seats' => 4])->id : null, 'guest_name' => 'Tazrin',
        'lines' => [$item(test()->burger, $burgerQty), $item(test()->burger), $item(test()->orange), $item(test()->orange), $item(test()->cupcake)],
    ], test()->kasir, (string) Str::uuid());
}

function guestPay(Order $o, int $guest, array $lineIds, int $parts = 3, array $over = [], ?User $as = null)
{
    return test()->actingAs($as ?? test()->kasir)->postJson("/bills/{$o->bill_id}/payments", [
        'idempotency_key' => (string) Str::uuid(), 'line_ids' => $lineIds, 'line_discounts' => [], 'bill_discount' => null, 'received' => 500000,
        'split' => ['guest' => $guest, 'parts' => $parts], ...$over,
    ]);
}

function sharePay(Order $o, int $parts = 3, array $over = [])
{
    return test()->actingAs(test()->kasir)->postJson("/bills/{$o->bill_id}/shares", ['idempotency_key' => (string) Str::uuid(), 'parts' => $parts, 'received' => 500000, ...$over]);
}

/** A bill split equally before equal splits were retired (set up directly: the API no longer starts one). */
function legacyEqual(Order $o, int $parts, int $total = 162800): Order
{
    $o->bill->forceFill(['split_mode' => 'equal', 'split_parts' => $parts, 'split_total' => $total])->save();

    return $o;
}

it('pays lines per guest: each guest a normal payment, the bill closes with the last guest', function () {
    $o = splitOrder();
    [$b1, $b2, $o1, $o2, $c] = $o->lines;

    guestPay($o, 1, [$b1->id, $b2->id])->assertRedirect()->assertInertiaFlash('split_paid.closed', false);
    guestPay($o, 2, [$o1->id])->assertRedirect();
    expect($o->bill->fresh())->status->toBe('open')->split_mode->toBe('guest')->split_parts->toBe(3);

    guestPay($o, 3, [$o2->id, $c->id])->assertRedirect()->assertInertiaFlash('split_paid.closed', true);

    expect(Payment::orderBy('id')->get()->map->only('guest_no', 'total')->all())->toBe([
        ['guest_no' => 1, 'total' => 77000], ['guest_no' => 2, 'total' => 27500], ['guest_no' => 3, 'total' => 58300], // each guest: lines + 10% tax, rounded to 100
    ])->and($o->bill->fresh())->status->toBe('paid')->closed_at->not->toBeNull()
        ->and(OrderLine::whereNull('payment_id')->count())->toBe(0);
});

it('refuses a guest paying twice, a bad guest number, discounts, a plain payment on a split bill and takeaways', function () {
    $o = splitOrder();
    [$b1, $b2, $o1] = $o->lines;
    guestPay($o, 1, [$b1->id])->assertRedirect();

    guestPay($o, 1, [$b2->id])->assertStatus(422)->assertJsonValidationErrors('guest');
    guestPay($o, 4, [$b2->id])->assertStatus(422)->assertJsonValidationErrors('guest');
    guestPay($o, 2, [$b2->id], 3, ['bill_discount' => ['type' => 'percent', 'value' => 10]])->assertStatus(422)->assertJsonValidationErrors('discount');
    payPlain($o, [$b2->id])->assertStatus(422)->assertJsonValidationErrors('bill');
    sharePay($o)->assertStatus(422)->assertJsonValidationErrors(['bill' => 'Split by item instead.']); // split by item: no equal shares
    expect(Payment::count())->toBe(1);

    $t = splitOrder('takeaway');
    guestPay($t, 1, [$t->lines[0]->id])->assertStatus(422)->assertJsonValidationErrors('bill');
    sharePay($t)->assertStatus(422)->assertJsonValidationErrors('bill');
});

function payPlain(Order $o, array $ids)
{
    return test()->actingAs(test()->kasir)->postJson("/bills/{$o->bill_id}/payments", ['idempotency_key' => (string) Str::uuid(), 'line_ids' => $ids, 'line_discounts' => [], 'bill_discount' => null, 'received' => 500000]);
}

it('refuses to start an equal split: split by item instead', function () {
    $o = splitOrder();

    sharePay($o)->assertStatus(422)->assertJsonValidationErrors(['bill' => 'Split by item instead.']);
    expect(Payment::count())->toBe(0)->and($o->bill->fresh()->split_mode)->toBeNull();
});

it('still finishes a bill split equally before: total ÷ guests in whole rupiah, the remainder on the last guest, one bill total', function () {
    $o = legacyEqual(splitOrder(), 3);

    sharePay($o)->assertRedirect()->assertInertiaFlash('split_paid.closed', false);
    sharePay($o)->assertRedirect();
    expect($o->bill->fresh())->status->toBe('open')->split_mode->toBe('equal')->split_total->toBe(162800);
    sharePay($o)->assertRedirect()->assertInertiaFlash('split_paid.closed', true);

    $p = Payment::orderBy('id')->get();
    expect($p->pluck('total')->all())->toBe([54266, 54266, 54268])->and($p->sum('total'))->toBe(162800)
        ->and($p->sum('subtotal'))->toBe(148000)->and($p->sum('tax'))->toBe(14800)->and($p->sum('rounding'))->toBe(0)
        ->and($p->every(fn ($x) => $x->subtotal + $x->service + $x->tax + $x->rounding === $x->total))->toBeTrue()
        ->and($p->pluck('guest_no')->all())->toBe([1, 2, 3])
        ->and($o->bill->fresh())->status->toBe('paid')
        ->and(OrderLine::whereNull('payment_id')->count())->toBe(0); // items count once, on the last payment

    sharePay($o)->assertStatus(422); // nothing left: no fourth share
    expect(Payment::count())->toBe(3);
});

it('never takes more than the balance: a retry returns the same share, a guest or a share beyond the split is refused', function () {
    $o = legacyEqual(splitOrder(), 2);
    $key = (string) Str::uuid();

    sharePay($o, 2, ['idempotency_key' => $key])->assertRedirect();
    sharePay($o, 2, ['idempotency_key' => $key])->assertRedirect(); // a retry, not a second share
    expect(Payment::count())->toBe(1);

    sharePay($o, 5)->assertRedirect(); // the number of guests was fixed by the first share: this is share 2 of 2
    sharePay($o, 2)->assertStatus(422);
    expect(Payment::sum('total'))->toBe(162800)->and(Payment::pluck('total')->all())->toBe([81400, 81400]);
    guestPay($o, 1, [$o->lines[0]->id], 2)->assertStatus(422);
});

it('rejects a share when the cash is short, there is no shift, or the bill is not dine-in', function () {
    $o = legacyEqual(splitOrder(), 3);
    sharePay($o, 3, ['received' => 54265])->assertStatus(422)->assertJsonValidationErrors('received');
    sharePay($o, 11)->assertStatus(422)->assertJsonValidationErrors('parts');
    sharePay($o, 1)->assertStatus(422)->assertJsonValidationErrors('parts');
    expect(Payment::count())->toBe(0);
    ShiftService::close($this->shift, $this->kasir, 0, null);
    sharePay($o)->assertStatus(422)->assertJsonValidationErrors('shift');
});

it('lets two cashiers race for the last share: the second one is refused and nothing is overpaid', function () {
    $o = legacyEqual(splitOrder(), 2);
    $second = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    PaymentService::payShare($o->bill, 2, 500000, (string) Str::uuid(), $this->kasir);

    // Both read "one share left"; the bill row lock makes the later one see the first payment.
    PaymentService::payShare($o->bill, 2, 500000, (string) Str::uuid(), $second);
    expect(fn () => PaymentService::payShare($o->bill, 2, 500000, (string) Str::uuid(), $this->kasir))->toThrow(ValidationException::class);
    expect(Payment::sum('total'))->toBe(162800);
});

it('recalculates the remaining guests when an unpaid line is voided after a guest paid; a paid line cannot be voided', function () {
    $o = splitOrder();
    [$b1, $b2, $o1, $o2, $c] = $o->lines;
    guestPay($o, 1, [$b1->id, $b2->id])->assertRedirect();

    expect(fn () => OrderService::voidLines($o, [$b1->id], 'Oops', $this->kasir))->toThrow(ValidationException::class);
    OrderService::voidLines($o, [$c->id], 'Guest left', $this->kasir); // an unpaid line of a guest still to pay
    guestPay($o, 2, [$o1->id, $o2->id])->assertRedirect();

    expect($o->bill->fresh()->status)->toBe('paid')   // the voided cupcake no longer keeps it open
        ->and(Payment::sum('total'))->toBe(77000 + 55000);
    guestPay($o, 3, [$c->id])->assertStatus(422);
});

it('blocks voids once an equal split has started (the bill total is locked)', function () {
    $o = splitOrder();
    OrderService::voidLines($o, [$o->lines[4]->id], 'Before the split', $this->kasir); // fine before the first share
    legacyEqual($o, 2, 132000); // 120.000 + 10% tax
    sharePay($o, 2)->assertRedirect();

    expect(fn () => OrderService::voidLines($o, [$o->lines[3]->id], 'Late', $this->kasir))->toThrow(ValidationException::class);
});

it('cannot refund a split payment: refunds are for paid takeaways only, the bill stays as it was', function () {
    $o = splitOrder();
    $p = PaymentService::pay($o->bill, [$o->lines[0]->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2]);

    expect(fn () => PaymentService::cancelTakeaway($p, 'No', $this->kasir, $this->manager, true))->toThrow(ValidationException::class);
    expect($p->fresh()->refunded_at)->toBeNull()->and($o->bill->fresh()->status)->toBe('open')->and(ShiftService::expectedCash($this->shift))->toBe(38500);
});

it('counts a split bill once in the shift cash, the sales report and the order history', function (string $mode) {
    $o = splitOrder();
    $mode === 'equal' && legacyEqual($o, 3);
    $mode === 'guest'
        ? collect([[1, [0, 1]], [2, [2]], [3, [3, 4]]])->each(fn ($g) => PaymentService::pay($o->bill, collect($g[1])->map(fn ($i) => $o->lines[$i]->id)->all(), [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => $g[0], 'parts' => 3]))
        : collect(range(1, 3))->each(fn () => PaymentService::payShare($o->bill, 3, 500000, (string) Str::uuid(), $this->kasir));
    $total = (int) Payment::sum('total');
    expect(Payment::count())->toBe(3);

    // Money: every payment row once.
    expect(ShiftService::expectedCash($this->shift))->toBe($total);
    $this->actingAs($this->owner)->get('/reports/sales?range=today')->assertInertia(fn (Assert $p) => $p
        ->where('kpis.gross.value', 148000)->where('kpis.net.value', $total)->where('kpis.orders.value', 1)->where('kpis.dine_in', 1)
        ->where('methods.0.total', $total)
        ->where('top_items.qty', fn ($t) => collect($t)->pluck('qty', 'name')->all() === ['Cheese Burger' => 2, 'Iced Orange' => 2, 'Strawberry Cupcake' => 1]));
    // As an order: one, completed.
    $this->actingAs($this->kasir)->get('/orders')->assertInertia(fn (Assert $p) => $p
        ->where('tabs', ['all' => 1, 'completed' => 1, 'open' => 0, 'voided' => 0, 'refunded' => 0])->where('summary.orders', 1)->where('summary.gross', $total));
})->with(['by guest' => 'guest', 'equally' => 'equal']);

it('lets a guest of a split by item pay their share by QRIS: exactly the share, no change', function () {
    App\Models\Setting::put('qris_image_path', 'qris/test.png');
    DB::table('payment_methods')->where('name', 'QRIS')->update(['is_active' => true]);
    $o = splitOrder();
    [$b1, $b2] = $o->lines;

    guestPay($o, 1, [$b1->id, $b2->id], over: ['method' => 'qris'])->assertRedirect()->assertInertiaFlash('split_paid.method', 'QRIS')->assertInertiaFlash('split_paid.change', 0);
    expect(Payment::sole())->total->toBe(77000)->received->toBe(77000)->change->toBe(0)->guest_no->toBe(1)
        ->and(DB::table('payment_methods')->where('id', Payment::sole()->payment_method_id)->value('name'))->toBe('QRIS');
});

it('shows an open split bill as open, with who has paid, until the last guest', function () {
    $o = splitOrder();
    guestPay($o, 1, [$o->lines[0]->id])->assertRedirect();

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn (Assert $p) => $p
        ->where('open_bills.0.split', ['mode' => 'guest', 'parts' => 3, 'total' => null, 'paid' => [['payment_id' => Payment::sole()->id, 'guest' => 1, 'total' => 38500, 'method' => 'Cash', 'name' => null]]]));
    $this->actingAs($this->kasir)->get('/orders')->assertInertia(fn (Assert $p) => $p->where('tabs.open', 1)->where('tabs.completed', 0));
    expect(Bill::sole()->status)->toBe('open');
});

it('prints a receipt per guest, and an equal share as one line', function () {
    $o = splitOrder();
    guestPay($o, 2, [$o->lines[2]->id], 3)->assertRedirect();
    $p = Payment::sole();
    $this->actingAs($this->kasir)->get("/payments/{$p->id}/receipt")->assertInertia(fn (Assert $r) => $r->where('receipt.guest_name', 'Tazrin · Guest 2/3')->where('receipt.lines.0.name', 'Iced Orange')->where('receipt.total', 27500));

    $e = legacyEqual(splitOrder(), 2);
    sharePay($e, 2)->assertRedirect();
    $s = Payment::latest('id')->first();
    $this->actingAs($this->kasir)->get("/payments/{$s->id}/receipt")->assertInertia(fn (Assert $r) => $r->where('receipt.lines.0.name', 'Equal share 1 of 2')->where('receipt.total', $s->total));
});

/** A cashier order on the table of $o (same table, so it lands on the same open bill). */
function orderOn(Order $o, ?User $by = null): Order
{
    return OrderService::place(['type' => 'dine_in', 'table_id' => $o->bill->table_id, 'guest_name' => 'Late', 'lines' => [['menu_item_id' => test()->cupcake->id, 'qty' => 1, 'choice_ids' => []]]], $by, (string) Str::uuid());
}

it('keeps a split by item open for new orders: guest A pays and leaves, the table orders more (unassigned), guest B pays the rest, the bill closes and the table is free', function () {
    $o = splitOrder();
    guestPay($o, 1, [$o->lines[0]->id, $o->lines[2]->id], 2)->assertRedirect()->assertInertiaFlash('split_paid.closed', false);

    $late = orderOn($o, $this->kasir); // B's table orders more once the split has started
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn (Assert $p) => $p
        ->where('open_bills.0.split.mode', 'guest')->where('open_bills.0.orders', fn ($os) => collect($os)->pluck('id')->contains($late->id)));
    expect($late->bill_id)->toBe($o->bill_id)->and($late->lines[0]->payment_id)->toBeNull();

    guestPay($o, 2, [$o->lines[1]->id, $o->lines[3]->id, $o->lines[4]->id, $late->lines[0]->id], 2)->assertRedirect()->assertInertiaFlash('split_paid.closed', true);
    expect($o->bill->fresh()->status)->toBe('paid')->and(Payment::count())->toBe(2)->and(OrderLine::whereNull('payment_id')->count())->toBe(0);
    $table = $o->bill->table_id;
    expect(Bill::where('table_id', $table)->where('status', 'open')->exists())->toBeFalse();
});

it('adds a guest after the split started when the later lines have nobody to pay them', function () {
    $o = splitOrder();
    guestPay($o, 1, [$o->lines[0]->id, $o->lines[1]->id, $o->lines[2]->id, $o->lines[3]->id], 2)->assertRedirect();
    $late = orderOn($o, $this->kasir)->lines[0]; // guest 1 took four lines and left; the table orders one more

    guestPay($o, 3, [$late->id], 3)->assertRedirect();
    expect($o->bill->fresh()->split_parts)->toBe(3)->and($o->bill->fresh()->status)->toBe('open');
    guestPay($o, 2, [$o->lines[4]->id], 2)->assertRedirect()->assertInertiaFlash('split_paid.closed', true);
});

it('refuses new orders on a table whose bill is split equally (legacy; cashier and QR)', function () {
    $o = legacyEqual(splitOrder(), 2);
    sharePay($o, 2)->assertRedirect();

    foreach ([$this->kasir, null] as $by) {
        expect(fn () => orderOn($o, $by))->toThrow(ValidationException::class, 'being split');
    }
    expect(Order::count())->toBe(1);
});

it('refuses to accept a waiting order onto a legacy equal split, and accepts one onto a split by item', function () {
    $o = splitOrder();
    $waiting = orderOn($o); // QR-less cashier order on an unsplit bill is pending; make one waiting by hand
    $waiting->forceFill(['status' => 'waiting', 'source' => 'qr', 'accepted_by' => null, 'accepted_at' => null])->save();
    $o->bill->forceFill(['split_mode' => 'equal', 'split_parts' => 2, 'split_total' => 1])->save();

    expect(fn () => OrderService::accept($waiting, $this->kasir))->toThrow(ValidationException::class, 'being split');
    expect($waiting->fresh()->status)->toBe('waiting');

    $o->bill->forceFill(['split_mode' => 'guest', 'split_total' => null])->save();
    expect(OrderService::accept($waiting, $this->kasir)->status)->toBe('pending');
});

it('refuses to start a split while a QR order waits on the bill', function () {
    $o = splitOrder();
    orderOn($o)->forceFill(['status' => 'waiting', 'source' => 'qr', 'accepted_by' => null, 'accepted_at' => null])->save();

    guestPay($o, 1, [$o->lines[0]->id])->assertStatus(422)->assertJsonValidationErrors(['bill' => 'Accept or reject pending QR orders first.']);
    expect(Payment::count())->toBe(0)->and($o->bill->fresh()->split_mode)->toBeNull();
});

it('still takes orders on a table with no split', function () {
    $o = splitOrder();
    $second = orderOn($o, $this->kasir);

    expect($second->bill_id)->toBe($o->bill_id)->and($second->status)->toBe('pending');
});

it('shows an order of an equally split bill with its own figures, not the last share', function () {
    $o = legacyEqual(splitOrder(), 3);
    collect(range(1, 3))->each(fn () => PaymentService::payShare($o->bill, 3, 500000, (string) Str::uuid(), $this->kasir));

    $this->actingAs($this->kasir)->get('/orders')->assertInertia(fn (Assert $p) => $p
        ->where('orders.data.0.status', 'completed')->where('orders.data.0.detail.money.total', 162800)->where('orders.data.0.detail.money.subtotal', 148000)
        ->where('orders.data.0.total', 162800));
});

/** Two burgers on ONE line, as a cashier really enters them, plus a cupcake: 98.000, Rp 107.800 with tax. */
function qtyOrder(): Order
{
    return OrderService::place([
        'type' => 'dine_in', 'table_id' => Table::create(['name' => 'T'.Str::random(4), 'area' => 'Main', 'seats' => 4])->id, 'guest_name' => 'Tazrin',
        'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => test()->cupcake->id, 'qty' => 1, 'choice_ids' => []]],
    ], test()->kasir, (string) Str::uuid());
}

it('splits the units of one line between guests; quantities and money add up to the original bill', function () {
    $o = qtyOrder();
    [$burgers, $cake] = $o->lines;
    $stock = DB::table('stock_movements')->count();
    $units = fn (int $guest, array $u, array $over = []) => guestPay($o, $guest, array_keys($u), 2, $over + ['split' => ['guest' => $guest, 'parts' => 2, 'units' => $u]]);

    $key = (string) Str::uuid();
    $units(1, [$burgers->id => 1], ['idempotency_key' => $key])->assertRedirect()->assertInertiaFlash('split_paid.closed', false);
    $units(1, [$burgers->id => 1], ['idempotency_key' => $key])->assertRedirect(); // a retry does not take a second burger

    $lines = $o->lines()->get();
    expect($lines)->toHaveCount(3)
        ->and($burgers->fresh())->qty->toBe(1)->payment_id->toBeNull()
        ->and($lines->last()->only('name', 'qty', 'unit_price', 'payment_id'))->toBe(['name' => 'Cheese Burger', 'qty' => 1, 'unit_price' => 35000, 'payment_id' => Payment::sole()->id]);

    $units(2, [$burgers->id => 1, $cake->id => 1])->assertRedirect()->assertInertiaFlash('split_paid.closed', true);

    expect(Payment::orderBy('id')->pluck('total')->all())->toBe([38500, 69300]) // 107.800 together
        ->and((int) OrderLine::sum(DB::raw('qty * unit_price')))->toBe(98000)
        ->and((int) OrderLine::where('name', 'Cheese Burger')->sum('qty'))->toBe(2)
        ->and(OrderLine::whereNull('payment_id')->count())->toBe(0)
        ->and($o->bill->fresh()->status)->toBe('paid')
        ->and(DB::table('stock_movements')->count())->toBe($stock);
});

it('refuses more units than the line has left, units of a line not being paid, and leaves the line whole', function () {
    $o = qtyOrder();
    [$burgers, $cake] = $o->lines;
    $try = fn (array $ids, array $units, array $over = []) => guestPay($o, 1, $ids, 2, $over + ['split' => ['guest' => 1, 'parts' => 2, 'units' => $units]]);

    $try([$burgers->id], [$burgers->id => 3])->assertStatus(422)->assertJsonValidationErrors(['lines' => 'Only 2 × Cheese Burger left to pay']);
    $try([$burgers->id], [$burgers->id => 0])->assertStatus(422);
    $try([$burgers->id], [$cake->id => 1])->assertStatus(422)->assertJsonValidationErrors('lines');
    $try([$burgers->id], [$burgers->id => 1], ['received' => 1000])->assertStatus(422)->assertJsonValidationErrors('received'); // rolls the split line back

    expect(OrderLine::count())->toBe(2)->and($burgers->fresh()->qty)->toBe(2)->and(Payment::count())->toBe(0)->and($o->bill->fresh()->split_mode)->toBeNull();
});

it('prints the split guest name on that guest\'s receipt', function () {
    $o = splitOrder();
    $o->bill->forceFill(['guest_name' => 'Agus'])->save();
    [$b1, $b2] = $o->lines;
    $receipt = fn (Payment $p, string $label) => $this->actingAs($this->kasir)->get("/payments/{$p->id}/receipt")->assertInertia(fn (Assert $r) => $r->where('receipt.guest_name', $label));

    guestPay($o, 1, [$b1->id], 2, ['split' => ['guest' => 1, 'parts' => 2, 'name' => str_repeat('a', 41)]])->assertStatus(422)->assertJsonValidationErrors('split.name');
    guestPay($o, 1, [$b1->id], 2, ['split' => ['guest' => 1, 'parts' => 2, 'name' => 'Hamdi']])->assertRedirect()->assertInertiaFlash('split_paid.name', 'Hamdi');
    $receipt($first = Payment::sole(), 'Hamdi (1/2) · bill Agus');
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('open_bills.0.split.paid.0.name', 'Hamdi'));
    $this->actingAs($this->kasir)->get('/orders')->assertInertia(fn (Assert $p) => $p->where('orders.data.0.detail.payments.0.guest', 'Hamdi'));

    guestPay($o, 2, [$b2->id], 2)->assertRedirect();
    $receipt(Payment::latest('id')->first(), 'Agus · Guest 2/2');
});

it('stores the name of an equal share\'s guest', function () {
    $o = legacyEqual(splitOrder(), 2);
    sharePay($o, 2, ['name' => str_repeat('a', 41)])->assertStatus(422)->assertJsonValidationErrors('name');
    sharePay($o, 2, ['name' => 'Ñoño 🍜'])->assertRedirect()->assertInertiaFlash('split_paid.name', 'Ñoño 🍜');

    $this->actingAs($this->kasir)->get('/payments/'.Payment::sole()->id.'/receipt')->assertInertia(fn (Assert $r) => $r->where('receipt.guest_name', 'Ñoño 🍜 (1/2) · bill Tazrin'));
});
