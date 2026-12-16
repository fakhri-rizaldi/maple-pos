<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\AuditLog;
use App\Models\ParameterValue;
use App\Models\User;
use App\Models\UserSchedule;
use App\Services\AttendanceService;
use App\Services\Audit;
use App\Services\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A believable month of attendance for the staff that exist, for demos: mostly on time, now and then late, absent, on leave or overtime.
 * Only fills days that have nothing yet; what was recorded by hand stays. Everything it adds is listed in the audit log, so remove() takes back exactly that.
 * Run via `php artisan maple:demo-attendance`.
 */
class DemoAttendanceSeeder extends Seeder
{
    private const AUDIT = 'attendance.demo_seeded';

    /** @return array{staff: int, days: int, schedules: int} */
    public function run(): array
    {
        return DB::transaction(function () {
            $now = CarbonImmutable::now('Asia/Jakarta');
            $today = BusinessDay::date();
            $from = $today->startOfMonth()->subWeek(); // the week before too: the first week's cards compare with it
            $staff = User::where('is_active', true)->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Owner'))->with('schedules')->orderBy('id')->get();
            $made = ['attendances' => [], 'schedules' => [], 'changes' => []];
            $shifts = collect(ParameterValue::options('shift_template'))->map(fn ($s) => preg_match('/^(\d{2}:\d{2})\D+(\d{2}:\d{2})$/', $s, $m) ? [$m[1], $m[2]] : null)->filter()->values();
            $shifts = $shifts->isEmpty() ? collect([['08:00', '16:00'], ['12:00', '20:00'], ['16:00', '23:00']]) : $shifts;

            foreach ($staff as $n => $u) {
                // Late and absent need a schedule: one for people without any, and for the weeks before the first one of the others.
                if (! $u->scheduleRowOn($from)) {
                    $first = $u->schedules->sortBy(fn ($s) => $s->effective_from->toDateString())->first();
                    [$start, $end] = $first?->start ? [$first->start, $first->end] : $shifts[$n % $shifts->count()];
                    $made['schedules'][] = UserSchedule::create(['user_id' => $u->id, 'effective_from' => $from->toDateString(), 'start' => $start, 'end' => $end, 'days_off' => $first?->start ? $first->days_off : [$n % 7 + 1]])->id;
                    $u->load('schedules');
                }
            }
            $changes = AttendanceService::changes($staff->pluck('id'), $from, $today);
            $taken = Attendance::whereIn('user_id', $staff->pluck('id'))->where('business_date', '>=', $from->toDateString())->get(['user_id', 'business_date'])->map(fn ($a) => $a->user_id.$a->business_date->toDateString())->flip();
            $changed = AttendanceDayChange::whereIn('user_id', $staff->pluck('id'))->where('date', '>=', $from->toDateString())->get()->map(fn ($c) => $c->user_id.$c->date->toDateString())->flip();
            $open = Attendance::whereNull('clock_out_at')->pluck('user_id')->flip();

            foreach ($staff as $u) {
                for ($d = $from; $d <= $today; $d = $d->addDay()) {
                    $key = $u->id.$d->toDateString();
                    $s = AttendanceService::scheduleFor($u, $d, $changes);
                    if (isset($taken[$key]) || isset($changed[$key]) || ! isset($s['start'])) {
                        continue;
                    }
                    $start = CarbonImmutable::parse("{$d->toDateString()} {$s['start']}", 'Asia/Jakarta');
                    $end = CarbonImmutable::parse("{$d->toDateString()} {$s['end']}", 'Asia/Jakarta');
                    $end = $end <= $start ? $end->addDay() : $end;
                    $isToday = $d->isSameDay($today);
                    $roll = crc32("maple-$key") % 100; // fixed per person and day: the same month on every run
                    $minute = intdiv(crc32("minute-$key"), 7) % 60;
                    if (! $isToday && $roll < 3) {
                        continue; // absent
                    }
                    if (! $isToday && $roll < 6) {
                        $made['changes'][] = AttendanceDayChange::create(['user_id' => $u->id, 'date' => $d->toDateString(), 'kind' => 'leave', 'reason' => $roll % 2 ? 'Sick' : 'Family matters'])->id;

                        continue;
                    }
                    // Odd seconds: a demo cash shift opens on the full minute, and its own attendance is recognised by that.
                    $in = ($roll < 16 ? $start->addMinutes(6 + $minute % 20) : $start->subMinutes(1 + $minute % 9))->addSeconds(17);
                    $out = ($roll >= 90 ? $end->addMinutes(20 + $minute % 35) : $end->addMinutes($minute % 8))->addSeconds(29);
                    if ($in > $now) {
                        continue;
                    }
                    $out = $out > $now ? null : $out;
                    if ($out === null && (! $isToday || isset($open[$u->id]))) {
                        continue;
                    }
                    $made['attendances'][] = Attendance::forceCreate(['user_id' => $u->id, 'business_date' => $d->toDateString(), 'clock_in_at' => $in, 'clock_out_at' => $out,
                        'scheduled_start' => $s['start'], 'scheduled_end' => $s['end'], 'kind' => 'regular'])->id;
                }
            }
            array_filter($made) && Audit::log(self::AUDIT, null, $made);

            return ['staff' => $staff->count(), 'days' => count($made['attendances']), 'schedules' => count($made['schedules'])];
        });
    }

    /** Takes back everything run() added, and nothing else. */
    public function remove(): int
    {
        return DB::transaction(function () {
            $logs = AuditLog::where('action', self::AUDIT)->get();
            $ids = fn (string $k) => $logs->flatMap(fn ($l) => $l->data[$k] ?? [])->all();
            $n = Attendance::whereKey($ids('attendances'))->delete();
            AttendanceDayChange::whereKey($ids('changes'))->delete();
            UserSchedule::whereKey($ids('schedules'))->delete();
            AuditLog::whereKey($logs->modelKeys())->delete();

            return $n;
        });
    }
}
