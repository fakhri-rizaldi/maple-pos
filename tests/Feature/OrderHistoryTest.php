<?php

use App\Models\Bill;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\Unit;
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
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(['name' => 'Nadia']), fn ($u) => $u->assignRole('Kasir'));
    $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo(['pos.approve_refund', 'pos.approve_void'])));
    ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    $this->n = 0;
});

/** One order: 2 × burger + 1 × orange (95.000, Rp 104.500 with tax). Dine-in goes straight to the kitchen; takeaway waits for payment. */
function history(string $type = 'dine_in', string $guest = 'Guest'): Order
{
    $table = $type === 'dine_in' ? Table::create(['name' => 'Table '.++test()->n, 'area' => 'Main', 'seats' => 4])->id : null;

    return OrderService::place(['type' => $type, 'table_id' => $table, 'guest_name' => $guest, 'lines' => [
        ['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => test()->orange->id, 'qty' => 1, 'choice_ids' => []],
    ]], test()->kasir, (string) Str::uuid());
}

function pay(Order $o): Payment
{
    return PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), test()->kasir);
}

function ordersPage(array $query = [], ?User $as = null)
{
    return test()->actingAs($as ?? test()->kasir)->get('/orders?'.http_build_query($query));
}

it('lists the orders of today by default, newest first, with the design columns', function () {
    $paid = history('dine_in', 'Rafi');
    pay($paid);
    Carbon::setTestNow('2026-12-10 09:30:00 Asia/Jakarta');
    $take = history('takeaway', 'Dimas');

    ordersPage()->assertOk()->assertInertia(fn (Assert $page) => $page->component('orders/index')
        ->where('filters', ['date' => 'today', 'q' => '', 'status' => 'all', 'method' => null])
        ->where('orders.total', 2)
        ->where('orders.data.0.number', $take->number)
        ->where('orders.data.0.time', 'Today, 09:30')
        ->where('orders.data.0.where', 'Takeaway')
        ->where('orders.data.0.customer', 'Dimas')
        ->where('orders.data.0.items', 3)
        ->where('orders.data.0.method', null)
        ->where('orders.data.1.where', 'Dine in · Table 1')
        ->where('orders.data.1.total', 104500)
        ->where('orders.data.1.method', 'Cash')
        ->where('orders.data.1.status', 'completed')
        ->where('tabs', ['all' => 2, 'completed' => 1, 'open' => 1, 'voided' => 0, 'refunded' => 0]));
});

it('shows only the selected business day and presets', function () {
    history();
    Carbon::setTestNow('2026-12-09 20:00:00 Asia/Jakarta');
    $yesterday = history();
    Carbon::setTestNow('2026-12-03 20:00:00 Asia/Jakarta'); // 7 days back: outside "last 7 days"
    history();
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta');

    ordersPage()->assertInertia(fn (Assert $p) => $p->where('orders.total', 1)->where('range', ['from' => '2026-12-10', 'to' => '2026-12-10']));
    ordersPage(['date' => 'yesterday'])->assertInertia(fn (Assert $p) => $p->where('orders.total', 1)->where('orders.data.0.number', $yesterday->number)->where('orders.data.0.time', 'Yesterday, 20:00'));
    ordersPage(['date' => 'last7'])->assertInertia(fn (Assert $p) => $p->where('orders.total', 2)->where('range.from', '2026-12-04'));
    // 02:00 is still yesterday's trading day (the day starts at 04:00).
    Carbon::setTestNow('2026-12-11 02:00:00 Asia/Jakarta');
    ordersPage()->assertInertia(fn (Assert $p) => $p->where('range.to', '2026-12-10')->where('orders.total', 1));
});

it('searches by order number, bill number, guest name and table', function () {
    $a = history('dine_in', 'Rafi Ahmed');
    $b = history('takeaway', 'Dimas');
    $found = fn (string $q) => ordersPage(['q' => $q])->viewData('page')['props']['orders']['data'];

    expect(collect($found($a->number))->pluck('id')->all())->toBe([$a->id])
        ->and(collect($found($b->bill->number))->pluck('id')->all())->toBe([$b->id])
        ->and(collect($found('rafi'))->pluck('id')->all())->toBe([$a->id])
        ->and(collect($found('Table 1'))->pluck('id')->all())->toBe([$a->id])
        ->and($found('nobody'))->toBe([])
        ->and($found('%'))->toBe([]); // wildcards are literal
});

it('maps open, completed, voided and refunded and filters by them', function () {
    $open = history();                       // cashier dine-in, unpaid
    $done = history();
    pay($done);          // paid
    $void = history();
    OrderService::voidLines($void, $void->lines->modelKeys(), 'Guest left', $this->kasir);
    $refunded = history('takeaway');
    $p = pay($refunded);
    PaymentService::cancelTakeaway($p, 'Changed mind', $this->kasir, $this->manager, true);

    $status = fn (string $s) => collect(ordersPage(['status' => $s])->viewData('page')['props']['orders']['data'])->pluck('id')->all();
    expect($status('open'))->toBe([$open->id])
        ->and($status('completed'))->toBe([$done->id])
        ->and($status('voided'))->toBe([$void->id])
        ->and($status('refunded'))->toBe([$refunded->id])
        ->and($status('all'))->toHaveCount(4);
    ordersPage()->assertInertia(fn (Assert $page) => $page->where('tabs', ['all' => 4, 'completed' => 1, 'open' => 1, 'voided' => 1, 'refunded' => 1]));
    ordersPage(['status' => 'bogus'])->assertSessionHasErrors('status');
});

it('totals what is still due for an open order across its bill and what was voided or refunded', function () {
    $table = Table::create(['name' => 'Table 4', 'area' => 'Main', 'seats' => 4]);
    $place = fn () => OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Tazrin', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $first = $place();
    $second = $place(); // same bill: two orders of 35.000 (+10% tax = 38.500 each, 77.000 together)

    ordersPage()->assertInertia(fn (Assert $p) => $p->where('orders.data.0.total', 77000)->where('orders.data.1.total', 77000)
        ->where('orders.data.0.detail.money.total', 38500)
        ->where('orders.data.0.detail.timeline.1.label', 'Open bill')
        ->where('orders.data.0.detail.timeline.1.meta', 'waiting for payment · 2 orders on Table 4'));

    OrderService::voidLines($second, $second->lines->modelKeys(), 'Out of stock', $this->kasir);
    ordersPage(['status' => 'voided'])->assertInertia(fn (Assert $p) => $p->where('orders.data.0.total', 35000)->where('summary.voids', 1)->where('summary.void_amount', 35000));
});

it('filters by payment method', function () {
    $cash = history();
    pay($cash);
    history(); // unpaid: no method
    $methodId = DB::table('payment_methods')->where('name', 'Cash')->value('id');

    expect(collect(ordersPage(['method' => $methodId])->viewData('page')['props']['orders']['data'])->pluck('id')->all())->toBe([$cash->id]);
    ordersPage(['method' => DB::table('payment_methods')->where('name', 'QRIS')->value('id')])->assertInertia(fn (Assert $p) => $p->where('orders.total', 0));
    ordersPage(['method' => 9999])->assertSessionHasErrors('method');
    ordersPage()->assertInertia(fn (Assert $p) => $p->where('methods', [['id' => $methodId, 'name' => 'Cash']])); // only active methods are offered
});

it('paginates 8 per page on the server', function () {
    foreach (range(1, 9) as $i) {
        history();
    }
    ordersPage()->assertInertia(fn (Assert $p) => $p->has('orders.data', 8)->where('orders.total', 9)->where('orders.last_page', 2));
    ordersPage(['page' => 2])->assertInertia(fn (Assert $p) => $p->has('orders.data', 1)->where('orders.current_page', 2));
});

it('summarises the selected days', function () {
    $paid = history('dine_in');
    pay($paid);                       // 104.500
    $cancelled = history('takeaway');
    $p = pay($cancelled);       // 104.500, refunded
    PaymentService::cancelTakeaway($p, 'Changed mind', $this->kasir, $this->manager, true);
    $void = history();
    OrderService::voidLines($void, [$void->lines->first()->id], 'Wrong dish', $this->kasir); // 70.000 voided, order stays open
    history('takeaway');

    ordersPage()->assertInertia(fn (Assert $page) => $page->where('summary', [
        'orders' => 4, 'dine_in' => 2, 'takeaway' => 2, 'gross' => 104500,
        'voids' => 1, 'void_amount' => 70000, 'void_waste' => 0, 'refunds' => 1, 'refund_amount' => 104500,
    ]));
});

it('counts a restaurant mistake as waste when its stock was written off', function () {
    $bun = stocked('Bun', 20);
    $this->burger->recipeLines()->create(['ingredient_id' => $bun->id, 'qty' => 1, 'unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'base_qty' => 1]);
    $o = history();
    OrderService::advance($o, 'cooking', $this->kasir);
    OrderService::wasteMistake($o, [$o->lines->first()->id], 'Quality issue', $this->kasir);

    ordersPage()->assertInertia(fn (Assert $p) => $p->where('summary.voids', 1)->where('summary.void_waste', 1));
});

it('returns the stock of a part void on the voided copy of the line, which is no waste', function () {
    // A part void after cooking no longer exists (no void from Cooking on): the copy is checked on a pending order.
    $bun = stocked('Bun', 20);
    $this->burger->recipeLines()->create(['ingredient_id' => $bun->id, 'qty' => 1, 'unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'base_qty' => 1]);
    $o = history();
    $line = $o->lines->first(); // 2 × burger
    OrderService::voidLines($o, [$line->id], 'Wrong dish', $this->kasir, units: 1);

    $copy = $o->lines()->whereNotNull('voided_at')->sole();
    expect($copy)->split_from_id->toBe($line->id)->qty->toBe(1)
        ->and(StockMovement::where('type', 'return_void')->sole()->reference_id)->toBe($copy->id);
    ordersPage()->assertInertia(fn (Assert $p) => $p->where('summary.voids', 1)->where('summary.void_waste', 0));
});

it('builds the timeline from the existing timestamps', function () {
    $o = history();
    Carbon::setTestNow('2026-12-10 08:05:00 Asia/Jakarta');
    OrderService::advance($o, 'cooking', $this->kasir);
    Carbon::setTestNow('2026-12-10 08:15:00 Asia/Jakarta');
    OrderService::advance($o, 'ready', $this->kasir);
    Carbon::setTestNow('2026-12-10 08:20:00 Asia/Jakarta');
    OrderService::advance($o, 'served', $this->kasir);
    Carbon::setTestNow('2026-12-10 08:30:00 Asia/Jakarta');
    pay($o);

    ordersPage()->assertInertia(fn (Assert $p) => $p->where('orders.data.0.detail.timeline', [
        ['label' => 'Order placed', 'meta' => '08:00 · Nadia', 'state' => 'done'],
        ['label' => 'Cooking', 'meta' => '08:05 · Kitchen', 'state' => 'done'],
        ['label' => 'Ready', 'meta' => '08:15 · Kitchen', 'state' => 'done'],
        ['label' => 'Served', 'meta' => '08:20', 'state' => 'done'],
        ['label' => 'Paid', 'meta' => '08:30 · by Nadia · Cash', 'state' => 'done'],
    ])->where('orders.data.0.detail.payments.0.received', 200000)->where('orders.data.0.detail.payments.0.change', 95500));
});

it('offers reprint, refund and void only when the user may and the order is eligible', function () {
    $take = history('takeaway');
    $paid = pay($take);           // paid takeaway, still pending: refundable
    $dine = history();                                           // open dine-in: voidable, not reprintable
    $actions = fn (Order $o, ?User $as = null) => collect(ordersPage([], $as)->viewData('page')['props']['orders']['data'])->firstWhere('id', $o->id)['detail']['actions'];

    expect($actions($take))->toMatchArray(['reprint' => "/payments/{$paid->id}/receipt", 'refund' => ['payment_id' => $paid->id, 'total' => 104500, 'pickup_number' => $take->bill->fresh()->pickup_number, 'is_cash' => true], 'go_to_bill' => null])
        ->and($actions($take)['void'])->toBeNull() // paid lines cannot be voided
        ->and($actions($dine))->toMatchArray(['reprint' => null, 'refund' => null, 'go_to_bill' => '/pos'])
        ->and($actions($dine)['void']['lines'])->toHaveCount(2);

    OrderService::advance($take, 'cooking', $this->kasir); // the kitchen started: no refund any more
    expect($actions($take)['refund'])->toBeNull();
    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    expect($actions($dine, $owner)['void'])->not->toBeNull();
    OrderService::advance($dine, 'cooking', $this->kasir); // and no void, not even for the Owner
    expect($actions($dine, $owner)['void'])->toBeNull();
    // A role without the void or order permission sees none of them.
    $viewer = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Viewer'])->givePermissionTo('reports.orders')));
    expect($actions($take, $viewer))->toMatchArray(['reprint' => null, 'refund' => null, 'void' => null, 'go_to_bill' => null]);
});

it('keeps void and refund on their existing endpoints and rules', function () {
    $o = history();
    OrderService::advance($o, 'cooking', $this->kasir);
    $line = $o->lines->first();
    // After the kitchen started the void endpoint refuses, PIN or not; a restaurant mistake is wasted instead.
    $this->actingAs($this->kasir)->postJson("/orders/{$o->id}/void", ['line_ids' => [$line->id], 'reason' => 'x', 'approver_username' => $this->manager->username, 'approver_pin' => '123456'])->assertStatus(422);
    $this->actingAs($this->kasir)->postJson("/orders/{$o->id}/waste-mistake", ['line_ids' => [$line->id], 'reason' => 'Wrong item cooked'])->assertRedirect();
    expect($line->fresh()->void_reason)->toBe('Restaurant mistake · Wrong item cooked');
    ordersPage()->assertInertia(fn (Assert $p) => $p->where('orders.data.0.detail.actions.void', null)); // cooking: Order History offers no void
});

it('is open to Kasir and Owner, closed to Dapur and guests', function () {
    $this->get('/orders')->assertRedirect('/login');
    foreach (['Kasir' => 200, 'Owner' => 200, 'Dapur' => 403] as $role => $code) {
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)))->get('/orders')->assertStatus($code);
    }
});

it('stays within a fixed number of queries however many orders are on the page', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ordersPage()->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $i) {
        pay(history());
    }
    ordersPage(); // warms the permission cache
    $few = $count();
    foreach (range(1, 8) as $i) {
        pay(history());
    }
    $many = $count();

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(30);
});

it('shows an open equal-split bill as the remainder due, in the list and the export', function () {
    $o = history();
    $o->bill->forceFill(['split_mode' => 'equal', 'split_parts' => 3, 'split_total' => 104500])->save(); // a bill split equally before equal splits were retired
    PaymentService::payShare($o->bill, 3, 200000, (string) Str::uuid(), $this->kasir); // split_total 104.500 → shares of 34.833

    $row = ordersPage()->viewData('page')['props']['orders']['data'][0];
    $csv = collect(explode("\n", substr($this->actingAs(User::factory()->create()->assignRole('Owner'))->get('/orders/export')->streamedContent(), 3)))->map(fn ($l) => str_getcsv($l, ',', '"', ''))->all();

    expect($row['total'])->toBe(104500 - 34833)->and($csv[1][10])->toBe((string) (104500 - 34833));
});

it('shows a voided promo line at its net value, not the gross price', function () {
    $tea = tap(dish('Promo Tea', []))->update(['price' => 8000]);
    \App\Models\MenuDiscount::create(['name' => 'Tea week', 'type' => 'percent', 'value' => 20, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->attach($tea->id);
    $o = OrderService::place(['type' => 'takeaway', 'guest_name' => 'G', 'lines' => [['menu_item_id' => $tea->id, 'qty' => 3, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    ordersPage()->assertInertia(fn (Assert $p) => $p->where('orders.data.0.detail.actions.void.lines.0.amount', 24000 - 4800));

    OrderService::voidLines($o, $o->lines->modelKeys(), 'Guest left', $this->kasir);
    ordersPage(['status' => 'voided'])->assertInertia(fn (Assert $p) => $p->where('orders.data.0.total', 19200)->where('summary.void_amount', 19200));
});

it('keeps the figures and tax label of a paid order of a two-order bill after the tax mode and rate change', function () {
    \App\Models\Setting::put('service_rate', 5);
    $table = Table::create(['name' => 'Table 9', 'area' => 'Main', 'seats' => 4]);
    $place = fn () => OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Tazrin', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $first = $place();
    $second = $place();
    PaymentService::pay($first->bill, [...$first->lines->modelKeys(), ...$second->lines->modelKeys()], [], null, 200000, (string) Str::uuid(), $this->kasir);
    $money = fn () => collect(ordersPage()->viewData('page')['props']['orders']['data'])->firstWhere('id', $first->id)['detail']['money'];
    $before = $money();
    // 35.000 + service 1.750 + 10% of 36.750 = 3.675 → 40.425 → 40.400.
    expect($before)->toMatchArray(['subtotal' => 35000, 'service' => 1750, 'tax' => 3675, 'total' => 40400, 'tax_rate' => 10, 'tax_included' => false]);

    foreach (['tax_included' => true, 'service_taxed' => false, 'tax_rate' => 12] as $k => $v) {
        \App\Models\Setting::put($k, $v);
    }

    expect($money())->toBe($before);
});
