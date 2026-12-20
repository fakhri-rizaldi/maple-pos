<?php

use App\Events\NotificationPushed;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\Table;
use App\Models\Unit;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\Notify;
use App\Services\NotifyEvents;
use App\Services\OpnameService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ScheduledNotices;
use App\Services\ShiftService;
use App\Services\StockLedger;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// 2026-12-14 is a Monday. Times are Jakarta.
beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    ParameterValue::seedFromData();
    $this->owner = tap(User::factory()->create(['name' => 'Tony Owner']), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(['name' => 'Kay Kasir']), fn ($u) => $u->assignRole('Kasir'));
    $this->dapur = tap(User::factory()->create(['name' => 'Budi Dapur']), fn ($u) => $u->assignRole('Dapur'));
    $this->rows = fn (?User $u = null, ?string $event = null) => DB::table('notifications')->when($u, fn ($q) => $q->where('notifiable_id', $u->id))->when($event, fn ($q) => $q->where('event', $event))->get();
    $this->data = fn ($row) => json_decode($row->data, true);
    $this->table = Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 4]);
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function nAt(string $t): CarbonImmutable
{
    $at = CarbonImmutable::parse($t, 'Asia/Jakarta');
    Carbon::setTestNow($at);
    CarbonImmutable::setTestNow($at);

    return $at;
}

function nSell(array $dishes, ?User $by = null, string $type = 'dine_in'): Order
{
    return OrderService::place(['type' => $type, 'table_id' => $type === 'dine_in' ? test()->table->id : null, 'guest_name' => 'Rina',
        'lines' => collect($dishes)->map(fn ($d) => ['menu_item_id' => $d->id, 'qty' => 1, 'choice_ids' => []])->all()], $by ?? test()->kasir, (string) Str::uuid());
}

function nWork(User $u, string $start, string $end, array $off = []): User
{
    $u->schedules()->create(['effective_from' => '2026-12-14', 'start' => $start, 'end' => $end, 'days_off' => $off]);

    return $u->fresh();
}

// ---- orders -----------------------------------------------------------------------------------------------------------

it('tells the kitchen when a cooking item is wasted as a restaurant mistake, once per action, and nothing for a void before the kitchen', function () {
    openShift($this->kasir);
    $burger = dish('Burger', [stocked('Bun', 20)->id => 1]);
    $fries = dish('Fries', [stocked('Potato', 20)->id => 1]);
    $this->actingAs($this->kasir);
    $early = nSell([$burger]);
    OrderService::voidLines($early, $early->lines->modelKeys(), 'Changed mind', $this->kasir);
    expect(($this->rows)(null, 'item_voided_after_cooking'))->toHaveCount(0); // still pending: before the kitchen

    $order = nSell([$burger, $fries]);
    OrderService::advance($order, 'cooking', $this->kasir);
    OrderService::wasteMistake($order, [$order->lines->first()->id], 'Wrong item cooked', $this->kasir);

    $rows = ($this->rows)(null, 'item_voided_after_cooking');
    expect($rows->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $this->dapur->id])->sort()->values()->all()) // ticked: Owner, Dapur; the cashier who did it is skipped
        ->and(($this->data)($rows->first()))->toMatchArray(['title' => "Item wasted · {$order->number}", 'popup' => true]);
    expect(($this->data)($rows->first())['detail'])->toContain('1 × Burger')->toContain('Restaurant mistake · Wrong item cooked')->toContain("by {$this->kasir->name}");
});

it('tells the Owner once when one cashier passes the voids limit in the open shift, and counts cashiers separately', function () {
    openShift($this->kasir);
    Setting::put('notify_voids_per_shift', 2);
    $burger = dish('Burger', [stocked('Bun', 50)->id => 1]);
    $other = tap(User::factory()->create(['name' => 'Second Kasir']), fn ($u) => $u->assignRole('Kasir'));
    $void = function (User $by) use ($burger) {
        $this->actingAs($by);
        $o = nSell([$burger], $by);
        OrderService::voidLines($o, $o->lines->modelKeys(), 'Mistake', $by);
    };

    $void($this->kasir);
    $void($this->kasir);
    $void($other);
    expect(($this->rows)(null, 'many_voids'))->toHaveCount(0); // 2 and 1: nobody is over 2
    $void($this->kasir);
    $void($this->kasir);

    $rows = ($this->rows)(null, 'many_voids');
    // Told: the Owner only. A plain cashier (here $other) does not hear about a colleague's voids (ruling K); Kay did it herself.
    expect($rows->pluck('notifiable_id')->all())->toBe([$this->owner->id])
        ->and(($this->data)($rows->first())['title'])->toContain('Kay Kasir')->and(($this->data)($rows->first())['detail'])->toContain('3 voided')
        ->and(($this->data)($rows->first())['action']['url'])->toBe('/orders');

    // A limit of 0 means "always tell": the first void of a cashier fires.
    DB::table('notifications')->delete();
    Setting::put('notify_voids_per_shift', 0);
    $third = tap(User::factory()->create(['name' => 'Third Kasir']), fn ($u) => $u->assignRole('Kasir'));
    $void($third);
    expect(($this->rows)($this->owner, 'many_voids'))->toHaveCount(1);
});

it('tells the Owner about a refund, with who, amount and reason, and not the cashier who did it', function () {
    openShift($this->kasir);
    $burger = dish('Burger', [stocked('Bun', 5)->id => 1]);
    $this->actingAs($this->kasir);
    $order = nSell([$burger], $this->kasir, 'takeaway');
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    PaymentService::cancelTakeaway($p, 'Guest changed their mind', $this->kasir, $this->owner, true);

    $rows = ($this->rows)(null, 'refund_done');
    $colleague = tap(User::factory()->create(['name' => 'Other Kasir']), fn ($u) => $u->assignRole('Kasir'));
    expect($rows->pluck('notifiable_id')->all())->toContain($this->owner->id)->not->toContain($this->kasir->id)->not->toContain($colleague->id);
    $d = ($this->data)(($this->rows)($this->owner, 'refund_done')->first());
    expect($d['detail'])->toContain('Rp '.number_format($p->total, 0, ',', '.'))->toContain('Guest changed their mind')->toContain('Kay Kasir')->and($d['action']['url'])->toBe('/orders');
    expect(($this->rows)(null, 'item_voided_after_cooking'))->toHaveCount(0); // the refund's own voids are not "after cooking"
    expect(($this->rows)(null, 'many_voids'))->toHaveCount(0);
});

it('tells the Owner about a cash difference above the limit, short or over, and never at zero', function () {
    $this->actingAs($this->kasir);
    $close = function (int $delta) {
        $shift = ShiftService::open($this->kasir, 100000, (string) Str::uuid());
        $expected = ShiftService::expectedCash($shift);
        ShiftService::close($shift, $this->kasir, $expected + $delta, $delta ? 'Counted twice' : null);
    };

    $close(0);
    $close(-20000); // exactly the limit: not above it
    $close(5000);
    expect(($this->rows)(null, 'cash_difference'))->toHaveCount(0);

    $close(-30000);
    $close(45000);
    $rows = ($this->rows)($this->owner, 'cash_difference');
    expect($rows)->toHaveCount(2)
        ->and(($this->data)($rows->first())['detail'])->toContain('Short Rp 30.000')->and(($this->data)($rows->last())['detail'])->toContain('Over Rp 45.000')
        ->and(($this->data)($rows->first())['action']['url'])->toBe('/shifts');

    // 0 = always tell (every real difference).
    Setting::put('notify_cash_difference', 0);
    $close(1000);
    $close(0);
    expect(($this->rows)($this->owner, 'cash_difference'))->toHaveCount(3);

    // A plain cashier never hears about a colleague's cash difference (no acting permission, ruling K).
    $colleague = tap(User::factory()->create(['name' => 'Other Kasir']), fn ($u) => $u->assignRole('Kasir'));
    expect(($this->rows)($colleague, 'cash_difference'))->toHaveCount(0);
});

it('gives the acting permission of refunds and voids only to approvers, not to every cashier', function () {
    $plain = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $lead = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $lead->givePermissionTo('pos.approve_refund');
    expect(NotifyEvents::receives($plain, 'refund_done'))->toBeFalse()->and(NotifyEvents::receives($plain, 'many_voids'))->toBeFalse()->and(NotifyEvents::receives($plain, 'cash_difference'))->toBeFalse()
        ->and(NotifyEvents::receives($lead, 'refund_done'))->toBeTrue()->and(NotifyEvents::receives($lead, 'many_voids'))->toBeFalse();
});

// ---- stock ------------------------------------------------------------------------------------------------------------

it('tells about below-minimum once per crossing, even from stale copies, and again only after stock was back above the minimum', function () {
    $beef = stocked('Beef', 8);
    $beef->forceFill(['min_stock' => 5])->save();
    $a = Ingredient::find($beef->id);
    $b = Ingredient::find($beef->id); // two sales holding stale copies at the same moment
    $sell = fn (Ingredient $i, float $q) => DB::transaction(fn () => StockLedger::move($i, -$q, 'sale'));

    $sell($a, 1); // 7
    expect(($this->rows)(null, 'ingredient_below_minimum'))->toHaveCount(0);
    $sell($a, 3); // 4: crossed
    $sell($b, 1); // 3: the other copy still believes 7, the locked row says already low
    expect(($this->rows)($this->owner, 'ingredient_below_minimum'))->toHaveCount(1);
    $row = ($this->rows)($this->owner, 'ingredient_below_minimum')->first();
    expect(($this->data)($row))->toMatchArray(['title' => 'Beef is below minimum stock'])->and((bool) $row->needs_action)->toBeTrue();

    $sell($b, 1); // 2
    expect(($this->rows)($this->owner, 'ingredient_below_minimum'))->toHaveCount(1)->and(($this->rows)($this->dapur, 'ingredient_below_minimum'))->toHaveCount(1);

    DB::transaction(fn () => StockLedger::move($beef->fresh(), 10, 'adjustment')); // 11: back above, the item closes
    expect((bool) ($this->rows)($this->owner, 'ingredient_below_minimum')->first()->needs_action)->toBeFalse();
    $sell($b, 8); // 4: a second crossing
    expect(($this->rows)($this->owner, 'ingredient_below_minimum'))->toHaveCount(2);
});

it('tells about a sold-out menu item once per crossing and names the ingredient', function () {
    $cheese = stocked('Mozzarella', 3);
    $dough = stocked('Dough', 50);
    $pizza = dish('Margherita', [$cheese->id => 2, $dough->id => 1]);
    $other = dish('Salad', [$cheese->id => 1]);
    $sell = fn (Ingredient $i, float $q) => DB::transaction(fn () => StockLedger::move($i, -$q, 'sale'));

    $sell($cheese, 1); // 2: pizza still possible (needs 2)
    expect(($this->rows)(null, 'menu_sold_out'))->toHaveCount(0);
    $sell($cheese, 1); // 1: pizza out, salad still ok
    $titles = fn () => ($this->rows)($this->owner, 'menu_sold_out')->map(fn ($r) => ($this->data)($r)['title'])->sort()->values()->all();
    expect($titles())->toBe(['Margherita is sold out']);
    expect(($this->data)(($this->rows)($this->owner, 'menu_sold_out')->first())['detail'])->toBe('Mozzarella ran out');
    $sell($cheese, 1); // 0: salad out now; the pizza is not announced again
    expect($titles())->toBe(['Margherita is sold out', 'Salad is sold out']);

    // Stock back: both items close; running out again is a new crossing.
    DB::transaction(fn () => StockLedger::move($cheese->fresh(), 5, 'adjustment'));
    expect(($this->rows)($this->owner, 'menu_sold_out')->where('needs_action', true))->toHaveCount(0);
    $sell($cheese, 5);
    expect(($this->rows)($this->owner, 'menu_sold_out'))->toHaveCount(4);

    // An item that another empty ingredient already blocks is not announced for this one.
    $dough->forceFill(['stock_qty' => 0])->save();
    DB::table('notifications')->delete();
    DB::transaction(fn () => StockLedger::move($cheese->fresh(), 5, 'adjustment'));
    $sell($cheese->fresh(), 5);
    expect(($this->rows)(null, 'menu_sold_out')->map(fn ($r) => ($this->data)($r)['title'])->unique()->all())->toBe(['Salad is sold out']);
});

it('tells about an item switched off, and closes it when switched back on', function () {
    $item = dish('Soup', []);
    $this->actingAs($this->owner);
    $item->update(['is_available' => false]);
    $row = ($this->rows)($this->kasir, 'menu_sold_out')->first();
    expect(($this->data)($row))->toMatchArray(['title' => 'Soup is sold out', 'detail' => 'Switched off by Tony Owner']);

    $item->update(['name' => 'Soup of the day']); // another edit says nothing
    $item->update(['is_available' => true]);
    expect(($this->rows)(null, 'menu_sold_out'))->toHaveCount(3)->and(($this->rows)(null, 'menu_sold_out')->where('needs_action', true))->toHaveCount(0);
});

it('tells the approvers when a count is waiting, and closes it when it is posted, rejected or cancelled', function () {
    $beef = stocked('Beef', 10);
    $this->actingAs($this->dapur);
    $submit = function (string $title) use ($beef) {
        $o = OpnameService::start($this->dapur, $title, 'all', [$beef->id]);
        OpnameService::saveCount($o, $o->lines()->get()->mapWithKeys(fn ($l) => [$l->id => ['counted_qty' => 10, 'note' => null]])->all(), true);

        return $o->fresh();
    };

    $o = $submit('Weekly');
    $rows = ($this->rows)(null, 'opname_waiting');
    expect($rows->pluck('notifiable_id')->all())->toBe([$this->owner->id]) // the counter is not told about their own count
        ->and((bool) $rows->first()->needs_action)->toBeTrue()->and(($this->data)($rows->first())['action']['url'])->toBe("/stock-opname/{$o->id}");

    OpnameService::approve($o, $this->owner, []);
    expect((bool) ($this->rows)(null, 'opname_waiting')->first()->needs_action)->toBeFalse();

    // Rejected, counted again, submitted again 10 s later: a new item, the old one stays closed.
    DB::table('notifications')->delete();
    nAt('2026-12-14 10:00:00');
    $p = $submit('Monthly');
    OpnameService::reject($p);
    expect((bool) ($this->rows)(null, 'opname_waiting')->first()->needs_action)->toBeFalse();
    nAt('2026-12-14 10:00:10');
    OpnameService::saveCount($p, [], true);
    expect(($this->rows)(null, 'opname_waiting')->where('needs_action', true))->toHaveCount(1)->and(($this->rows)(null, 'opname_waiting'))->toHaveCount(2);
    OpnameService::cancel($p->fresh());
    expect(($this->rows)(null, 'opname_waiting')->where('needs_action', true))->toHaveCount(0);
});

function nReceipt(string $price, string $date = '2026-12-14'): GoodsReceipt
{
    test()->post('/goods-receipts')->assertRedirect();
    $gr = GoodsReceipt::latest('id')->firstOrFail();
    test()->post("/goods-receipts/{$gr->id}/post", ['supplier_id' => test()->supplier->id, 'received_on' => $date, 'supplier_note_no' => 'X', 'idempotency_key' => (string) Str::uuid(),
        'lines' => [['ingredient_id' => test()->beef->id, 'purchase_unit_id' => test()->kg->id, 'qty' => 1, 'price' => $price]]])->assertSessionHasNoErrors();

    return $gr->fresh();
}

it('tells the Owner when a purchase is dearer than the last posted one by more than the limit', function () {
    $this->supplier = Supplier::create(['name' => 'Pasar Induk', 'lead_time_days' => 1, 'payment_terms' => 'Net 7']);
    $this->beef = Ingredient::create(['name' => 'Ground beef', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
    $this->kg = $this->beef->purchaseUnits()->create(['name' => 'Kg', 'contains_qty' => 1000]);
    $this->actingAs($this->dapur);

    nReceipt('145000'); // the first purchase has nothing to compare with
    nReceipt('150000'); // +3.4%
    nReceipt('165000'); // +10.0%: not above 10
    expect(($this->rows)(null, 'purchase_price_up'))->toHaveCount(0);
    $gr = nReceipt('190000'); // +15.2%
    $rows = ($this->rows)(null, 'purchase_price_up');
    expect($rows->pluck('notifiable_id')->all())->toBe([$this->owner->id]); // the person who bought is skipped
    expect(($this->data)($rows->first()))->toMatchArray(['title' => 'Ground beef price went up 15%'])->and(($this->data)($rows->first())['detail'])->toContain('Rp 165 → Rp 190 per g')
        ->and(($this->data)($rows->first())['action']['url'])->toBe("/goods-receipts/{$gr->id}");

    nReceipt('170000'); // cheaper
    Setting::put('notify_price_increase', 1);
    nReceipt('172000'); // +1.2% > 1
    expect(($this->rows)(null, 'purchase_price_up'))->toHaveCount(2);
});

// ---- accounts ---------------------------------------------------------------------------------------------------------

it('tells about a locked account, and closes it when the PIN is reset or the account is unlocked', function () {
    $u = tap(User::factory()->create(['name' => 'Rafi Anwar', 'username' => 'rafi']), fn ($u) => $u->assignRole('Kasir'));
    $lock = function () {
        foreach (range(1, User::MAX_PIN_ATTEMPTS) as $_) {
            try {
                User::attemptPin('rafi', '000000', 'pin', 'Wrong PIN');
            } catch (ValidationException) {
            }
        }
    };

    $lock();
    $rows = ($this->rows)(null, 'account_locked');
    expect($rows->pluck('notifiable_id')->all())->toBe([$this->owner->id])->and((bool) $rows->first()->needs_action)->toBeTrue()
        ->and(($this->data)($rows->first())['action']['url'])->toBe("/users?edit={$u->id}")
        ->and($rows->first()->data)->not->toContain('rafi')->not->toContain('000000');

    $this->actingAs($this->owner)->post("/users/{$u->id}/reset-pin", ['pin' => '123456'])->assertRedirect();
    expect((bool) ($this->rows)(null, 'account_locked')->first()->needs_action)->toBeFalse();

    nAt('2026-12-14 11:00:00');
    $lock(); // locked again later: a new item
    expect(($this->rows)(null, 'account_locked')->where('needs_action', true))->toHaveCount(1);
    $this->artisan('maple:unlock', ['username' => 'rafi'])->assertSuccessful();
    expect(($this->rows)(null, 'account_locked')->where('needs_action', true))->toHaveCount(0)->and(($this->rows)(null, 'account_locked'))->toHaveCount(2);
});

// ---- time-based -------------------------------------------------------------------------------------------------------

it('tells Kasir and Dapur once when an order turns late, by the Kitchen Display definition, and never floods old orders', function () {
    nAt('2026-12-14 12:00:00');
    openShift($this->kasir);
    $burger = dish('Burger', [stocked('Bun', 50)->id => 1]);
    $this->actingAs($this->kasir);
    $o = nSell([$burger]); // pending since 12:00 (the clock starts when it reached the kitchen)
    $served = nSell([$burger]);
    $served->forceFill(['status' => 'served'])->save();
    $run = fn (string $t) => ScheduledNotices::run('order-late', nAt($t));

    $run('2026-12-14 12:11:59');
    expect(($this->rows)(null, 'order_late'))->toHaveCount(0); // limit is 12 minutes
    $run('2026-12-14 12:13:00');
    $run('2026-12-14 12:14:00'); // a second run: the same occurrence
    $rows = ($this->rows)(null, 'order_late');
    expect($rows->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->kasir->id, $this->dapur->id])->sort()->values()->all())
        ->and($rows)->toHaveCount(2)->and(($this->data)($rows->first())['title'])->toBe("Order late · {$o->number}")->and(($this->data)(($this->rows)($this->dapur, 'order_late')->first())['action']['url'])->toBe('/kitchen');
    expect(($this->data)($rows->first())['detail'])->toContain('T1 · 13 min');

    // The scheduler was down for a day: an order forgotten since yesterday is not announced now.
    DB::table('notifications')->delete();
    $run('2026-12-15 12:30:00');
    expect(($this->rows)(null, 'order_late'))->toHaveCount(0);
});

it('respects the matrix for scheduled notices', function () {
    nAt('2026-12-14 12:00:00');
    openShift($this->kasir);
    dish('Burger', [stocked('Bun', 50)->id => 1]);
    $this->actingAs($this->kasir);
    nSell([MenuItem::first()]);
    Setting::put('notify_matrix', [...NotifyEvents::matrix(), 'order_late' => ['Dapur']]);
    ScheduledNotices::run('order-late', nAt('2026-12-14 12:20:00'));
    expect(($this->rows)(null, 'order_late')->pluck('notifiable_id')->all())->toBe([$this->dapur->id]);
});

it('tells when a scheduled person clocks in late, or is still missing after the threshold, once per person and day', function () {
    $rafi = nWork(tap(User::factory()->create(['name' => 'Rafi Anwar']), fn ($u) => $u->assignRole('Kasir')), '08:00', '16:00');
    $nadia = nWork(tap(User::factory()->create(['name' => 'Nadia Putri']), fn ($u) => $u->assignRole('Kasir')), '08:00', '16:00');
    $dewi = nWork(tap(User::factory()->create(['name' => 'Dewi On Leave']), fn ($u) => $u->assignRole('Kasir')), '08:00', '16:00', [1]); // Monday off
    $sari = tap(User::factory()->create(['name' => 'Sari No Schedule']), fn ($u) => $u->assignRole('Kasir'));
    $run = fn (string $t) => ScheduledNotices::run('staff', nAt($t));

    nAt('2026-12-14 08:05:00');
    AttendanceService::clockIn($rafi); // on time: within 5 minutes
    $run('2026-12-14 08:04:30'); // nobody is past the threshold yet
    expect(($this->rows)(null, 'staff_late_absent'))->toHaveCount(0);

    nAt('2026-12-14 08:12:00');
    AttendanceService::clockIn($nadia); // 12 minutes late
    $rows = ($this->rows)($this->owner, 'staff_late_absent');
    expect($rows)->toHaveCount(1)->and(($this->data)($rows->first())['title'])->toBe('Nadia Putri is late')->and(($this->data)($rows->first())['detail'])->toBe('Clocked in 12 min after the 08:00 start')
        ->and(($this->data)($rows->first())['action']['url'])->toBe("/reports/attendance?month=2026-12&week=2&open={$nadia->id}");
    $run('2026-12-14 08:30:00');
    expect(($this->rows)($this->owner, 'staff_late_absent'))->toHaveCount(1); // Nadia is in (and was told once); Dewi is off; Sari has no schedule; Rafi was on time

    // Someone who has not arrived: told once from the schedule check, however often it runs; "absent" follows once the day is over.
    $late = nWork(tap(User::factory()->create(['name' => 'Joko Missing']), fn ($u) => $u->assignRole('Kasir')), '09:00', '17:00');
    $run('2026-12-14 09:04:00');
    expect(($this->rows)($this->owner, 'staff_late_absent'))->toHaveCount(1);
    $run('2026-12-14 09:10:00');
    $run('2026-12-14 09:20:00');
    expect(($this->rows)($this->owner, 'staff_late_absent')->map(fn ($r) => ($this->data)($r)['title'])->all())->toBe(['Nadia Putri is late', 'Joko Missing is late']);
    $run('2026-12-15 04:10:00'); // business day over: Joko never came, so "absent" follows "not in yet" (ruling L); the others were never scheduled to miss
    expect(($this->rows)($this->owner, 'staff_late_absent')->map(fn ($r) => ($this->data)($r)['title'])->all())->toBe(['Nadia Putri is late', 'Joko Missing is late', 'Joko Missing was absent']);
    $run('2026-12-15 04:20:00');
    expect(($this->rows)($this->owner, 'staff_late_absent'))->toHaveCount(3); // and only once

    // A person never told before who never came: "absent", once, after the business day ended (the scheduler saw nothing in between).
    nWork(tap(User::factory()->create(['name' => 'Gina Ghost']), fn ($u) => $u->assignRole('Kasir')), '20:00', '23:00');
    $run('2026-12-15 04:05:00');
    $run('2026-12-15 04:10:00');
    expect(($this->rows)($this->owner, 'staff_late_absent')->map(fn ($r) => ($this->data)($r)['title'])->sort()->values()->all())->toBe(['Gina Ghost was absent', 'Joko Missing is late', 'Joko Missing was absent', 'Nadia Putri is late']);
});

it('says "late" only for the first clock-in of a business day, not after a break, nor when the cash shift opens after clocking out', function () {
    $rafi = nWork(tap(User::factory()->create(['name' => 'Rafi Anwar']), fn ($u) => $u->assignRole('Kasir')), '08:00', '16:00');
    $titles = fn () => ($this->rows)($this->owner, 'staff_late_absent')->map(fn ($r) => ($this->data)($r)['title'])->all();

    nAt('2026-12-14 08:00:00');
    AttendanceService::clockIn($rafi); // first of the day, on time
    nAt('2026-12-14 12:00:00');
    AttendanceService::clockOut($rafi);
    nAt('2026-12-14 13:00:00');
    AttendanceService::clockIn($rafi); // back from the break: 5 hours after the start, but not news
    nAt('2026-12-14 14:00:00');
    AttendanceService::clockOut($rafi);
    nAt('2026-12-14 15:00:00');
    ShiftService::open($rafi, 100000, (string) Str::uuid()); // opening the till clocks in again: still the same day
    expect($titles())->toBe([]);

    // The first record of another day, late, is still told.
    nAt('2026-12-15 08:20:00');
    AttendanceService::clockIn($rafi);
    expect($titles())->toBe(['Rafi Anwar is late']);
});

it('never calls someone on leave or off absent, and says nothing before their shift is due', function () {
    $leave = nWork(tap(User::factory()->create(['name' => 'Lia Leave']), fn ($u) => $u->assignRole('Kasir')), '20:00', '23:00');
    AttendanceService::changeDay($leave, CarbonImmutable::parse('2026-12-14', 'Asia/Jakarta'), 'leave', reason: 'Sick');
    nWork(tap(User::factory()->create(['name' => 'Omar Off']), fn ($u) => $u->assignRole('Kasir')), '20:00', '23:00', [1]);
    nWork(tap(User::factory()->create(['name' => 'Gina Ghost']), fn ($u) => $u->assignRole('Kasir')), '20:00', '23:00');

    ScheduledNotices::run('staff', nAt('2026-12-14 19:00:00'));
    expect(($this->rows)(null, 'staff_late_absent'))->toHaveCount(0);
    ScheduledNotices::run('staff', nAt('2026-12-15 04:05:00'));
    expect(($this->rows)($this->owner, 'staff_late_absent')->map(fn ($r) => ($this->data)($r)['title'])->all())->toBe(['Gina Ghost was absent']);
});

// ---- suppliers --------------------------------------------------------------------------------------------------------

function nPayable(Supplier $s, string $number, string $dueOn, int $total = 250000): GoodsReceipt
{
    return GoodsReceipt::forceCreate(['number' => $number, 'supplier_id' => $s->id, 'received_on' => '2026-12-01', 'status' => 'posted', 'total' => $total, 'discount' => 0, 'due_on' => $dueOn, 'user_id' => test()->dapur->id]);
}

it('tells about a delivery day from opening time on, once, only for active suppliers whose day it is', function () {
    $mon = Supplier::create(['name' => 'Pasar Induk', 'delivery_days' => ['mon', 'thu']]);
    Supplier::create(['name' => 'Tuesday Dairy', 'delivery_days' => ['tue']]);
    Supplier::create(['name' => 'Retired Co', 'delivery_days' => ['mon'], 'is_active' => false]);
    Supplier::create(['name' => 'No Days']);
    $run = fn (string $t) => ScheduledNotices::run('suppliers', nAt($t));

    $run('2026-12-14 09:59:00'); // the doors open at 10:00
    expect(($this->rows)(null, 'delivery_today'))->toHaveCount(0);
    $run('2026-12-14 10:00:00');
    $run('2026-12-14 15:00:00');
    $rows = ($this->rows)($this->dapur, 'delivery_today');
    expect($rows)->toHaveCount(1)->and(($this->data)($rows->first())['title'])->toBe('Delivery expected today · Pasar Induk')->and(($this->data)($rows->first())['action']['url'])->toBe('/goods-receipts')
        ->and(($this->rows)($this->owner, 'delivery_today'))->toHaveCount(1)->and(($this->rows)($this->kasir, 'delivery_today'))->toHaveCount(0);
    $run('2026-12-17 11:00:00'); // Thursday: the next occurrence
    expect(($this->rows)($this->dapur, 'delivery_today'))->toHaveCount(2);

    Setting::put('open_days', [1, 2, 3, 4, 5]); // closed on Saturday: no delivery notice for a day nobody is there
    $mon->update(['delivery_days' => ['sat']]);
    $run('2026-12-19 12:00:00');
    expect(($this->rows)($this->dapur, 'delivery_today'))->toHaveCount(2);
});

it('tells about supplier payments from 3 days before the due date, once, and closes it when paid', function () {
    $s = Supplier::create(['name' => 'Pasar Induk']);
    $soon = nPayable($s, 'GR-0001', '2026-12-17');
    nPayable($s, 'GR-0002', '2026-12-18'); // 4 days away
    nPayable($s, 'GR-0003', '2026-12-09'); // 5 days overdue: too old to announce now
    $paid = nPayable($s, 'GR-0004', '2026-12-15');
    $paid->forceFill(['paid_at' => now()])->save();
    $run = fn (string $t) => ScheduledNotices::run('suppliers', nAt($t));

    $run('2026-12-14 08:00:00');
    $run('2026-12-14 08:05:00');
    $rows = ($this->rows)($this->owner, 'supplier_payment_due');
    expect($rows)->toHaveCount(1)->and(($this->data)($rows->first())['title'])->toBe('Payment due in 3 days · Pasar Induk')
        ->and(($this->data)($rows->first())['detail'])->toBe('GR-0001 · Rp 250.000 · due 17 Dec')->and((bool) $rows->first()->needs_action)->toBeTrue()
        ->and(($this->data)($rows->first())['action']['url'])->toBe('/suppliers')->and(($this->rows)($this->kasir, 'supplier_payment_due'))->toHaveCount(0);
    $run('2026-12-15 08:00:00'); // the 4-day one comes into range, GR-0001 is not repeated
    expect(($this->rows)($this->owner, 'supplier_payment_due'))->toHaveCount(2);

    $this->actingAs($this->owner)->post("/supplier-payables/{$soon->id}/paid")->assertRedirect();
    expect(($this->rows)($this->owner, 'supplier_payment_due')->where('needs_action', true))->toHaveCount(1);
});

// ---- daily summary ----------------------------------------------------------------------------------------------------

function nPaidSale(string $at, int $portions): void
{
    nAt($at);
    openShift(test()->kasir);
    $burger = MenuItem::firstWhere('name', 'Burger') ?? dish('Burger', [stocked('Bun', 500)->id => 1]);
    $o = nSell(array_fill(0, $portions, $burger), test()->kasir, 'takeaway');
    PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 1000000, (string) Str::uuid(), test()->kasir);
    closeShift();
}

it('sends the daily summary at closing time with orders, net sales and the change against the day before, once', function () {
    $this->actingAs($this->kasir);
    nPaidSale('2026-12-13 12:00:00', 1);
    nPaidSale('2026-12-14 12:00:00', 2);
    $run = fn (string $t) => ScheduledNotices::run('summary', nAt($t));

    $run('2026-12-14 22:59:00'); // Sunday's day just closed; Monday's has not
    expect(($this->rows)(null, 'daily_summary')->pluck('subject')->all())->not->toContain('daily:2026-12-14');
    $run('2026-12-14 23:00:00');
    $run('2026-12-14 23:30:00');
    $rows = ($this->rows)(null, 'daily_summary');
    $rows = $rows->where('subject', 'daily:2026-12-14');
    expect($rows->pluck('notifiable_id')->all())->toBe([$this->owner->id]);
    $d = ($this->data)($rows->first());
    expect($d['title'])->toBe('Daily sales summary · Mon 14 Dec')->and($d['detail'])->toBe('1 orders · Net Rp 77.000 · +100.0% vs the day before')
        ->and($d['action']['url'])->toBe('/reports/sales?range=custom&from=2026-12-14&to=2026-12-14');
    expect($this->actingAs($this->owner)->get('/reports/sales?range=custom&from=2026-12-14&to=2026-12-14')->viewData('page')['props']['kpis']['net']['value'])->toBe(77000); // the Sales Report says the same
});

it('does not work out the day\'s sales again once the summary was sent', function () {
    $this->actingAs($this->kasir);
    nPaidSale('2026-12-14 12:00:00', 1);
    ScheduledNotices::run('summary', nAt('2026-12-14 23:00:00'));
    DB::flushQueryLog();
    DB::enableQueryLog();

    ScheduledNotices::run('summary', nAt('2026-12-14 23:05:00'));

    expect(collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(payments|orders|bills|order_lines)"/', $q['query']))->count())->toBe(0);
});

it('does not flood old summaries after the scheduler was down, and skips closed days without sales', function () {
    $this->actingAs($this->kasir);
    nPaidSale('2026-12-14 12:00:00', 1);
    ScheduledNotices::run('summary', nAt('2026-12-16 10:00:00')); // two days later: Monday's summary is too old; yesterday (Tuesday, open, no sales) is current
    expect(($this->rows)(null, 'daily_summary')->pluck('subject')->all())->toBe(['daily:2026-12-15']);

    DB::table('notifications')->delete();
    Setting::put('open_days', [1, 2, 3, 4, 5]);
    ScheduledNotices::run('summary', nAt('2026-12-20 23:30:00')); // Sunday, closed, nothing sold
    ScheduledNotices::run('summary', nAt('2026-12-20 04:30:00')); // Saturday's: closed, nothing sold
    expect(($this->rows)(null, 'daily_summary'))->toHaveCount(0);
});

it('sends the summary when the business day ends for round-the-clock outlets', function () {
    $this->actingAs($this->kasir);
    alwaysOpen();
    nPaidSale('2026-12-14 12:00:00', 1);
    ScheduledNotices::run('summary', nAt('2026-12-15 03:59:00'));
    expect(($this->rows)(null, 'daily_summary')->pluck('subject')->all())->not->toContain('daily:2026-12-14');
    ScheduledNotices::run('summary', nAt('2026-12-15 04:01:00'));
    expect(($this->rows)($this->owner, 'daily_summary')->pluck('subject')->all())->toContain('daily:2026-12-14');

    // Hours past midnight (10:00-02:00): the day closes at 02:00, still inside its business day.
    DB::table('notifications')->delete();
    Setting::put('opens', '10:00');
    Setting::put('closes', '02:00');
    $day = CarbonImmutable::parse('2026-12-14', 'Asia/Jakarta');
    expect(ScheduledNotices::closeAt($day)->toDateTimeString())->toBe('2026-12-15 02:00:00');
    Setting::put('closes', '05:00'); // past the business day's own end: the day ends first
    expect(ScheduledNotices::closeAt($day)->toDateTimeString())->toBe('2026-12-15 04:00:00');
    Setting::put('closes', '23:00');
    expect(ScheduledNotices::closeAt($day)->toDateTimeString())->toBe('2026-12-14 23:00:00');
});

// ---- safety and cost --------------------------------------------------------------------------------------------------

it('never breaks the action when delivering or building a notice fails, and keeps the surrounding transaction usable', function () {
    // Delivery fails everywhere: a cash close still goes through.
    Event::listen(NotificationPushed::class, fn () => throw new RuntimeException('socket down'));
    $this->actingAs($this->kasir);
    $shift = ShiftService::open($this->kasir, 100000, (string) Str::uuid());
    $closed = ShiftService::close($shift, $this->kasir, 10000, 'Short');
    expect($closed->closed_at)->not->toBeNull();

    // Building fails with a SQL error inside the business transaction (Postgres would abort it): the stock movement still commits.
    $cheese = stocked('Cheese', 3);
    dish('Cheesy', [$cheese->id => 2]);
    DB::statement('alter table menu_categories rename to menu_categories_gone');
    $moved = DB::transaction(function () use ($cheese) {
        $m = StockLedger::move($cheese, -2, 'sale');
        DB::table('settings')->insert(['key' => 'probe', 'value' => '1']); // would fail in an aborted transaction

        return $m;
    });
    DB::statement('alter table menu_categories_gone rename to menu_categories');
    expect($moved->exists)->toBeTrue()->and($cheese->fresh()->stock_qty)->toBe(1.0)->and(DB::table('settings')->where('key', 'probe')->exists())->toBeTrue();
});

it('keeps a sale, payment or stock transaction alive when a notice hits a real SQL error', function () {
    // A failing query inside safely() is rolled back to its savepoint; the surrounding transaction goes on (Postgres would otherwise refuse every later statement).
    $r = DB::transaction(function () {
        Notify::safely(fn () => DB::select('select * from no_such_table'));
        DB::table('settings')->insert(['key' => 'probe', 'value' => '1']);

        return DB::table('settings')->where('key', 'probe')->exists();
    });
    expect($r)->toBeTrue();
    // announce() and every event builder now run through the same safely(); the stock case with a broken table is in the test above.
});

it('adds only a small, bounded number of queries to a busy sale', function () {
    openShift($this->kasir);
    $this->actingAs($this->kasir);
    $dishes = collect(range(1, 8))->map(fn ($n) => dish("Dish $n", [stocked("Item $n", 100)->id => 1, stocked("Side $n", 100)->id => 1]));
    $watch = fn () => collect(DB::getQueryLog())->pluck('query');

    DB::enableQueryLog();
    nSell($dishes->all()); // 8 lines, 16 stock movements, nothing crosses a line
    $queries = $watch();
    $crossing = $queries->filter(fn ($q) => str_contains($q, 'from "recipe_lines" as "r" inner join "menu_items"'))->count();
    expect($crossing)->toBe(16)                                                    // one small check per stock movement, never more
        ->and($queries->filter(fn ($q) => str_contains($q, '"notifications"'))->count())->toBeLessThanOrEqual(4); // the kitchen's "new order" sound and the bill notice (Owner + other Kasir)

    // Now every movement crosses its minimum and sells an item out: notices cost a fixed number of queries each, not a growing amount.
    foreach (Ingredient::all() as $i) {
        $i->forceFill(['min_stock' => 1, 'stock_qty' => 1])->save();
    }
    DB::flushQueryLog();
    nSell($dishes->all());
    $busy = $watch();
    $events = ($this->rows)($this->owner)->count(); // 16 below-minimum + 8 sold out + the bill notices of the two sales on one table (opened, items added), for the Owner alone
    expect($events)->toBe(26)->and($busy->count() - $queries->count())->toBeLessThan(24 * 12); // measured: about 9 per notice (recipients, links, insert)
    DB::disableQueryLog();
});

it('schedules every job in Jakarta time and refuses an unknown one', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'notifications:run'));
    expect($events->map(fn ($e) => trim(Str::after($e->command, 'notifications:run')).' '.$e->expression)->sort()->values()->all())
        ->toBe(['order-late * * * * *', 'staff */5 * * * *', 'summary */5 * * * *', 'suppliers */5 * * * *'])
        ->and($events->pluck('timezone')->unique()->all())->toBe(['Asia/Jakarta']);
    $this->artisan('notifications:run', ['job' => 'nope'])->assertFailed();
    $this->artisan('notifications:run', ['job' => 'order-late'])->assertSuccessful();
});

it('lets the lock of a killed scheduled job expire within minutes, not a day', function () {
    $jobs = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'notifications:run'));

    expect($jobs)->toHaveCount(4)->and($jobs->every(fn ($e) => $e->withoutOverlapping && $e->expiresAt <= 10))->toBeTrue();
});

it('lets the ticks decide the stock and supplier notices, though every Dapur may receive stock', function () {
    foreach (['purchase_price_up', 'supplier_payment_due'] as $e) {
        Notify::event($e, ['title' => $e], 'k');
        expect(($this->rows)($this->dapur, $e))->toHaveCount(0)->and(($this->rows)($this->owner, $e))->toHaveCount(1);
    }

    // Unticking Dapur really stops its notices.
    Setting::put('notify_matrix', [...NotifyEvents::matrix(), 'delivery_today' => [], 'ingredient_below_minimum' => []]);
    foreach (['delivery_today', 'ingredient_below_minimum'] as $e) {
        Notify::event($e, ['title' => $e], 'k');
        expect(($this->rows)($this->dapur, $e))->toHaveCount(0)->and(($this->rows)($this->owner, $e))->toHaveCount(1); // the Owner always hears Bell events
    }
});
