<?php

use App\Models\Bill;
use App\Models\MenuDiscount;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\Insights\Forecast;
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
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta'); // Thursday
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo(['pos.approve_refund', 'pos.approve_void'])));
    $this->shift = ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    $this->n = 0;
});

/** One placed order: 2 × burger + 1 × orange (95.000). */
function salesOrder(string $type = 'takeaway'): Order
{
    $table = $type === 'dine_in' ? Table::create(['name' => 'T'.++test()->n, 'area' => 'Main', 'seats' => 4])->id : null;

    return OrderService::place(['type' => $type, 'table_id' => $table, 'guest_name' => 'G', 'lines' => [
        ['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => test()->orange->id, 'qty' => 1, 'choice_ids' => []],
    ]], test()->kasir, (string) Str::uuid());
}

function salesPay(Order $o, array $lines = [], array $lineDiscounts = [], ?array $billDiscount = null): Payment
{
    return PaymentService::pay($o->bill, $lines ?: $o->lines->modelKeys(), $lineDiscounts, $billDiscount, 500000, (string) Str::uuid(), test()->kasir);
}

/** A bare payment row of $total at $at (subtotal = total), for range, chart and comparison tests. */
function salesRow(int $total, string $at, ?string $refundedAt = null): int
{
    $bill = Bill::forceCreate(['number' => 'SR-'.Str::random(8), 'type' => 'takeaway', 'guest_name' => 'G', 'status' => 'paid', 'business_date' => substr($at, 0, 10), 'opened_at' => $at]);

    return DB::table('payments')->insertGetId(['bill_id' => $bill->id, 'shift_id' => test()->shift->id, 'payment_method_id' => 1, 'user_id' => test()->kasir->id, 'idempotency_key' => (string) Str::uuid(),
        'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => $at, 'refunded_at' => $refundedAt]);
}

function salesReport(array $query = [], ?User $as = null)
{
    return test()->actingAs($as ?? test()->owner)->get('/reports/sales?'.http_build_query($query));
}

it('computes gross, discounts, tax and net from the stored payments, not from menu prices', function () {
    $a = salesOrder();
    $lineId = $a->lines->firstWhere('menu_item_id', $this->burger->id)->id;
    salesPay($a, [], [$lineId => ['type' => 'percent', 'value' => 10]], ['type' => 'amount', 'value' => 5000]); // 95.000 - 7.000 line - 5.000 bill = 83.000 + 10% tax = 91.300
    $b = salesOrder();
    $paid = salesPay($b);                                                                                        // 95.000 + 9.500 = 104.500
    PaymentService::cancelTakeaway($paid, 'Changed mind', $this->kasir, $this->manager, true);                         // refunded today
    salesOrder();                                                                                                 // unpaid: not a sale
    $this->burger->update(['price' => 1]);                                                                        // later price edits change nothing

    salesReport(['range' => 'today'])->assertOk()->assertInertia(fn (Assert $p) => $p->component('reports/sales')
        ->where('breakdown', ['gross' => 190000, 'discounts' => 12000, 'promo_discounts' => 0, 'service' => 0, 'tax' => 9500 + 8300, 'rounding' => 0, 'total' => 91300 + 104500, 'refunds' => 104500, 'net' => 91300])
        ->where('kpis.gross.value', 190000)->where('kpis.net.value', 91300)->where('kpis.orders.value', 2)->where('kpis.average.value', 45650)
        ->where('kpis.refunds', ['value' => 104500, 'count' => 1])
        ->where('methods', [['name' => 'Cash', 'total' => 195800, 'share' => 100]]));
    // gross - discounts + service + tax + rounding = total
    expect(190000 - 12000 + 0 + 17800)->toBe(195800);
});

it('counts a split bill once: every payment row once, the order once', function () {
    $o = salesOrder('dine_in');
    [$burgers, $orange] = [$o->lines->firstWhere('menu_item_id', $this->burger->id), $o->lines->firstWhere('menu_item_id', $this->orange->id)];
    salesPay($o, [$burgers->id]);   // 70.000 + 7.000
    salesPay($o, [$orange->id]);    // 25.000 + 2.500

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        ->where('kpis.gross.value', 95000)->where('kpis.net.value', 104500)->where('kpis.orders.value', 1)->where('kpis.dine_in', 1)->where('kpis.takeaway', 0)
        ->where('methods.0.total', 104500)
        ->where('top_items.qty', fn ($t) => collect($t)->pluck('qty', 'name')->all() === ['Cheese Burger' => 2, 'Iced Orange' => 1])
        ->where('top_items.revenue.0.revenue', 70000));
});

it('compares with the previous range of equal length and gives null when it had no sales', function () {
    salesRow(150000, '2026-12-10 09:00:00');
    salesRow(100000, '2026-12-09 09:00:00');
    salesRow(60000, '2026-12-09 10:00:00');

    // today vs yesterday: 150.000 against 160.000, one order against two
    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p->where('previous', ['from' => '2026-12-09', 'to' => '2026-12-09'])
        ->where('kpis.net', ['value' => 150000, 'change_pct' => -6.3])->where('kpis.orders', ['value' => 1, 'change_pct' => -50])->where('kpis.average', ['value' => 150000, 'change_pct' => 87.5]));
    // custom 9-10 Dec: previous is 7-8 Dec with nothing
    salesReport(['range' => 'custom', 'from' => '2026-12-09', 'to' => '2026-12-10'])->assertInertia(fn (Assert $p) => $p->where('previous', ['from' => '2026-12-07', 'to' => '2026-12-08'])
        ->where('kpis.net', ['value' => 310000, 'change_pct' => null])->where('kpis.gross.change_pct', null));
    // this month (1-10 Dec) against 21-30 Nov
    salesReport()->assertInertia(fn (Assert $p) => $p->where('filters.range', 'month')->where('previous', ['from' => '2026-11-21', 'to' => '2026-11-30']));
    salesReport(['range' => 'week'])->assertInertia(fn (Assert $p) => $p->where('range', ['from' => '2026-12-07', 'to' => '2026-12-10', 'days' => 4]));
});

it('assigns payments to business days (before 04:00 is still the previous day)', function () {
    salesRow(40000, '2026-12-11 02:00:00');
    salesRow(10000, '2026-12-10 03:59:00');
    salesRow(5000, '2026-12-10 04:00:00');

    salesReport(['range' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-10'])->assertInertia(fn (Assert $p) => $p->where('kpis.net.value', 40000 + 5000));
    salesReport(['range' => 'custom', 'from' => '2026-12-09', 'to' => '2026-12-09'])->assertInertia(fn (Assert $p) => $p->where('kpis.net.value', 10000));
});

it('charts by hour for one day and by day otherwise, netting refunds on the day they were paid out', function () {
    salesRow(30000, '2026-12-10 09:15:00');
    salesRow(20000, '2026-12-10 09:45:00');
    salesRow(50000, '2026-12-10 13:00:00');
    salesRow(70000, '2026-12-09 09:00:00');
    salesRow(25000, '2026-12-08 10:00:00', '2026-12-09 11:00:00'); // sold on the 8th, refunded on the 9th

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        // Every opening hour (10:00-22:00 by default) is a column, plus 09:00 which sold before opening.
        ->where('chart', fn ($c) => collect($c)->pluck('label')->all() === ['09:00', ...array_map(fn ($h) => sprintf('%02d:00', $h), range(10, 22))]
            && collect($c)->mapWithKeys(fn ($x) => [$x['label'] => [$x['net'], $x['prev']]])->only(['09:00', '10:00', '11:00', '13:00'])->all() === ['09:00' => [50000, 70000], '10:00' => [0, 0], '11:00' => [0, -25000], '13:00' => [50000, 0]]));
    salesReport(['range' => 'custom', 'from' => '2026-12-08', 'to' => '2026-12-10'])->assertInertia(fn (Assert $p) => $p
        ->where('chart', fn ($c) => collect($c)->map(fn ($x) => [$x['label'], $x['net']])->all() === [['8 Dec', 25000], ['9 Dec', 70000 - 25000], ['10 Dec', 100000]])
        ->where('kpis.refunds', ['value' => 25000, 'count' => 1]));
});

it('ranks the top 5 items by quantity and by revenue, skipping voided lines and refunded payments', function () {
    $items = collect(['A' => 10000, 'B' => 5000, 'C' => 2000, 'D' => 1000, 'E' => 500, 'F' => 100])->map(fn ($price, $name) => tap(dish($name, []))->update(['price' => $price]));
    // qty per item: A 1, B 2, C 5, D 9, E 20, F 30; revenue: A 10.000, B 10.000, C 10.000, D 9.000, E 10.000, F 3.000
    foreach (['A' => 1, 'B' => 2, 'C' => 5, 'D' => 9, 'E' => 20, 'F' => 30] as $name => $qty) {
        $o = OrderService::place(['type' => 'takeaway', 'table_id' => null, 'guest_name' => 'G', 'lines' => [['menu_item_id' => $items[$name]->id, 'qty' => $qty, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
        salesPay($o);
    }
    $refunded = salesOrder();
    PaymentService::cancelTakeaway(salesPay($refunded), 'x', $this->kasir, $this->manager, true); // its 2 burgers and orange must not count
    $voided = OrderService::place(['type' => 'takeaway', 'table_id' => null, 'guest_name' => 'G', 'lines' => [['menu_item_id' => $items['A']->id, 'qty' => 50, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    OrderService::voidLines($voided, $voided->lines->modelKeys(), 'Left', $this->kasir);

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        ->where('top_items.qty', fn ($t) => collect($t)->pluck('name')->all() === ['F', 'E', 'D', 'C', 'B'] && $t[0]['qty'] === 30)
        ->where('top_items.revenue', fn ($t) => collect($t)->pluck('name')->all() === ['A', 'B', 'C', 'E', 'D'] && $t[0]['revenue'] === 10000)
        ->where('kpis.portions.value', 1 + 2 + 5 + 9 + 20 + 30)); // Σ qty of every item sold; refunded and voided lines excluded
});

it('counts portions sold, compared with the previous period, and exports them', function () {
    salesPay(salesOrder());                                            // today: 2 burgers + 1 orange = 3
    Carbon::setTestNow('2026-12-09 12:00:00 Asia/Jakarta');
    salesPay(salesOrder());
    salesPay(salesOrder());                                            // yesterday: 6
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p->where('kpis.portions', ['value' => 3, 'change_pct' => -50]));
    expect($this->get('/reports/sales/export?range=today')->streamedContent())->toContain('"Portions sold",3');
});

it('validates the range', function () {
    salesReport(['range' => 'bogus'])->assertSessionHasErrors('range');
    salesReport(['range' => 'custom'])->assertSessionHasErrors(['from', 'to']);
    salesReport(['range' => 'custom', 'from' => '2026-12-10', 'to' => '2026-12-01'])->assertSessionHasErrors('to');
    salesReport(['range' => 'custom', 'from' => '2025-12-01', 'to' => '2026-12-10'])->assertSessionHasErrors('to');
    salesReport(['range' => 'custom', 'from' => '2025-12-10', 'to' => '2026-12-09'])->assertOk(); // exactly one year
});

it('is for holders of reports.sales only', function () {
    salesReport(as: $this->kasir)->assertForbidden();
    salesReport(as: tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')))->assertForbidden();
    salesReport(as: $this->owner)->assertOk();
    $lead = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Lead'])->givePermissionTo('reports.sales')));
    salesReport(as: $lead)->assertOk();
    $titles = collect(test()->actingAs($lead)->get('/dashboard')->viewData('page')['props']['nav'])->pluck('title')->all();
    expect($titles)->toContain('Reports');
    expect(collect(test()->actingAs($this->kasir)->get('/dashboard')->viewData('page')['props']['nav'])->pluck('title')->all())->not->toContain('Reports');
    auth()->logout();
    $this->get('/reports/sales')->assertRedirect();
});

it('stays within a fixed number of queries however many payments there are', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        salesReport()->assertOk();

        return count(DB::getQueryLog());
    };
    salesRow(1000, '2026-12-05 10:00:00');
    $count(); // warms the permission and settings caches
    $few = $count();
    foreach (range(1, 30) as $i) {
        salesRow(1000, '2026-12-0'.(($i % 9) + 1).' 10:00:00');
    }
    $many = $count();

    expect($many)->toBeLessThanOrEqual($few)->and($many)->toBeLessThanOrEqual(20);
});

/** A tea promo (20%) on 3 × 8.000 = 4.800 off, as a takeaway order. */
function promoSalesOrder(string $type = 'takeaway'): Order
{
    $tea = MenuItem::firstWhere('name', 'Promo Tea') ?? tap(dish('Promo Tea', []))->update(['price' => 8000]);
    MenuDiscount::firstOrCreate(['name' => 'Tea week'], ['type' => 'percent', 'value' => 20, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->syncWithoutDetaching($tea->id);

    return OrderService::place(['type' => $type, 'table_id' => $type === 'dine_in' ? Table::create(['name' => 'P'.++test()->n, 'area' => 'Main', 'seats' => 4])->id : null, 'guest_name' => 'G',
        'lines' => [['menu_item_id' => $tea->id, 'qty' => 3, 'choice_ids' => []]]], test()->kasir, (string) Str::uuid());
}

it('splits discounts into promo and other: a promo line, a manual line and a bill discount', function () {
    $o = promoSalesOrder();
    $b = salesOrder();
    $line = $b->lines->firstWhere('menu_item_id', $this->burger->id)->id;
    salesPay($o);
    salesPay($b, [], [$line => ['type' => 'percent', 'value' => 10]], ['type' => 'amount', 'value' => 5000]); // 7.000 manual + 5.000 bill

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        ->where('breakdown.discounts', 4800 + 12000)->where('breakdown.promo_discounts', 4800)
        ->where('promos.0.name', 'Tea week')->where('promos.0.qty', 3)->where('promos.0.discount', 4800)->has('promos', 1));
    $csv = $this->get('/reports/sales/export?range=today')->streamedContent();
    expect($csv)->toContain('"Promo discounts",4800')->toContain("Promos\nPromo,Items,\"Discount (Rp)\"\n\"Tea week\",3,4800");
});

it('counts a promo line split between two guests once', function () {
    $o = promoSalesOrder('dine_in');
    $id = $o->lines[0]->id;
    PaymentService::pay($o->bill, [$id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2, 'units' => [$id => 1]]);
    PaymentService::pay($o->bill, [$id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 2, 'parts' => 2, 'units' => []]);

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        ->where('breakdown.promo_discounts', 4800)->where('breakdown.discounts', 4800)->where('promos.0.name', 'Tea week')->where('promos.0.qty', 3)->where('promos.0.discount', 4800)->has('promos', 1));
});

it('keeps the promo of a refunded takeaway in discounts, refunds and the promo list (the list sums to the row)', function () {
    $paid = salesPay(promoSalesOrder());
    PaymentService::cancelTakeaway($paid, 'Changed mind', $this->kasir, $this->manager, true);

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p
        ->where('breakdown.promo_discounts', 4800)->where('breakdown.discounts', 4800)->where('kpis.refunds.count', 1)->where('promos.0.discount', 4800)->has('promos', 1)
        ->where('promos', fn ($l) => collect($l)->sum('discount') === 4800));
});

it('shows no promo rows when no promo ran', function () {
    salesPay(salesOrder());

    salesReport(['range' => 'today'])->assertInertia(fn (Assert $p) => $p->where('breakdown.promo_discounts', 0)->where('promos', []));
    expect($this->get('/reports/sales/export?range=today')->streamedContent())->not->toContain('Promo');
});

it('adds the breakdown up to the total and keeps PPN out of gross and net sales with one payment before tax and one with tax included', function () {
    Setting::put('service_rate', 5);
    salesPay(salesOrder());                       // 95.000 + service 4.750 + 10% of 99.750 = 9.975 → 109.725 → 109.700
    Setting::put('tax_included', true);
    $inc = salesPay(salesOrder());                // 95.000 holds 8.636 PPN; service 5% of 86.364 = 4.318, its PPN 431 → 99.749 → 99.700
    expect($inc)->tax->toBe(9067)->total->toBe(99700)->tax_included->toBeTrue();

    $b = salesReport(['range' => 'today'])->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('breakdown', ['gross' => 95000 + 95000 - 8636, 'discounts' => 0, 'promo_discounts' => 0, 'service' => 4750 + 4318, 'tax' => 9975 + 9067, 'rounding' => -25 - 49, 'total' => 109700 + 99700, 'refunds' => 0, 'net' => 209400]))
        ->inertiaProps('breakdown');
    // gross - discounts + service + tax + rounding = total, across both modes
    expect($b['gross'] - $b['discounts'] + $b['service'] + $b['tax'] + $b['rounding'])->toBe($b['total'])
        ->and(array_sum(Forecast::salesByDay(now()->toImmutable()->subDay(), now()->toImmutable()->addDay())))->toBe(95000 + 95000 - 8636); // net sales before tax
});
