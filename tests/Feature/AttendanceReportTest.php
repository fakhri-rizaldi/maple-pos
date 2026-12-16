<?php

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Thursday 10 Dec 2026, 14:40 Jakarta. December 1 is a Tuesday; weeks run 1–7, 8–14 ...
beforeEach(function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    $this->seed(PermissionSeeder::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 14:40', 'Asia/Jakarta'));
    $this->owner = tap(User::factory()->create(['name' => 'Boss Owner']), fn ($u) => $u->assignRole('Owner'));
});

afterEach(fn () => CarbonImmutable::setTestNow());

function rptStaff(string $name, string $role = 'Kasir', ?string $start = '08:00', string $end = '16:00', array $off = []): User
{
    $u = User::factory()->create(['name' => $name]);
    $u->assignRole($role);
    $start && $u->schedules()->create(['effective_from' => '2026-01-01', 'start' => $start, 'end' => $end, 'days_off' => $off]);

    return $u->fresh();
}

function rptIn(User $u, string $date, string $in, ?string $out, ?bool $auto = false): void
{
    Attendance::forceCreate(['user_id' => $u->id, 'business_date' => $date, 'clock_in_at' => CarbonImmutable::parse("$date $in", 'Asia/Jakarta'), 'clock_out_at' => $out ? CarbonImmutable::parse("$date $out", 'Asia/Jakarta') : null,
        'scheduled_start' => '08:00', 'scheduled_end' => '16:00', 'kind' => 'regular', 'auto_closed' => (bool) $auto]);
}

function rptProps(User $as, string $query = '')
{
    return test()->actingAs($as)->get('/reports/attendance'.$query)->assertOk()->viewData('page')['props'];
}

it('allows the Owner and refuses everyone without the permission', function () {
    $this->actingAs($this->owner)->get('/reports/attendance')->assertOk();
    $this->actingAs(rptStaff('K'))->get('/reports/attendance')->assertForbidden();
    $this->actingAs(rptStaff('K'))->get('/reports/attendance/export')->assertForbidden();
    auth()->logout();
    $this->get('/reports/attendance')->assertRedirect();

    $viewer = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('staff.attendance'));
    $this->actingAs($viewer)->get('/reports/attendance')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can', ['shifts' => false, 'export' => false, 'edit_user' => false])->where('change', null));
    $this->actingAs($viewer)->get('/reports/attendance/export')->assertForbidden();
    $this->actingAs($viewer)->post('/reports/attendance/day', ['user_id' => $viewer->id, 'date' => '2026-12-11', 'kind' => 'off'])->assertForbidden();
    $this->actingAs($viewer)->get('/reports/attendance?change='.$viewer->id.'_2026-12-11')->assertInertia(fn (Assert $p) => $p->where('change', null));
});

it('splits a month into the design weeks, 31 days, February and a leap February', function () {
    $weeks = fn (string $m) => collect(rptProps($this->owner, "?month=$m")['weeks'])->pluck('label')->all();
    expect($weeks('2026-12'))->toBe(['Week 1 · 1–7', 'Week 2 · 8–14', 'Week 3 · 15–21', 'Week 4 · 22–28', '29–31']);
    expect($weeks('2026-02'))->toHaveCount(4)->and($weeks('2024-02'))->toBe(['Week 1 · 1–7', 'Week 2 · 8–14', 'Week 3 · 15–21', 'Week 4 · 22–28', '29–29']);
    expect($weeks('2026-11')[4])->toBe('29–30');

    $p = rptProps($this->owner, '?month=2026-12&week=5');
    expect($p['columns'])->toHaveCount(3)->and(collect($p['weeks'])->pluck('upcoming')->all())->toBe([false, false, true, true, true])
        ->and(rptProps($this->owner)['week'])->toBe(2)->and(rptProps($this->owner, '?month=2026-11')['week'])->toBe(1)
        ->and(rptProps($this->owner, '?month=2027-03')['month'])->toBe('2026-12'); // a future month falls back
});

it('adds up the week and compares a week in progress with the same days of the week before', function () {
    $a = rptStaff('Anna Late');
    $b = rptStaff('Budi On');
    // Week 1 (1–7): Anna late on the 3rd, Budi on time all three days of 1–3. Week 2 so far (8–10): Anna late on the 8th, Budi on time.
    foreach (['01' => '08:00', '02' => '08:00', '03' => '08:09'] as $d => $in) {
        rptIn($a, "2026-12-$d", $in, '16:00');
        rptIn($b, "2026-12-$d", '08:00', '16:00');
    }
    // Days 4–7 of week 1 must not count against the half-finished week 2.
    foreach (['04', '05', '06', '07'] as $d) {
        rptIn($b, "2026-12-$d", '08:00', '16:00');
    }
    rptIn($a, '2026-12-08', '08:10', '16:00');
    foreach (['08', '09', '10'] as $d) {
        rptIn($b, "2026-12-$d", '08:00', '16:00');
    }
    rptIn($a, '2026-12-09', '08:00', '16:00');
    rptIn($a, '2026-12-10', '08:00', null);

    $p = rptProps($this->owner);
    $row = fn (string $n) => collect($p['rows'])->firstWhere('name', $n);
    expect($p['period'])->toMatchArray(['title' => 'Week 2 · 8–14 December 2026', 'in_progress' => true])
        ->and($row('Anna Late'))->toMatchArray(['present' => 3, 'scheduled' => 3, 'late' => 1])
        ->and($row('Budi On')['minutes'])->toBe(3 * 480)
        ->and(collect($row('Budi On')['days'])->pluck('status')->all())->toBe(['on_time', 'on_time', 'on_time', 'upcoming', 'upcoming', 'upcoming', 'upcoming'])
        // Late: 8–10 against 1–3, 1 vs 1. Hours: the running 10th is left out, so the 8th and 9th meet the 1st and 2nd (7h50 + 8h + 16h against 32h), not a whole week.
        ->and($p['cards']['late'])->toMatchArray(['value' => 1, 'delta' => 0, 'detail' => 'Anna 8 Dec'])
        ->and($p['cards']['hours'])->toMatchArray(['partial' => ['days' => 2, 'of' => 7], 'pct' => -1.0])
        ->and($p['cards']['on_shift'])->toMatchArray(['value' => 1, 'of' => 2, 'detail' => 'Anna']);
});

it('keeps someone who is scheduled but not in yet out of the Late count', function () {
    rptStaff('Ghost Missing'); // 08:00 start, it is 14:40 on the 10th and no one has clocked in
    $a = rptStaff('Anna Late');
    rptIn($a, '2026-12-10', '08:30', null);

    $p = rptProps($this->owner);
    $ghost = collect($p['rows'])->firstWhere('name', 'Ghost Missing');
    expect($ghost['days'][2])->toMatchArray(['status' => 'late', 'in' => false])->and($ghost['late'])->toBe(0)
        ->and(collect($p['rows'])->firstWhere('name', 'Anna Late')['late'])->toBe(1)
        ->and($p['cards']['late']['value'])->toBe(1)->and($p['cards']['late']['detail'])->toBe('Anna 10 Dec');
    $csv = $this->actingAs($this->owner)->get('/reports/attendance/export?week=2')->streamedContent();
    expect($csv)->toContain('Ghost Missing')->toContain('Not in yet');
});

it('lists absences and leave of a closed week', function () {
    $n = rptStaff('Nadia Leave');
    AttendanceDayChange::create(['user_id' => $n->id, 'date' => '2026-12-02', 'kind' => 'leave']);
    AttendanceDayChange::create(['user_id' => $n->id, 'date' => '2026-12-03', 'kind' => 'leave']);
    rptIn($n, '2026-12-01', '08:00', '16:00');
    foreach (['04', '05', '06', '07'] as $d) {
        rptIn($n, "2026-12-$d", '08:00', '16:00');
    }

    $c = rptProps($this->owner, '?week=1')['cards'];
    expect($c['absent'])->toMatchArray(['value' => 0, 'detail' => 'Leave: Nadia 2–3 Dec'])->and($c['hours']['minutes'])->toBe(5 * 480)->and($c['hours']['partial'])->toBeNull();

    // Skipping the 7th makes an absence in a finished week.
    Attendance::where('business_date', '2026-12-07')->delete();
    $c = rptProps($this->owner, '?week=1')['cards'];
    expect($c['absent'])->toMatchArray(['value' => 1, 'detail' => 'Nadia 7 Dec, no notice']);
});

it('keeps inactive staff only when they have records, and never marks days after deactivation Absent', function () {
    $gone = rptStaff('Yoga Gone');
    rptIn($gone, '2026-12-01', '08:00', '16:00');
    $gone->forceFill(['is_active' => false])->save();
    $gone->forceFill(['deactivated_at' => CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Jakarta')])->saveQuietly();
    $never = rptStaff('Zed Never');
    $never->forceFill(['is_active' => false])->saveQuietly();

    $p = rptProps($this->owner, '?week=1');
    $names = collect($p['rows'])->pluck('name');
    expect($names)->toContain('Yoga Gone')->not->toContain('Zed Never');
    $row = collect($p['rows'])->firstWhere('name', 'Yoga Gone');
    expect(collect($row['days'])->pluck('status')->all())->toBe(['on_time', 'absent', 'absent', 'none', 'none', 'none', 'none'])
        ->and($row['active'])->toBeFalse()
        ->and(rptProps($this->owner, '?month=2026-11')['rows'])->not->toContain('Yoga Gone');
    // A past month without records of the inactive person does not list them.
    expect(collect(rptProps($this->owner, '?month=2026-11')['rows'])->pluck('name'))->not->toContain('Yoga Gone');
});

it('marks extra days, no clock-out and swaps visibly, and shows a dash without a schedule', function () {
    $noPlan = rptStaff('Plain NoPlan', 'Kasir', null);
    rptIn($noPlan, '2026-12-08', '10:00', '12:00');
    Attendance::where('user_id', $noPlan->id)->update(['kind' => 'extra', 'scheduled_start' => null, 'scheduled_end' => null]);
    $k = rptStaff('Kira Forgot');
    rptIn($k, '2026-12-08', '08:00', '16:00', true);

    $rows = collect(rptProps($this->owner)['rows']);
    expect(collect($rows->firstWhere('name', 'Plain NoPlan')['days'])->pluck('status')->take(3)->all())->toBe(['extra', 'none', 'none'])
        ->and($rows->firstWhere('name', 'Plain NoPlan')['schedule'])->toBeNull()
        ->and($rows->firstWhere('name', 'Kira Forgot')['days'][0]['no_clock_out'])->toBeTrue();
});

it('keeps the overview query count flat however many staff there are', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)->get('/reports/attendance?open='.$this->owner->id)->assertOk();

        return count(DB::getQueryLog());
    };
    rptStaff('One');
    $count(); // warm settings and permission caches
    $few = $count();
    foreach (range(1, 40) as $i) {
        $u = rptStaff("Many $i");
        rptIn($u, '2026-12-08', '08:00', '16:00');
    }
    expect($count())->toBeLessThanOrEqual($few)->and($few)->toBeLessThan(40);
});

it('opens the staff sheet with the week, the times and the swap partner', function () {
    $a = rptStaff('Ana A');
    $b = rptStaff('Bea B');
    rptIn($a, '2026-12-01', '07:57', '16:01');
    $this->actingAs($this->owner)->post('/reports/attendance/day', ['user_id' => $a->id, 'date' => '2026-12-04', 'kind' => 'swap', 'swap_with' => $b->id])->assertRedirect();

    $d = rptProps($this->owner, "?open={$a->id}&week=2&dweek=1")['detail'];
    expect($d['title'])->toBe('Week 1 · 1–7 December 2026')->and($d['days'][0])->toMatchArray(['label' => 'Tue, 1 Dec', 'in' => '07:57', 'out' => '16:01', 'minutes' => 484])
        ->and($d['days'][0]['records'][0]['in'])->toBe('2026-12-01T07:57')
        ->and($d['days'][3]['note'])->toBe('Absent · Swapped with Bea B')->and($d['days'][3]['change'])->toBe('swap')
        ->and($d['summary'])->toMatchArray(['present' => 1, 'scheduled' => 7])
        ->and($d['user']['schedule'])->toBe('08:00–16:00 · Mon–Sun');
    expect(rptProps($this->owner, '?open=999999')['detail'])->toBeNull();
});

it('offers only staff working that day in the change dialog and shows both hours', function () {
    $a = rptStaff('Ana A');
    rptStaff('Bea B', 'Kasir', '12:00', '20:00');
    rptStaff('Off Day', 'Kasir', '09:00', '17:00', [5]); // 11 Dec 2026 is a Friday (ISO 5)
    rptStaff('No Plan', 'Kasir', null);
    $c = rptProps($this->owner, "?change={$a->id}_2026-12-11")['change'];
    expect(collect($c['candidates'])->pluck('name')->all())->toBe(['Bea B'])
        ->and($c['candidates'][0]['shift'])->toBe(['start' => '12:00', 'end' => '20:00'])->and($c['mine'])->toBe(['start' => '08:00', 'end' => '16:00'])
        ->and($c['label'])->toBe('Fri, 11 Dec 2026');
    expect(rptProps($this->owner, '?change=1_2026-13-45')['change'])->toBeNull();
});

it('changes a day by swap, writes both rows and reports errors beside the right field', function () {
    $a = rptStaff('Ana A');
    $b = rptStaff('Bea B', 'Kasir', '12:00', '20:00');
    $off = rptStaff('Off Day', 'Kasir', '09:00', '17:00', [5]);
    $q = ['month' => '2026-12', 'week' => 2];

    $this->actingAs($this->owner)->post('/reports/attendance/day', ['user_id' => $a->id, 'date' => '2026-12-11', 'kind' => 'swap', 'swap_with' => $b->id, 'reason' => 'Doctor', ...$q])
        ->assertRedirect(route('reports.attendance', $q));
    expect(AttendanceDayChange::where('date', '2026-12-11')->orderBy('user_id')->get(['user_id', 'kind', 'start', 'swap_user_id'])->toArray())
        ->toBe([['user_id' => $a->id, 'kind' => 'swap', 'start' => '12:00', 'swap_user_id' => $b->id], ['user_id' => $b->id, 'kind' => 'swap', 'start' => '08:00', 'swap_user_id' => $a->id]]);

    $this->actingAs($this->owner)->post('/reports/attendance/day', ['user_id' => $a->id, 'date' => '2026-12-11', 'kind' => 'swap', 'swap_with' => $off->id])->assertSessionHasErrors('swap_with');
    $this->actingAs($this->owner)->post('/reports/attendance/day', ['user_id' => $a->id, 'date' => '2026-12-11', 'kind' => 'hours', 'start' => '10:00'])->assertSessionHasErrors('start');
    $this->actingAs($this->owner)->post('/reports/attendance/day', ['user_id' => $a->id, 'date' => '2026-12-11', 'kind' => 'bogus'])->assertSessionHasErrors('kind');
});

it('fixes In/Out through the existing route and exports CSVs without phone numbers', function () {
    $a = rptStaff('Ana A');
    $a->forceFill(['phone' => '6281234567890'])->save();
    rptIn($a, '2026-12-01', '08:00', '16:00');
    $rec = Attendance::first();
    $this->actingAs($this->owner)->put("/attendances/{$rec->id}", ['clock_in_at' => '2026-12-01T07:50', 'clock_out_at' => '2026-12-01T16:30'])->assertRedirect();
    expect($rec->fresh()->clock_in_at->setTimezone('Asia/Jakarta')->format('H:i'))->toBe('07:50');
    $this->actingAs($this->owner)->put("/attendances/{$rec->id}", ['clock_in_at' => '2026-12-01T17:00', 'clock_out_at' => '2026-12-01T16:30'])->assertSessionHasErrors('clock_out_at');

    $csv = $this->actingAs($this->owner)->get('/reports/attendance/export?month=2026-12&week=1');
    $csv->assertOk()->assertDownload('attendance-2026-12-01_2026-12-07.csv');
    $text = $csv->streamedContent();
    expect($text)->toContain('"Ana A",Kasir,2026-12-01,"On time",08:00–16:00,07:50,16:30,520')->not->toContain('6281234567890')->not->toContain('0812');
    $mine = $this->actingAs($this->owner)->get("/reports/attendance/export?month=2026-12&open={$a->id}")->streamedContent();
    expect(substr_count($mine, "\n"))->toBe(32)->and($mine)->not->toContain('Boss Owner');
    $one = $this->actingAs($this->owner)->get("/reports/attendance/export?month=2026-12&week=1&staff={$a->id}")->streamedContent();
    expect($one)->not->toContain('Boss Owner');
});
