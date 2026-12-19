<?php

use App\Models\Bill;
use App\Models\User;
use App\Services\ShiftService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta'); // Thursday
    $this->seed(PermissionSeeder::class);
    $this->nadia = tap(User::factory()->create(['name' => 'Nadia']), fn ($u) => $u->assignRole('Kasir'));
    $this->rafi = tap(User::factory()->create(['name' => 'Rafi']), fn ($u) => $u->assignRole('Kasir'));
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
});

/** A payment of $total in shift $shift with the method named $method (created when missing). */
function shiftPayment($shift, int $total, string $method = 'Cash'): void
{
    $id = DB::table('payment_methods')->where('name', $method)->value('id')
        ?? DB::table('payment_methods')->insertGetId(['name' => $method, 'is_cash' => false, 'is_active' => true]);
    $bill = Bill::forceCreate(['number' => 'FB-'.Str::random(6), 'type' => 'takeaway', 'guest_name' => 'G', 'status' => 'paid', 'business_date' => '2026-12-10', 'opened_at' => now()]);
    DB::table('payments')->insert(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => $id, 'user_id' => $shift->opened_by, 'idempotency_key' => (string) Str::uuid(),
        'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => now()]);
}

function shiftLogs(User $as, array $query = [])
{
    return test()->actingAs($as)->get('/shifts?'.http_build_query($query));
}

it('lists closed and open shifts with sales per method, expected, counted and difference', function () {
    $closed = ShiftService::open($this->nadia, 500_000, (string) Str::uuid());
    shiftPayment($closed, 300_000);
    shiftPayment($closed, 120_000, 'QRIS');
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    ShiftService::close($closed, $this->nadia, 790_000, 'Change given twice');
    Carbon::setTestNow('2026-12-10 13:00:00 Asia/Jakarta');
    $open = ShiftService::open($this->rafi, 200_000, (string) Str::uuid());
    shiftPayment($open, 50_000);

    Carbon::setTestNow('2026-12-10 14:35:00 Asia/Jakarta');
    shiftLogs($this->owner)->assertOk()->assertInertia(fn (Assert $p) => $p->component('shifts/index')
        ->where('filters', ['date' => 'week'])
        ->where('shifts.total', 2)
        ->where('shifts.data.0.cashier', 'Rafi')
        ->where('shifts.data.0.open', true)
        ->where('shifts.data.0.date', 'Today')
        ->where('shifts.data.0.time', '13:00 – now')
        ->where('shifts.data.0.duration', '1h 35m')
        ->where('shifts.data.0.methods', ['Cash' => 50_000])
        ->where('shifts.data.0.expected_cash', ShiftService::expectedCash($open)) // running figure: 200.000 + 50.000
        ->where('shifts.data.0.expected_cash', 250_000)
        ->where('shifts.data.0.counted_cash', null)
        ->where('shifts.data.0.difference', null)
        ->where('shifts.data.1.cashier', 'Nadia')
        ->where('shifts.data.1.closed_by', 'Nadia')
        ->where('shifts.data.1.time', '08:00 – 12:00')
        ->where('shifts.data.1.opening_cash', 500_000)
        ->where('shifts.data.1.methods', ['Cash' => 300_000, 'QRIS' => 120_000])
        ->where('shifts.data.1.sales', 420_000)
        ->where('shifts.data.1.expected_cash', 800_000)
        ->where('shifts.data.1.counted_cash', 790_000)
        ->where('shifts.data.1.difference', -10_000)
        ->where('shifts.data.1.close_note', 'Change given twice')
        ->where('summary', ['on_shift' => ['name' => 'Rafi', 'since' => '13:00', 'duration' => '1h 35m'], 'shifts' => 2, 'cashiers' => 2, 'difference' => -10_000, 'short' => 1, 'over' => 0, 'sales' => 470_000]));
});

it('filters by the date presets on the business day', function () {
    $open = fn (User $u) => ShiftService::open($u, 0, (string) Str::uuid());
    Carbon::setTestNow('2026-12-06 20:00:00 Asia/Jakarta'); // Sunday: last week, this month
    $sunday = $open($this->nadia);
    ShiftService::close($sunday, $this->nadia, 0, null);
    Carbon::setTestNow('2026-12-09 20:00:00 Asia/Jakarta');
    $yesterday = $open($this->nadia);
    ShiftService::close($yesterday, $this->nadia, 0, null);
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta');
    $today = $open($this->rafi);

    $ids = fn (string $date) => collect(shiftLogs($this->owner, ['date' => $date])->assertOk()->viewData('page')['props']['shifts']['data'])->pluck('id')->all();
    expect($ids('today'))->toBe([$today->id])
        ->and($ids('yesterday'))->toBe([$yesterday->id])
        ->and($ids('week'))->toBe([$today->id, $yesterday->id])
        ->and($ids('month'))->toBe([$today->id, $yesterday->id, $sunday->id]);
    // 02:00 on the 11th is still the 10th's trading day.
    Carbon::setTestNow('2026-12-11 02:00:00 Asia/Jakarta');
    expect($ids('today'))->toBe([$today->id]);
    shiftLogs($this->owner, ['date' => 'forever'])->assertSessionHasErrors('date');
});

it('lets the Owner see every shift and others only their own', function () {
    $a = ShiftService::open($this->nadia, 0, (string) Str::uuid());
    ShiftService::close($a, $this->nadia, 0, null);
    $b = ShiftService::open($this->rafi, 0, (string) Str::uuid());
    $ids = fn (User $u) => collect(shiftLogs($u)->assertOk()->viewData('page')['props']['shifts']['data'])->pluck('id')->sort()->values()->all();

    expect($ids($this->owner))->toBe([$a->id, $b->id])
        ->and($ids($this->nadia))->toBe([$a->id])
        ->and($ids($this->rafi))->toBe([$b->id]);
    // The cards follow the same scope.
    shiftLogs($this->nadia)->assertInertia(fn (Assert $p) => $p->where('summary.shifts', 1)->where('summary.on_shift', null));
});

it('forbids users without pos.shift and lists the nav item only for those who hold it', function () {
    $dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));

    shiftLogs($dapur)->assertForbidden();
    auth()->logout();
    $this->get('/shifts')->assertRedirect();
});

it('pages 8 at a time and stays within a fixed number of queries', function () {
    $make = function (int $n) {
        foreach (range(1, $n) as $i) {
            Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00 Asia/Jakarta')->addMinutes($i * 20));
            $s = ShiftService::open($this->nadia, 0, (string) Str::uuid());
            shiftPayment($s, 1000);
            ShiftService::close($s, $this->nadia, 1000, null);
        }
    };
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        shiftLogs($this->owner)->assertOk();

        return count(DB::getQueryLog());
    };
    $make(2);
    $count(); // warms the permission and settings caches
    $few = $count();
    $make(10);
    $many = $count();

    expect($many)->toBeLessThanOrEqual($few)->and($many)->toBeLessThanOrEqual(20);
    shiftLogs($this->owner)->assertInertia(fn (Assert $p) => $p->where('shifts.total', 12)->where('shifts.last_page', 2)->has('shifts.data', 8));
    shiftLogs($this->owner, ['page' => 2])->assertInertia(fn (Assert $p) => $p->has('shifts.data', 4));
});

it('nets refunds out of sales so opening + net cash sales = expected', function () {
    $s = ShiftService::open($this->nadia, 100_000, (string) Str::uuid());
    shiftPayment($s, 60_000);
    shiftPayment($s, 40_000);
    DB::table('payments')->where('total', 40_000)->update(['refunded_at' => now(), 'refund_shift_id' => $s->id]);

    shiftLogs($this->owner)->assertInertia(fn (Assert $p) => $p
        ->where('shifts.data.0.methods', ['Cash' => 60_000])
        ->where('shifts.data.0.sales', 60_000)
        ->where('shifts.data.0.expected_cash', 160_000) // 100.000 + 60.000
        ->where('summary.sales', 60_000));
});

it('nets a QRIS payment refunded in cash out of the Cash bucket, like expected cash', function () {
    $s = ShiftService::open($this->nadia, 100_000, (string) Str::uuid());
    shiftPayment($s, 60_000);
    shiftPayment($s, 50_000, 'QRIS');
    DB::table('payments')->where('total', 50_000)->update(['refunded_at' => now(), 'refund_shift_id' => $s->id, 'refund_cash' => true]);

    shiftLogs($this->owner)->assertInertia(fn (Assert $p) => $p
        ->where('shifts.data.0.methods', ['Cash' => 10_000, 'QRIS' => 50_000])
        ->where('shifts.data.0.expected_cash', 110_000)); // 100.000 + 60.000 − 50.000 paid back from the drawer
});
