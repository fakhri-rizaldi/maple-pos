<?php

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AttendanceService as Att;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// 2026-12-14 is a Monday. All times are Jakarta; business days run 04:00 to 04:00.
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->owner = tap(User::factory()->create(['username' => 'boss']), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(['username' => 'rafi', 'name' => 'Rafi Anwar']), fn ($u) => $u->assignRole('Kasir'));
    travel('2026-12-14 07:00');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function travel(string $t): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($t, 'Asia/Jakarta'));
}

function jkt(string $t): CarbonImmutable
{
    return CarbonImmutable::parse($t, 'Asia/Jakarta');
}

function work(User $u, string $start, string $end, array $off = [], string $from = '2026-12-01'): User
{
    $u->schedules()->create(['effective_from' => $from, 'start' => $start, 'end' => $end, 'days_off' => $off]);

    return $u->fresh();
}

function status(User $u, string $date): array
{
    return Att::dayStatus($u->fresh(), jkt($date));
}

it('clocks in and out, with the schedule snapshotted on the record', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:02');
    $a = Att::clockIn($u);
    expect($a->business_date->toDateString())->toBe('2026-12-14')->and($a->scheduled_start)->toBe('08:00')->and($a->kind)->toBe('regular');

    travel('2026-12-14 16:10');
    Att::clockOut($u);
    $s = status($u, '2026-12-14');
    expect($s['status'])->toBe('on_time')->and($s['worked_minutes'])->toBe(488)->and($s['overtime_minutes'])->toBe(0)->and($s['open'])->toBeFalse();
});

it('is Late only when more than the threshold after the start', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:05:00');
    Att::clockIn($u);
    expect(status($u, '2026-12-14')['status'])->toBe('on_time');

    $b = work(User::factory()->create(), '08:00', '16:00');
    travel('2026-12-14 08:06');
    Att::clockIn($b);
    expect(status($b, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 6]);
});

it('shows overtime only over 15 minutes', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    Att::clockIn($u);
    travel('2026-12-14 16:15');
    Att::clockOut($u);
    expect(status($u, '2026-12-14')['overtime_minutes'])->toBe(0);

    $b = work(User::factory()->create(), '08:00', '16:00');
    travel('2026-12-15 08:00');
    Att::clockIn($b);
    travel('2026-12-15 16:40');
    Att::clockOut($b);
    expect(status($b, '2026-12-15')['overtime_minutes'])->toBe(40);
});

it('keeps the snapshot when the schedule changes afterwards', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:30');
    Att::clockIn($u);
    $u->schedules()->create(['effective_from' => '2026-12-14', 'start' => '09:00', 'end' => '17:00', 'days_off' => []]);

    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 30, 'scheduled' => ['start' => '08:00', 'end' => '16:00']]);
});

// Review focus 1
it('puts a night shift entered after midnight on the day it started, even when the next day is a day off', function () {
    $u = work($this->kasir, '22:00', '06:00', [2]); // Tuesday off
    $ghost = work(User::factory()->create(), '22:00', '06:00', [2]);
    travel('2026-12-15 00:30'); // Tuesday, 30 minutes after midnight
    $a = Att::clockIn($u);

    expect($a->business_date->toDateString())->toBe('2026-12-14')->and($a->kind)->toBe('regular');
    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 150]);
    expect(status($u, '2026-12-15')['status'])->toBe('off'); // Tuesday is untouched
    expect(status($ghost, '2026-12-14')['status'])->toBe('late'); // not in yet, provisional

    travel('2026-12-15 04:00'); // the business day is over: Monday's no-show is Absent, Tuesday's is not
    expect(status($ghost, '2026-12-14')['status'])->toBe('absent')->and(status($ghost, '2026-12-15')['status'])->toBe('off');

    travel('2026-12-15 06:00');
    Att::clockOut($u);
    expect(status($u, '2026-12-14'))->toMatchArray(['worked_minutes' => 330, 'scheduled_minutes' => 480]);
});

it('does not close a night shift that is still inside its hours at the cutoff, and closes it at the scheduled end', function () {
    $u = work($this->kasir, '22:00', '06:00');
    travel('2026-12-14 22:00');
    Att::clockIn($u);

    travel('2026-12-15 04:30'); // past the cutoff, shift runs to 06:00
    expect(Att::autoClose())->toBe(0)->and(Att::openFor($u))->not->toBeNull();

    travel('2026-12-15 07:00'); // the scheduler comes late; the end is still 06:00
    expect(Att::autoClose())->toBe(1);
    $a = Attendance::first();
    expect($a->auto_closed)->toBeTrue()->and($a->clock_out_at->format('Y-m-d H:i'))->toBe('2026-12-15 06:00');
    expect(status($u, '2026-12-14'))->toMatchArray(['worked_minutes' => 480, 'auto_closed' => true]);
});

it('auto-closes a forgotten clock-out at the scheduled end once the business day is over, and twice changes nothing', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    Att::clockIn($u);

    travel('2026-12-15 03:59');
    expect(Att::autoClose())->toBe(0); // the day is not over yet
    travel('2026-12-15 04:00');
    expect(Att::autoClose())->toBe(1)->and(Att::autoClose())->toBe(0);
    $a = Attendance::first();
    expect($a->auto_closed)->toBeTrue()->and($a->clock_out_at->format('H:i'))->toBe('16:00')
        ->and(status($u, '2026-12-14')['worked_minutes'])->toBe(480);

    $this->artisan('attendance:auto-close')->assertSuccessful();
    expect(Attendance::first()->clock_out_at->format('H:i'))->toBe('16:00');
});

it('closes at the clock-in time when there is no schedule, so it counts 0 hours', function () {
    travel('2026-12-14 10:00');
    Att::clockIn($this->kasir);
    travel('2026-12-15 05:00');
    Att::autoClose();

    expect(status($this->kasir, '2026-12-14'))->toMatchArray(['status' => 'extra', 'worked_minutes' => 0, 'auto_closed' => true]);
});

it('never closes before the clock-in when someone clocks in after the scheduled end', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 17:00');
    Att::clockIn($u);
    travel('2026-12-15 05:00');
    Att::autoClose();

    expect(Attendance::first()->clock_out_at->format('H:i'))->toBe('17:00');
});

it('closes lazily before a clock-in and before the sidebar reads, without the scheduler', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    Att::clockIn($u);

    travel('2026-12-15 07:50'); // yesterday's record was forgotten
    expect(Att::own($u))->toMatchArray(['open' => false]);
    expect(Attendance::first()->auto_closed)->toBeTrue();

    $b = work(User::factory()->create(), '08:00', '16:00');
    travel('2026-12-15 17:00');
    Att::clockIn($b);
    travel('2026-12-16 07:55');
    $new = Att::clockIn($b); // a new day's clock-in is not blocked by the forgotten one
    expect($new->business_date->toDateString())->toBe('2026-12-16')->and(Attendance::where('user_id', $b->id)->count())->toBe(2);
});

// Owner decision: Extra
it('records a clock-in on a day off or without a schedule as Extra: hours count, never Late, never Absent', function () {
    $u = work($this->kasir, '08:00', '16:00', [1]); // Monday off
    travel('2026-12-14 13:00');
    $a = Att::clockIn($u);
    travel('2026-12-14 15:00');
    Att::clockOut($u);
    expect($a->kind)->toBe('extra')->and(status($u, '2026-12-14'))->toMatchArray(['status' => 'extra', 'late_minutes' => 0, 'worked_minutes' => 120, 'overtime_minutes' => 0]);

    expect(status($this->owner, '2026-12-14')['status'])->toBe('none'); // no schedule at all: never Absent
    travel('2026-12-20 12:00');
    expect(status($this->owner, '2026-12-14')['status'])->toBe('none');
});

it('derives Absent only for a scheduled working day that is over, and never stores it', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 07:00');
    expect(status($u, '2026-12-14')['status'])->toBe('upcoming');
    travel('2026-12-14 08:05');
    expect(status($u, '2026-12-14')['status'])->toBe('upcoming'); // within the threshold
    travel('2026-12-14 09:00');
    expect(status($u, '2026-12-14')['status'])->toBe('late');
    travel('2026-12-15 04:00');
    expect(status($u, '2026-12-14')['status'])->toBe('absent')->and(Att::absentOn(jkt('2026-12-14'))->pluck('id')->all())->toBe([$u->id])
        ->and(Attendance::count())->toBe(0);
});

it('lands an arrival just before the cutoff on the day of the shift it is for', function () {
    $u = work($this->kasir, '04:00', '12:00');
    travel('2026-12-15 03:50'); // 10 minutes early for Tuesday's 04:00 shift
    $a = Att::clockIn($u);
    expect($a->business_date->toDateString())->toBe('2026-12-15');
    expect(status($u, '2026-12-15'))->toMatchArray(['status' => 'on_time', 'late_minutes' => 0]);
    travel('2026-12-15 04:10');
    expect(status($u, '2026-12-15')['status'])->toBe('on_time'); // came early, not late

    // early for a normal shift is the same day; 3 hours early before the cutoff is too early for the next day
    $b = work(User::factory()->create(), '08:00', '16:00');
    travel('2026-12-14 07:50');
    expect(Att::clockIn($b)->business_date->toDateString())->toBe('2026-12-14');
    $c = work(User::factory()->create(), '07:00', '15:00');
    travel('2026-12-15 03:30');
    expect(Att::clockIn($c)->business_date->toDateString())->toBe('2026-12-14'); // 3.5 h ahead is too early for Tuesday
    expect(status($c, '2026-12-14')['status'])->toBe('late'); // Monday's 07:00 shift never started for them
});

it('keeps someone clocking in during their own night shift on the shift day', function () {
    $u = work($this->kasir, '22:00', '04:30');
    $u->schedules()->update(['effective_from' => '2026-12-01']);
    travel('2026-12-15 03:50'); // shift of Monday still running; Tuesday's shift is 18 h away
    expect(Att::clockIn($u)->business_date->toDateString())->toBe('2026-12-14');
});

// Review focus 3
it('keeps exactly one open record however often or from where clock-in is tapped', function () {
    $this->actingAs($this->kasir);
    $this->post('/attendance/clock-in')->assertRedirect();
    $this->post('/attendance/clock-in')->assertRedirect(); // second tap / second device
    Att::clockIn($this->kasir);
    expect(Attendance::where('user_id', $this->kasir->id)->whereNull('clock_out_at')->count())->toBe(1)->and(Attendance::count())->toBe(1);

    // the database refuses a second open record too
    expect(fn () => DB::transaction(fn () => DB::table('attendances')->insert(['user_id' => $this->kasir->id, 'business_date' => '2026-12-14', 'clock_in_at' => now(), 'kind' => 'extra'])))
        ->toThrow(UniqueConstraintViolationException::class);

    $this->post('/attendance/clock-out')->assertRedirect();
    $this->post('/attendance/clock-out')->assertRedirect(); // double tap on Clock out is harmless
    expect(Attendance::whereNull('clock_out_at')->count())->toBe(0);
});

it('opens the cash shift and clocks the opener in, once, and closing it does not clock out', function () {
    $this->actingAs($this->kasir);
    $key = (string) Str::uuid();
    $this->post('/shifts', ['opening_cash' => 500000, 'idempotency_key' => $key])->assertRedirect();
    $this->post('/shifts', ['opening_cash' => 500000, 'idempotency_key' => $key])->assertRedirect(); // replay
    expect(Attendance::count())->toBe(1)->and(Att::openFor($this->kasir))->not->toBeNull();

    $this->post('/shifts/'.App\Models\Shift::first()->id.'/close', ['counted_cash' => 500000])->assertRedirect();
    expect(Att::openFor($this->kasir))->not->toBeNull();
});

it('leaves an already open record alone when the cash shift opens', function () {
    $in = Att::clockIn($this->kasir);
    travel('2026-12-14 07:30');
    $this->actingAs($this->kasir)->post('/shifts', ['opening_cash' => 100000, 'idempotency_key' => (string) Str::uuid()])->assertRedirect();

    expect(Attendance::count())->toBe(1)->and(Attendance::first()->clock_in_at->eq($in->clock_in_at))->toBeTrue();
});

// One-day changes
it('lets a one-day change override the default schedule for that day only', function () {
    $u = work($this->kasir, '08:00', '16:00');
    Att::changeDay($u, jkt('2026-12-15'), 'hours', '12:00', '20:00');
    Att::changeDay($u, jkt('2026-12-16'), 'leave');
    Att::changeDay($u, jkt('2026-12-17'), 'off');

    expect(status($u, '2026-12-15'))->toMatchArray(['scheduled' => ['start' => '12:00', 'end' => '20:00'], 'change' => 'hours'])
        ->and(status($u, '2026-12-14')['change'])->toBeNull();
    travel('2026-12-18 12:00');
    expect(status($u, '2026-12-15')['status'])->toBe('absent')
        ->and(status($u, '2026-12-16')['status'])->toBe('leave') // never absent
        ->and(status($u, '2026-12-17')['status'])->toBe('off')
        ->and(status($u, '2026-12-18')['status'])->toBe('late');

    Att::changeDay($u, jkt('2026-12-15'), 'usual');
    expect(status($u, '2026-12-15')['scheduled'])->toBe(['start' => '08:00', 'end' => '16:00']);
    expect(AuditLog::where('action', 'attendance.day_changed')->count())->toBe(4);
});

it('uses the changed hours for Late and Hours', function () {
    $u = work($this->kasir, '08:00', '16:00');
    Att::changeDay($u, jkt('2026-12-14'), 'hours', '12:00', '14:00');
    travel('2026-12-14 12:20');
    Att::clockIn($u);
    travel('2026-12-14 14:00');
    Att::clockOut($u);

    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 20, 'scheduled_minutes' => 120, 'worked_minutes' => 100]);
});

it('swaps two people for one day in one transaction and undoes both together', function () {
    $a = work($this->kasir, '08:00', '16:00');
    $b = work(User::factory()->create(), '16:00', '23:00');
    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $b, reason: 'exam');

    expect(status($a, '2026-12-15'))->toMatchArray(['scheduled' => ['start' => '16:00', 'end' => '23:00'], 'change' => 'swap'])
        ->and(status($b, '2026-12-15'))->toMatchArray(['scheduled' => ['start' => '08:00', 'end' => '16:00'], 'change' => 'swap']);
    expect(AuditLog::where('action', 'attendance.day_changed')->count())->toBe(2);

    Att::changeDay($b, jkt('2026-12-15'), 'usual'); // undoing from either side frees both
    expect(status($a, '2026-12-15')['change'])->toBeNull()->and(status($b, '2026-12-15')['change'])->toBeNull();
});

it('refuses a swap with someone who is off, on leave or unscheduled, and changes nothing', function () {
    $a = work($this->kasir, '08:00', '16:00');
    $off = work(User::factory()->create(), '16:00', '23:00', [2]);
    $none = User::factory()->create();
    $leave = work(User::factory()->create(), '16:00', '23:00');
    Att::changeDay($leave, jkt('2026-12-15'), 'leave');

    foreach ([$off, $none, $leave] as $other) {
        expect(fn () => Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $other))->toThrow(ValidationException::class);
    }
    expect(fn () => Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $a))->toThrow(ValidationException::class);
    expect(DB::table('attendance_day_changes')->count())->toBe(1); // only the leave row
});

it('re-swapping replaces the first swap without leaving a stray partner row', function () {
    $a = work($this->kasir, '08:00', '16:00');
    $b = work(User::factory()->create(), '16:00', '23:00');
    $c = work(User::factory()->create(), '12:00', '20:00');
    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $b);
    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $c);

    expect(status($b, '2026-12-15')['change'])->toBeNull()
        ->and(status($a, '2026-12-15')['scheduled'])->toBe(['start' => '12:00', 'end' => '20:00']);
});

// Owner fix-up
it('lets only staff.shifts fix In and Out, audited with old and new values', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:20');
    $a = Att::clockIn($u);
    travel('2026-12-14 17:00');
    Att::clockOut($u);
    $url = '/attendances/'.$a->id;
    $body = ['clock_in_at' => '2026-12-14 08:00', 'clock_out_at' => '2026-12-14 16:00'];

    $this->actingAs($this->kasir)->put($url, $body)->assertForbidden();
    $this->actingAs($this->owner)->put($url, $body)->assertRedirect();

    $a->refresh();
    expect($a->clock_in_at->format('H:i'))->toBe('08:00')->and($a->clock_out_at->format('H:i'))->toBe('16:00');
    $log = AuditLog::where('action', 'attendance.fixed')->sole();
    expect($log->data['old']['clock_in_at'])->toContain('08:20')->and($log->data['new']['clock_in_at'])->toContain('08:00');
    expect(status($u, '2026-12-14')['status'])->toBe('on_time');
});

it('refuses fix-ups that run backwards, into the future or over another record', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    $first = Att::clockIn($u);
    travel('2026-12-14 10:00');
    Att::clockOut($u);
    travel('2026-12-14 11:00');
    $second = Att::clockIn($u);
    travel('2026-12-14 12:00');
    Att::clockOut($u);
    $this->actingAs($this->owner);
    $put = fn ($a, $in, $out) => $this->put('/attendances/'.$a->id, ['clock_in_at' => $in, 'clock_out_at' => $out]);

    $put($first, '2026-12-14 09:00', '2026-12-14 09:00')->assertSessionHasErrors('clock_out_at');
    $put($first, '2026-12-14 09:00', '2026-12-14 08:00')->assertSessionHasErrors('clock_out_at');
    $put($first, '2026-12-14 08:00', '2026-12-14 12:30')->assertSessionHasErrors('clock_out_at'); // future
    $put($first, '2026-12-14 08:00', '2026-12-14 11:30')->assertSessionHasErrors('clock_in_at'); // overlaps the second
    $put($second, '2026-12-14 12:30', '2026-12-14 13:00')->assertSessionHasErrors('clock_in_at'); // future in
    $put($first, '2026-12-14 08:00', null)->assertSessionHasErrors('clock_out_at'); // a closed record needs an end
    expect(AuditLog::where('action', 'attendance.fixed')->count())->toBe(0);
    $put($first, '2026-12-14 08:30', '2026-12-14 10:30')->assertRedirect(); // touching ends are fine
    expect($first->fresh()->clock_out_at->format('H:i'))->toBe('10:30');
});

// Reading
it('reads a whole month for many users in a fixed number of queries', function () {
    $users = collect(range(1, 12))->map(fn () => work(User::factory()->create(), '08:00', '16:00'));
    travel('2026-12-20 12:00');
    App\Models\Setting::get('business_day_start'); // warm the settings cache
    $count = function (int $n) use ($users) {
        $set = User::with('roles')->whereIn('id', $users->take($n)->pluck('id'))->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = Att::dayStatuses($set, jkt('2026-12-01'), jkt('2026-12-31'));
        $q = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$q, $r];
    };
    [$few] = $count(2);
    [$many, $r] = $count(12);

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(4)->and($r)->toHaveCount(12)->and($r[$users[0]->id])->toHaveCount(31);
});

it('shares the user\'s own clock state in one query', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $own = Att::own($this->kasir);
    expect(count(DB::getQueryLog()))->toBe(1)->and($own)->toBe(['open' => false, 'since' => null, 'cash_shift_open' => false]);
    DB::disableQueryLog();

    travel('2026-12-14 08:02');
    Att::clockIn($this->kasir);
    $this->actingAs($this->kasir)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('attendance', ['open' => true, 'since' => '08:02', 'cash_shift_open' => false]));

    $this->post('/shifts', ['opening_cash' => 100000, 'idempotency_key' => (string) Str::uuid()]);
    expect(Att::own($this->kasir)['cash_shift_open'])->toBeTrue();
});

it('needs a signed-in user to clock in', function () {
    $this->post('/attendance/clock-in')->assertRedirect('/login');
    $this->put('/attendances/1', [])->assertRedirect('/login');
});

it('fills the On shift now card of Users from real clock-ins', function () {
    work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    Att::clockIn($this->kasir);
    $this->actingAs($this->owner)->get('/users')->assertInertia(fn (Assert $p) => $p->where('on_shift', ['Rafi']));

    travel('2026-12-15 04:00'); // forgotten clock-out: closed when the page reads
    $this->get('/users')->assertInertia(fn (Assert $p) => $p->where('on_shift', []));
});

it('gives everyone the right hours when a swap is replaced or the partner was already swapped', function () {
    $a = work($this->kasir, '08:00', '16:00');
    $x = work(User::factory()->create(), '16:00', '23:00');
    $y = work(User::factory()->create(), '12:00', '20:00');
    $z = work(User::factory()->create(), '10:00', '18:00');
    $hours = fn (User $u) => status($u, '2026-12-15')['scheduled'];

    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $x);
    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $y); // A↔X replaced by A↔Y
    expect($hours($a))->toBe(['start' => '12:00', 'end' => '20:00'])->and($hours($y))->toBe(['start' => '08:00', 'end' => '16:00'])
        ->and($hours($x))->toBe(['start' => '16:00', 'end' => '23:00'])->and(status($x, '2026-12-15')['change'])->toBeNull();

    Att::changeDay($y, jkt('2026-12-15'), 'usual');
    Att::changeDay($y, jkt('2026-12-15'), 'swap', with: $z);
    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $y); // Y was swapped with Z
    expect($hours($a))->toBe(['start' => '12:00', 'end' => '20:00'])->and($hours($y))->toBe(['start' => '08:00', 'end' => '16:00'])
        ->and($hours($z))->toBe(['start' => '10:00', 'end' => '18:00'])->and(status($z, '2026-12-15')['change'])->toBeNull();
});

it('refuses a change for an inactive user', function () {
    $u = work($this->kasir, '08:00', '16:00');
    $u->update(['is_active' => false]);
    expect(fn () => Att::changeDay($u->fresh(), jkt('2026-12-15'), 'off'))->toThrow(ValidationException::class);
});

it('closes from the fixed clock-in, not a stale read', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    $a = Att::clockIn($u);
    travel('2026-12-15 05:00');
    $stale = Attendance::find($a->id); // read before the Owner's fix
    Att::fix($a, jkt('2026-12-14 17:30'), null); // moves the in after the scheduled end
    expect(Att::closeAt($stale, Att::now()))->not->toBeNull(); // a stale copy would close at 16:00, before the new in

    Att::autoClose();
    expect(Attendance::find($a->id)->clock_out_at->format('H:i'))->toBe('17:30');
});

it('relies on Asia/Jakarta as the app timezone because attendance columns are plain timestamps', function () {
    expect(config('app.timezone'))->toBe('Asia/Jakarta');
});

// Rulings M and N: the Owner's one-day change after the person already clocked in
it('lets a one-day "Different hours" set after clock-in count for that day, audited', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:30');
    Att::clockIn($u);
    travel('2026-12-14 17:30');
    Att::clockOut($u);
    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 30, 'overtime_minutes' => 60]);

    Att::changeDay($u, jkt('2026-12-14'), 'hours', '08:30', '17:30', 'agreed');

    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'on_time', 'late_minutes' => 0, 'scheduled' => ['start' => '08:30', 'end' => '17:30'], 'scheduled_minutes' => 540, 'overtime_minutes' => 0]);
    $log = AuditLog::where('action', 'attendance.rescheduled')->sole();
    expect($log->data['old']['scheduled_start'])->toBe('08:00')->and($log->data['new']['scheduled_start'])->toBe('08:30');

    Att::changeDay($u, jkt('2026-12-14'), 'usual'); // undoing puts the usual shift back on the record
    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'scheduled' => ['start' => '08:00', 'end' => '16:00']]);
});

it('turns an Extra record into a regular one when a day off becomes a working day, and the other way round', function () {
    $u = work($this->kasir, '08:00', '16:00', [1]); // Monday off
    travel('2026-12-14 09:00');
    $rec = Att::clockIn($u);
    expect($rec->kind)->toBe('extra');

    Att::changeDay($u, jkt('2026-12-14'), 'hours', '09:00', '13:00');
    expect($rec->fresh())->kind->toBe('regular')->scheduled_start->toBe('09:00')->scheduled_end->toBe('13:00');

    Att::changeDay($u, jkt('2026-12-14'), 'usual'); // the usual Monday is a day off again
    expect($rec->fresh())->kind->toBe('extra')->scheduled_start->toBeNull();
});

it('updates both records of a swap, and the partner of a swap that is replaced', function () {
    $a = work($this->kasir, '08:00', '16:00');
    $b = work(User::factory()->create(), '16:00', '23:00');
    $c = work(User::factory()->create(), '12:00', '20:00');
    travel('2026-12-15 08:00');
    $ra = Att::clockIn($a);
    travel('2026-12-15 16:00');
    $rb = Att::clockIn($b);

    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $b);
    expect($ra->fresh()->scheduled_start)->toBe('16:00')->and($rb->fresh()->scheduled_start)->toBe('08:00');

    Att::changeDay($a, jkt('2026-12-15'), 'swap', with: $c); // b is released: back to the usual 16:00
    expect($rb->fresh()->scheduled_start)->toBe('16:00')->and($ra->fresh()->scheduled_start)->toBe('12:00');
});

it('leaves existing records alone for a day off or leave', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    $rec = Att::clockIn($u);

    Att::changeDay($u, jkt('2026-12-14'), 'leave');
    Att::changeDay($u, jkt('2026-12-14'), 'off');

    expect($rec->fresh())->kind->toBe('regular')->scheduled_start->toBe('08:00');
    expect(AuditLog::where('action', 'attendance.rescheduled')->count())->toBe(0);
});

it('lets the Owner add a missing record, same rules and audit as a fix, with that day\'s schedule and no late notice', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 18:00');
    $body = ['user_id' => $u->id, 'clock_in_at' => '2026-12-14 08:40', 'clock_out_at' => '2026-12-14 16:00'];

    $this->actingAs($this->kasir)->post('/attendances', $body)->assertForbidden();
    $this->actingAs($this->owner)->post('/attendances', $body)->assertRedirect()->assertSessionHasNoErrors();

    $rec = Attendance::where('user_id', $u->id)->sole();
    expect($rec)->business_date->format('Y-m-d')->toBe('2026-12-14');
    expect($rec->kind)->toBe('regular')->and($rec->scheduled_start)->toBe('08:00')->and($rec->clock_in_at->format('H:i'))->toBe('08:40');
    expect(status($u, '2026-12-14'))->toMatchArray(['status' => 'late', 'late_minutes' => 40, 'worked_minutes' => 440]);
    expect(DB::table('notifications')->where('event', 'staff_late_absent')->count())->toBe(0);
    $log = AuditLog::where('action', 'attendance.added')->sole();
    expect($log->data['user_id'])->toBe($u->id)->and($log->data['new']['clock_in_at'])->toContain('08:40');

    // A past day with a one-day change uses that day's hours; a day off makes it Extra.
    Att::changeDay($u, jkt('2026-12-10'), 'hours', '12:00', '14:00');
    $this->post('/attendances', ['user_id' => $u->id, 'clock_in_at' => '2026-12-10 12:00', 'clock_out_at' => '2026-12-10 14:00'])->assertRedirect();
    expect(Attendance::where('business_date', '2026-12-10')->sole())->scheduled_start->toBe('12:00');
    Att::changeDay($u, jkt('2026-12-11'), 'off');
    $this->post('/attendances', ['user_id' => $u->id, 'clock_in_at' => '2026-12-11 10:00', 'clock_out_at' => '2026-12-11 11:00'])->assertRedirect();
    expect(Attendance::where('business_date', '2026-12-11')->sole())->kind->toBe('extra');
});

it('refuses an added record that runs backwards, into the future, over another record, or for an inactive or unknown person', function () {
    $u = work($this->kasir, '08:00', '16:00');
    travel('2026-12-14 08:00');
    Att::clockIn($u);
    travel('2026-12-14 12:00');
    Att::clockOut($u);
    $this->actingAs($this->owner);
    $post = fn ($in, $out, $id = null) => $this->post('/attendances', ['user_id' => $id ?? $u->id, 'clock_in_at' => $in, 'clock_out_at' => $out]);

    $post('2026-12-13 09:00', '2026-12-13 08:00')->assertSessionHasErrors('clock_out_at');
    $post('2026-12-13 09:00', '2026-12-14 12:30')->assertSessionHasErrors('clock_out_at'); // future
    $post('2026-12-14 12:30', null)->assertSessionHasErrors('clock_in_at'); // future
    $post('2026-12-14 10:00', '2026-12-14 11:00')->assertSessionHasErrors('clock_in_at'); // inside the 08:00-12:00 record
    $post('2026-12-14 11:00', null)->assertSessionHasErrors('clock_in_at'); // an open one would run over it
    $post('2026-12-14 12:00', null);
    expect(Attendance::where('user_id', $u->id)->count())->toBe(2); // an open record is allowed (it is closed when its day is over)
    $inactive = User::factory()->create(['is_active' => false]);
    $post('2026-12-13 09:00', '2026-12-13 10:00', $inactive->id)->assertSessionHasErrors('user_id');
    $post('2026-12-13 09:00', '2026-12-13 10:00', 99999)->assertSessionHasErrors('user_id');
});

it('closes an added record without a clock-out when its day is already over, and keeps today\'s open', function () {
    travel('2026-12-10 12:00');

    $past = Att::add($this->kasir, jkt('2026-12-08 09:00'), null);
    expect($past->clock_out_at)->not->toBeNull()->and($past->auto_closed)->toBeTrue();

    expect(Att::add($this->kasir, jkt('2026-12-10 09:00'), null)->clock_out_at)->toBeNull();
});
