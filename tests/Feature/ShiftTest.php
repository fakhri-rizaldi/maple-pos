<?php

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Shift;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $role = fn (string $r) => tap(User::factory()->create(['pin' => '123456']), fn ($u) => $u->assignRole($r));
    $this->kasir = $role('Kasir');
    $this->dapur = $role('Dapur');
});

/** A payment row as Task 15 will write it; only the columns the shift and dashboard read matter here. */
function payment(Shift $shift, int $total, string $method = 'Cash', array $extra = []): void
{
    $bill = Bill::create(['number' => 'B'.Str::random(8), 'type' => 'takeaway', 'guest_name' => 'Test', 'business_date' => today(), 'opened_at' => now()]);
    DB::table('payments')->insert([
        'bill_id' => $bill->id, 'shift_id' => $shift->id, 'user_id' => test()->kasir->id,
        'payment_method_id' => DB::table('payment_methods')->where('name', $method)->value('id'),
        'idempotency_key' => (string) Str::uuid(), 'subtotal' => $total, 'total' => $total, 'received' => $total,
        'created_at' => now(), ...$extra,
    ]);
}

it('seeds payment methods with only Cash active', function () {
    expect(DB::table('payment_methods')->orderBy('id')->get(['name', 'is_cash', 'is_active'])->map(fn ($m) => [$m->name, $m->is_cash, $m->is_active])->all())
        ->toBe([['Cash', true, true], ['QRIS', false, false], ['Debit', false, false]]);
});

it('opens one shift at a time', function () {
    $this->actingAs($this->kasir)->post('/shifts', ['opening_cash' => 500000, 'idempotency_key' => (string) Str::uuid()])->assertRedirect();
    expect(ShiftService::current()->opening_cash)->toBe(500000)
        ->and(AuditLog::where('action', 'shift.opened')->count())->toBe(1);

    $this->actingAs($this->kasir)->post('/shifts', ['opening_cash' => 100000, 'idempotency_key' => (string) Str::uuid()])
        ->assertSessionHasErrors(['shift' => 'A shift is already open']);
    expect(Shift::count())->toBe(1);
});

it('returns the same shift for the same idempotency key', function () {
    $key = (string) Str::uuid();
    $a = ShiftService::open($this->kasir, 500000, $key);
    $b = ShiftService::open($this->kasir, 500000, $key);

    expect($b->id)->toBe($a->id)->and(Shift::count())->toBe(1)->and(AuditLog::where('action', 'shift.opened')->count())->toBe(1);
});

it('rejects a negative or absurd opening cash and a bad key', function () {
    foreach ([['opening_cash' => -1], ['opening_cash' => 2_000_000_001], ['opening_cash' => 'abc'], ['opening_cash' => 1000, 'idempotency_key' => 'nope']] as $bad) {
        $this->actingAs($this->kasir)->post('/shifts', ['idempotency_key' => (string) Str::uuid(), ...$bad])->assertSessionHasErrors();
    }
    expect(Shift::count())->toBe(0);
});

it('computes expected cash from opening, cash payments and refunds', function () {
    $shift = ShiftService::open($this->kasir, 500000, (string) Str::uuid());
    payment($shift, 102800);
    payment($shift, 60000, extra: ['refunded_at' => now(), 'refunded_by' => $this->kasir->id, 'refund_shift_id' => $shift->id]);
    payment($shift, 999000, 'QRIS'); // non-cash methods never touch the drawer

    // 500.000 + (102.800 + 60.000) − 60.000
    expect(ShiftService::expectedCash($shift))->toBe(602800);
});

it('counts a refund against the shift it was paid out in', function () {
    $first = ShiftService::open($this->kasir, 100000, (string) Str::uuid());
    payment($first, 50000);
    $this->travel(1)->hours();
    ShiftService::close($first, $this->kasir, 150000, null);
    $second = ShiftService::open($this->kasir, 200000, (string) Str::uuid());
    $this->travel(1)->hours();
    DB::table('payments')->where('shift_id', $first->id)->update(['refunded_at' => now(), 'refunded_by' => $this->kasir->id, 'refund_shift_id' => $second->id]);

    expect(ShiftService::expectedCash($first->fresh()))->toBe(150000)->and(ShiftService::expectedCash($second))->toBe(150000);
});

it('requires a note when the count does not balance', function () {
    $shift = ShiftService::open($this->kasir, 500000, (string) Str::uuid());
    payment($shift, 100000);

    $this->actingAs($this->kasir)->post("/shifts/{$shift->id}/close", ['counted_cash' => 590000])->assertSessionHasErrors('close_note');
    expect($shift->fresh()->closed_at)->toBeNull();

    $this->actingAs($this->kasir)->post("/shifts/{$shift->id}/close", ['counted_cash' => 590000, 'close_note' => 'Change given twice'])->assertSessionDoesntHaveErrors();
    $shift->refresh();
    expect($shift->closed_at)->not->toBeNull()
        ->and([$shift->expected_cash, $shift->counted_cash, $shift->difference, $shift->closed_by])->toBe([600000, 590000, -10000, $this->kasir->id])
        ->and(AuditLog::where('action', 'shift.closed')->count())->toBe(1)
        ->and(ShiftService::current())->toBeNull();
});

it('closes a balanced shift without a note, once', function () {
    $shift = ShiftService::open($this->kasir, 500000, (string) Str::uuid());
    ShiftService::close($shift, $this->kasir, 500000, null);

    expect($shift->fresh()->difference)->toBe(0);
    expect(fn () => ShiftService::close($shift, $this->kasir, 500000, null))->toThrow(ValidationException::class);
    expect(AuditLog::where('action', 'shift.closed')->count())->toBe(1);
});

it('requires pos.shift', function () {
    $this->actingAs($this->dapur)->post('/shifts', ['opening_cash' => 1000, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
    $shift = ShiftService::open($this->kasir, 1000, (string) Str::uuid());
    $this->actingAs($this->dapur)->post("/shifts/{$shift->id}/close", ['counted_cash' => 1000])->assertForbidden();
});

it('shows today\'s orders, sales and kitchen counts on the dashboard by business day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Jakarta'));
    $burger = dish('Burger', [stocked('Bun', 50)->id => 1]);
    $lines = [['menu_item_id' => $burger->id, 'qty' => 1, 'choice_ids' => []]];
    $place = fn () => OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstOrCreate(['name' => 'T1'], ['area' => 'Hall', 'seats' => 2])->id, 'guest_name' => 'A', 'lines' => $lines], $this->kasir, (string) Str::uuid());

    // 02:00 belongs to the previous business day (day starts 04:00).
    $this->travelTo(CarbonImmutable::parse('2026-12-12 02:00', 'Asia/Jakarta'));
    openShift($this->kasir);
    $old = $place();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Jakarta'));
    $place();
    $cooking = $place();
    OrderService::advance($cooking, 'cooking', $this->dapur);

    $shift = ShiftService::current();
    payment($shift, 162800, extra: ['created_at' => now()]);
    payment($shift, 40000, extra: ['created_at' => CarbonImmutable::parse('2026-12-12 03:00', 'Asia/Jakarta')]); // yesterday's trading day
    payment($shift, 25000, extra: ['refunded_at' => now(), 'refund_shift_id' => $shift->id]); // refunded: not revenue

    $this->kasir->givePermissionTo('reports.sales');
    $this->actingAs($this->kasir)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p
        ->component('dashboard')
        ->where('stats.orders.value', 2)
        ->where('stats.revenue.value', 162800)
        ->where('kitchen', ['pending' => 2, 'cooking' => 1, 'ready' => 0])
        ->where('sales_by_hour', [['hour' => 10, 'total' => 162800]])
        ->where('shift.opened_by', $this->kasir->name)
        ->where('shift.expected_cash', 202800));
    expect($old->created_at->lt(CarbonImmutable::parse('2026-12-12 04:00', 'Asia/Jakarta')))->toBeTrue();
});

it('hides the shift from users without pos.shift', function () {
    ShiftService::open($this->kasir, 1000, (string) Str::uuid());
    $this->actingAs($this->dapur)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('shift', null));
});

it('opens the till even when clocking in fails, reports the error, and does not call it "already open"', function () {
    \Illuminate\Support\Facades\Exceptions::fake();
    \App\Models\Attendance::creating(fn () => throw new RuntimeException('clock-in broke'));

    $shift = ShiftService::open($this->kasir, 100000, (string) Str::uuid());

    expect($shift->exists)->toBeTrue()->and(Shift::whereNull('closed_at')->count())->toBe(1)->and(\App\Models\Attendance::count())->toBe(0);
    \Illuminate\Support\Facades\Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'clock-in broke');
    expect(fn () => ShiftService::open($this->dapur, 0, (string) Str::uuid()))->toThrow(ValidationException::class, 'A shift is already open');
});

it('closes a shift whose opening cash plus sales is past the int4 range', function () {
    $shift = ShiftService::open($this->kasir, ShiftService::MAX_CASH, (string) Str::uuid());
    payment($shift, 500_000_000);
    $shift = ShiftService::close($shift, $this->kasir, 0, 'Test');

    expect($shift->fresh()->expected_cash)->toBe(2_500_000_000)->and($shift->fresh()->difference)->toBe(-2_500_000_000);
});
