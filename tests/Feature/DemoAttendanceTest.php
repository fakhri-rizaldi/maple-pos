<?php

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\User;
use App\Models\UserSchedule;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-16 18:30', 'Asia/Jakarta'));
    $this->host = parse_url(config('app.url'), PHP_URL_HOST);
    $this->demo = fn (array $o = [], ?string $answer = null) => $this->artisan('maple:demo-attendance', $o)->expectsQuestion("Type {$this->host} to continue", $answer ?? $this->host);
    $this->staff = User::whereDoesntHave('roles', fn ($q) => $q->where('name', 'Owner'))->where('is_active', true)->orderBy('id')->get();
    $this->rows = fn () => collect(['attendances', 'attendance_day_changes', 'user_schedules', 'users', 'shifts', 'orders', 'notifications'])->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
});

afterEach(fn () => Carbon::setTestNow());

it('fills the month for the existing staff, with a mix of days, and the Attendance page shows it', function () {
    ($this->demo)()->assertSuccessful();

    $owner = User::role('Owner')->first();
    expect(Attendance::where('user_id', $owner->id)->count())->toBe(0)
        ->and(Attendance::distinct()->count('user_id'))->toBe($this->staff->count())
        ->and(Attendance::where('clock_in_at', '>', now())->orWhere('clock_out_at', '>', now())->count())->toBe(0)
        ->and(Attendance::whereNull('clock_out_at')->where('business_date', '<', '2026-12-16')->count())->toBe(0)
        ->and(Attendance::whereNull('clock_out_at')->count())->toBeGreaterThan(0) // some are on shift right now
        ->and(DB::table('notifications')->count())->toBe(0);

    $days = AttendanceService::dayStatuses(User::with('schedules')->whereKey($this->staff->modelKeys())->get(), CarbonImmutable::parse('2026-12-01', 'Asia/Jakarta'), CarbonImmutable::parse('2026-12-16', 'Asia/Jakarta'));
    $seen = collect($days)->flatMap(fn ($d) => array_column($d, 'status'))->countBy();
    expect($seen['on_time'])->toBeGreaterThan(40)->and($seen)->toHaveKeys(['late', 'off'])->and($seen->get('none', 0))->toBe(0)->and($seen->get('extra', 0))->toBe(0);

    $this->actingAs($owner)->get('/reports/attendance')->assertOk()->assertInertia(fn (Assert $p) => $p->component('reports/attendance'));
});

it('keeps real records, leave and schedules, and running it again adds nothing', function () {
    [$a, $b] = $this->staff;
    UserSchedule::create(['user_id' => $a->id, 'effective_from' => '2026-12-10', 'start' => '09:00', 'end' => '17:00', 'days_off' => [7]]);
    Attendance::forceCreate(['user_id' => $a->id, 'business_date' => '2026-12-14', 'clock_in_at' => '2026-12-14 10:00:00', 'clock_out_at' => '2026-12-14 12:00:00', 'kind' => 'regular', 'scheduled_start' => '09:00', 'scheduled_end' => '17:00']);
    AttendanceDayChange::create(['user_id' => $a->id, 'date' => '2026-12-11', 'kind' => 'off']);
    AttendanceService::clockIn($b); // clocked in for real, just now
    $before = ($this->rows)();

    ($this->demo)()->assertSuccessful();

    $after = ($this->rows)();
    foreach ($before as $table => $rows) {
        foreach ($rows as $row) {
            expect($after[$table])->toContain($row);
        }
    }
    expect(Attendance::where('user_id', $a->id)->where('business_date', '2026-12-14')->count())->toBe(1)
        ->and(Attendance::where('user_id', $a->id)->where('business_date', '2026-12-11')->count())->toBe(0)
        ->and(Attendance::where('user_id', $b->id)->whereNull('clock_out_at')->count())->toBe(1)
        ->and(User::find($a->id)->scheduleOn(CarbonImmutable::parse('2026-12-02', 'Asia/Jakarta')))->toBe(['start' => '09:00', 'end' => '17:00']);

    ($this->demo)()->assertSuccessful();
    expect(($this->rows)())->toEqual($after);

    // --remove takes back exactly what was added.
    ($this->demo)(['--remove' => true])->assertSuccessful();
    expect(($this->rows)())->toEqual($before);
});

it('changes nothing without the typed confirmation', function () {
    $before = ($this->rows)();
    ($this->demo)([], 'yes')->assertFailed();
    expect(($this->rows)())->toEqual($before);
});

it('lives together with the demo sales of today', function () {
    ($this->demo)()->assertSuccessful();
    $before = Attendance::orderBy('id')->get()->toArray();
    $this->artisan('maple:demo-today')->expectsQuestion("Type {$this->host} to delete them and fill today with demo sales", $this->host)->assertSuccessful();

    expect(Attendance::orderBy('id')->get()->toArray())->toEqual($before);
});
