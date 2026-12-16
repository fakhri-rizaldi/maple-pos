<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clock in/out records, the schedule resolved for a business day, and the derived day status.
 *
 * Rules (owner decisions 2026-12-15):
 * - A record belongs to the business day of its clock-in (BusinessDay, 04:00 cutoff); the schedule is resolved for THAT day, with its
 *   one-day change on top, and snapshotted on the record. Scheduled times on a business day D are clock times of D, except a time earlier
 *   than the cutoff, which is the calendar day after (business day D runs from D 04:00 to D+1 04:00); an end at or before the start is the next day.
 * - Absent is never stored: it is derived when reading (scheduled working day, no record, business day over).
 * - Auto-close ("No clock-out") needs the business day to be over AND the scheduled end to have passed, so a night shift that
 *   runs past the cutoff is not closed while the person works. It closes at the scheduled end (never before the clock-in); a record with
 *   no schedule (Extra) closes at its clock-in time = 0 hours. Idempotent; runs from `attendance:auto-close` and lazily before every clock-in and read.
 */
class AttendanceService
{
    public const OVERTIME_MINUTES = 15;

    /** An arrival up to this long before the NEXT business day's shift start counts for that day (03:50 for a 04:00 shift). */
    public const EARLY_MINUTES = 120;

    public const KINDS = ['usual', 'hours', 'off', 'leave', 'swap'];

    private const TZ = 'Asia/Jakarta';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    private static function at(?CarbonInterface $at): CarbonImmutable
    {
        return $at ? CarbonImmutable::instance($at)->setTimezone(self::TZ) : self::now();
    }

    // ---- clock in / out ----------------------------------------------------------------------------------------------------

    /** Clocks the user in; with a record already open, that one is handed back (two taps, two devices, cash shift open). */
    public static function clockIn(User $user, ?CarbonInterface $at = null): Attendance
    {
        $now = self::at($at);
        self::autoClose($now, $user->id);
        if ($open = self::openFor($user)) {
            return $open;
        }

        $user->loadMissing('schedules');
        [$date, $sched] = self::landingDay($user, $now);
        $working = isset($sched['start']);
        $first = ! Attendance::where('user_id', $user->id)->where('business_date', $date->toDateString())->exists(); // later records are breaks, not arrivals
        try {
            // Nested transaction = savepoint, so a lost race does not poison an outer transaction (cash shift open).
            $record = DB::transaction(fn () => Attendance::forceCreate([
                'user_id' => $user->id, 'business_date' => $date->toDateString(), 'clock_in_at' => $now,
                'scheduled_start' => $working ? $sched['start'] : null, 'scheduled_end' => $working ? $sched['end'] : null,
                'kind' => $working ? 'regular' : 'extra',
            ]));
            // The first record of the day for a scheduled person arriving past the threshold; Extra days (no schedule) are never late.
            $working && $first && Notify::safely(function () use ($user, $date, $sched, $now) {
                $mins = intdiv($now->getTimestamp() - self::startDt($date, $sched['start'])->getTimestamp(), 60);
                $mins > (int) Setting::get('attendance_late_minutes') && self::announce($user, $date, 'is late', "Clocked in $mins min after the {$sched['start']} start");
            });

            return $record;
        } catch (UniqueConstraintViolationException $e) {
            return self::openFor($user) ?? throw $e;
        }
    }

    /**
     * Late (clock-in, or still not in after the threshold) is told once per person and day; so is absent, with its own key, because
     * "not in yet" turning into "absent" is news (ruling L).
     */
    public static function announce(User $user, CarbonImmutable $date, string $what, string $detail): void
    {
        $key = ($what === 'was absent' ? 'absent' : 'staff').":{$user->id}:{$date->toDateString()}";
        $week = intdiv($date->day - 1, 7) + 1;
        Notify::event('staff_late_absent', ['title' => "{$user->name} $what", 'detail' => $detail, 'subject' => $key,
            'action' => ['label' => 'View attendance', 'url' => "/reports/attendance?month={$date->format('Y-m')}&week=$week&open={$user->id}"]], $key);
    }

    /** Closes the user's open record; null when none is open (a double tap is harmless). */
    public static function clockOut(User $user, ?CarbonInterface $at = null): ?Attendance
    {
        $now = self::at($at);
        self::autoClose($now, $user->id);
        $open = self::openFor($user);
        if (! $open) {
            return null;
        }
        Attendance::whereKey($open->id)->whereNull('clock_out_at')->update(['clock_out_at' => $now->max($open->clock_in_at)]);

        return $open->fresh();
    }

    public static function openFor(User $user): ?Attendance
    {
        return Attendance::where('user_id', $user->id)->whereNull('clock_out_at')->first();
    }

    /** Ids of the users clocked in right now (closes what is overdue first). */
    public static function openUserIds(?CarbonInterface $at = null): array
    {
        self::autoClose($at);

        return Attendance::whereNull('clock_out_at')->pluck('user_id')->all();
    }

    /** What the sidebar needs about the signed-in user, in one query: their open record (closing it if overdue) and whether their cash shift is open. */
    public static function own(User $user): array
    {
        $row = DB::selectOne(
            'select a.*, exists(select 1 from shifts where closed_at is null and opened_by = ?) as cash_shift_open from (select 1) d left join attendances a on a.user_id = ? and a.clock_out_at is null',
            [$user->id, $user->id],
        );
        $a = $row->id ? Attendance::hydrate([(array) $row])->first() : null;
        if ($a && self::closeAt($a, self::now())) {
            self::autoClose(null, $user->id);
            $a = null;
        }

        return ['open' => (bool) $a, 'since' => $a?->clock_in_at->setTimezone(self::TZ)->format('H:i'), 'cash_shift_open' => (bool) $row->cash_shift_open];
    }

    // ---- auto-close ----------------------------------------------------------------------------------------------------------

    /** Closes every open record that is overdue; returns how many. Running it again changes nothing. */
    public static function autoClose(?CarbonInterface $at = null, ?int $userId = null): int
    {
        $now = self::at($at);
        $closed = 0;
        foreach (Attendance::whereNull('clock_out_at')->when($userId, fn ($q) => $q->where('user_id', $userId))->get() as $a) {
            if (! self::closeAt($a, $now)) {
                continue; // nothing overdue: no lock, no write
            }
            // Re-read under a lock: an Owner fix-up may have moved the clock-in since the list above was read.
            $closed += DB::transaction(function () use ($a, $now) {
                $fresh = Attendance::whereKey($a->id)->whereNull('clock_out_at')->lockForUpdate()->first();
                $out = $fresh ? self::closeAt($fresh, $now) : null;

                return $out ? Attendance::whereKey($fresh->id)->update(['clock_out_at' => $out, 'auto_closed' => true]) : 0;
            });
        }

        return $closed;
    }

    /** When an open record is to be closed, or null when it must stay open at $now. */
    public static function closeAt(Attendance $a, CarbonImmutable $now): ?CarbonImmutable
    {
        $date = self::day($a->business_date);
        if ($now < self::dayEnd($date)) {
            return null;
        }
        if (! $a->scheduled_start) {
            return CarbonImmutable::instance($a->clock_in_at); // Extra: 0 hours
        }
        $end = self::endDt($date, $a->scheduled_start, $a->scheduled_end);

        return $now < $end ? null : $end->max($a->clock_in_at);
    }

    // ---- schedule for a business day -----------------------------------------------------------------------------------------

    /**
     * The schedule in force for a user on a business day, one-day change included:
     * null (none) | ['off' => true] | ['leave' => true] | ['start','end'], plus 'change' => hours|off|leave|swap when a change decided it.
     * $changes is the index from changes(); $user->schedules must be loaded.
     */
    public static function scheduleFor(User $user, CarbonImmutable $date, Collection $changes): ?array
    {
        $c = $changes->get($user->id.'|'.$date->toDateString());

        return match ($c?->kind) {
            null => $user->scheduleOn($date),
            'off' => ['off' => true, 'change' => 'off'],
            'leave' => ['leave' => true, 'change' => 'leave'],
            default => ['start' => $c->start, 'end' => $c->end, 'change' => $c->kind],
        };
    }

    /** One-day changes of the given users between two business dates, keyed "userId|Y-m-d" (one query). */
    public static function changes(iterable $userIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return AttendanceDayChange::whereIn('user_id', collect($userIds))->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
            ->keyBy(fn ($c) => $c->user_id.'|'.$c->date->toDateString());
    }

    /** The business day a clock-in at $now counts for, with its schedule: normally BusinessDay::date($now); see EARLY_MINUTES. */
    private static function landingDay(User $user, CarbonImmutable $now): array
    {
        $today = BusinessDay::date($now);
        $next = $today->addDay();
        $changes = self::changes([$user->id], $today, $next);
        $s0 = self::scheduleFor($user, $today, $changes);
        $s1 = self::scheduleFor($user, $next, $changes);

        $covers = isset($s0['start']) && self::startDt($today, $s0['start']) <= $now && $now < self::endDt($today, $s0['start'], $s0['end']);
        if (! $covers && isset($s1['start'])) {
            $lead = self::startDt($next, $s1['start'])->getTimestamp() - $now->getTimestamp();
            if ($lead > 0 && $lead <= self::EARLY_MINUTES * 60) {
                return [$next, $s1];
            }
        }

        return [$today, $s0];
    }

    // ---- day status ----------------------------------------------------------------------------------------------------------

    /** Status of one user on one business day. For many users or days use dayStatuses (same result, no per-user queries). */
    public static function dayStatus(User $user, CarbonImmutable $date, ?CarbonInterface $at = null): array
    {
        return self::dayStatuses(new EloquentCollection([$user]), $date, $date, $at)[$user->id][$date->toDateString()];
    }

    /**
     * Statuses for many users over a range of business dates: [userId][Y-m-d] => day, in four queries however many users and days
     * (closing what is overdue, schedules, records, changes). Each day:
     *   date, status (on_time|late|absent|leave|off|extra|upcoming|none), scheduled ({start,end}|null, the record's snapshot when there is one),
     *   change (hours|off|leave|swap|null), in, out (CarbonImmutable|null; out is null while open), open, auto_closed, late_minutes,
     *   worked_minutes (an open record counts up to now), scheduled_minutes, overtime_minutes (0 unless over OVERTIME_MINUTES and closed),
     *   records: [{id, in, out, auto_closed}].
     * 'late' with no `in` = not clocked in yet, past the threshold (provisional; becomes 'absent' when the business day ends). 'none' = no
     * schedule and no record (shown as "—").
     *
     * @param  EloquentCollection<int, User>  $users
     */
    public static function dayStatuses(EloquentCollection $users, CarbonImmutable $from, CarbonImmutable $to, ?CarbonInterface $at = null): array
    {
        $now = self::at($at);
        self::autoClose($now);
        $users->loadMissing('schedules');
        $records = Attendance::whereIn('user_id', $users->pluck('id'))->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('clock_in_at')->get()->groupBy(fn ($a) => $a->user_id.'|'.$a->business_date->toDateString());
        $changes = self::changes($users->pluck('id'), $from, $to);
        $threshold = (int) Setting::get('attendance_late_minutes');

        $out = [];
        foreach ($users as $user) {
            for ($d = $from; $d <= $to; $d = $d->addDay()) {
                $out[$user->id][$d->toDateString()] = self::status($d, self::scheduleFor($user, $d, $changes), $records->get($user->id.'|'.$d->toDateString(), collect()), $now, $threshold);
            }
        }

        return $out;
    }

    private static function status(CarbonImmutable $d, ?array $sched, Collection $recs, CarbonImmutable $now, int $threshold): array
    {
        $first = $recs->first();
        $plan = $first ? ($first->scheduled_start ? ['start' => $first->scheduled_start, 'end' => $first->scheduled_end] : null) : (isset($sched['start']) ? ['start' => $sched['start'], 'end' => $sched['end']] : null);
        $start = $plan ? self::startDt($d, $plan['start']) : null;
        $open = $recs->contains(fn ($a) => $a->clock_out_at === null);
        $worked = (int) $recs->sum(fn ($a) => max(0, intdiv(CarbonImmutable::instance($a->clock_out_at ?? $now)->getTimestamp() - $a->clock_in_at->getTimestamp(), 60)));
        $scheduled = $plan ? intdiv(self::endDt($d, $plan['start'], $plan['end'])->getTimestamp() - $start->getTimestamp(), 60) : 0;
        $late = 0;

        if ($first) {
            if ($first->kind === 'extra') {
                $status = 'extra';
            } else {
                $secs = $first->clock_in_at->getTimestamp() - $start->getTimestamp();
                $late = max(0, intdiv($secs, 60));
                $status = $secs > $threshold * 60 ? 'late' : 'on_time';
            }
        } elseif (isset($sched['leave'])) {
            $status = 'leave';
        } elseif (isset($sched['off'])) {
            $status = 'off';
        } elseif (! $plan) {
            $status = 'none';
        } elseif ($now >= self::dayEnd($d)) {
            $status = 'absent';
        } elseif ($now->getTimestamp() - $start->getTimestamp() > $threshold * 60) {
            $status = 'late';
            $late = intdiv($now->getTimestamp() - $start->getTimestamp(), 60);
        } else {
            $status = 'upcoming';
        }

        return [
            'date' => $d->toDateString(), 'status' => $status, 'scheduled' => $plan, 'change' => $sched['change'] ?? null,
            'in' => $first ? CarbonImmutable::instance($first->clock_in_at)->setTimezone(self::TZ) : null,
            'out' => $recs->isNotEmpty() && ! $open ? CarbonImmutable::instance($recs->last()->clock_out_at)->setTimezone(self::TZ) : null,
            'open' => $open, 'auto_closed' => $recs->contains('auto_closed', true), 'late_minutes' => $late,
            'worked_minutes' => $worked, 'scheduled_minutes' => $scheduled,
            'overtime_minutes' => $first && ! $open && $first->kind === 'regular' && $worked - $scheduled > self::OVERTIME_MINUTES ? $worked - $scheduled : 0,
            'records' => $recs->map(fn ($a) => ['id' => $a->id, 'in' => $a->clock_in_at, 'out' => $a->clock_out_at, 'auto_closed' => $a->auto_closed])->values()->all(),
        ];
    }

    /** Active users who were scheduled to work a finished business day and never clocked in. */
    public static function absentOn(CarbonImmutable $date, ?CarbonInterface $at = null): Collection
    {
        $users = User::where('is_active', true)->get();
        $days = self::dayStatuses($users, $date, $date, $at);

        return $users->filter(fn ($u) => $days[$u->id][$date->toDateString()]['status'] === 'absent')->values();
    }

    // ---- Owner: one-day changes ----------------------------------------------------------------------------------------------

    /**
     * Changes one day for a user (permission staff.shifts is checked by the caller): usual (undo), hours (start+end), off, leave, or swap
     * with $with, who must both be working that day; the swap rewrites both people in one transaction. Audited with old and new values.
     * Existing swaps of both people (and their partners) are released first, so the new hours come from what is left.
     * Past days are allowed (sick leave recorded afterwards), but records keep their snapshot: a past change only affects a day without a record.
     */
    public static function changeDay(User $user, CarbonImmutable $date, string $kind, ?string $start = null, ?string $end = null, ?string $reason = null, ?User $with = null): void
    {
        $date = self::day($date);
        $d = $date->toDateString();
        $time = fn (?string $t) => $t !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
        if (! in_array($kind, self::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Choose what to change']);
        }
        if ($kind === 'hours' && (! $time($start) || ! $time($end) || $start === $end)) {
            throw ValidationException::withMessages(['start' => 'Enter a start and an end time']);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['user' => 'This staff member is inactive']);
        }
        if ($kind === 'swap' && (! $with || $with->is($user) || ! $with->is_active)) {
            throw ValidationException::withMessages(['swap_with' => 'Choose another active staff member']);
        }
        $reason = trim((string) $reason) ?: null;

        DB::transaction(function () use ($user, $date, $d, $kind, $start, $end, $reason, $with) {
            $touched = [$user->id, $with?->id]; // whose records of the day follow the new hours (a released swap partner too)
            $users = collect([$user, $with])->filter()->each->loadMissing('schedules');
            // Both people's rows for the day are locked; undoing or replacing a swap also frees its partner.
            $existing = AttendanceDayChange::whereIn('user_id', $users->pluck('id'))->where('date', $d)->lockForUpdate()->get();
            $own = $existing->firstWhere('user_id', $user->id);
            $release = function (AttendanceDayChange $c) use ($d, &$touched) {
                $c->kind === 'swap' && ($touched[] = $c->swap_user_id) && AttendanceDayChange::where('user_id', $c->swap_user_id)->where('date', $d)->where('swap_user_id', $c->user_id)->delete();
            };
            $row = function (User $u, string $k, ?string $s, ?string $e, ?User $partner, ?AttendanceDayChange $old) use ($d, $reason) {
                $new = AttendanceDayChange::updateOrCreate(['user_id' => $u->id, 'date' => $d], ['kind' => $k, 'start' => $s, 'end' => $e, 'swap_user_id' => $partner?->id, 'reason' => $reason, 'created_by' => auth()->id()]);
                Audit::log('attendance.day_changed', $new, ['user_id' => $u->id, 'date' => $d, 'old' => $old ? $old->only('kind', 'start', 'end') : ['kind' => 'usual'], 'new' => $new->only('kind', 'start', 'end', 'swap_user_id'), 'reason' => $reason]);
            };

            if ($kind === 'usual') {
                if ($own) {
                    $release($own);
                    $own->delete();
                    Audit::log('attendance.day_changed', $own, ['user_id' => $user->id, 'date' => $d, 'old' => $own->only('kind', 'start', 'end'), 'new' => ['kind' => 'usual'], 'reason' => $reason]);
                }
                self::resnapshot($touched, $date);

                return;
            }
            $own && $release($own);
            if ($kind === 'swap') {
                $theirs = $existing->firstWhere('user_id', $with->id);
                $theirs && $release($theirs);
                // Drop both old swap rows, so neither side reads its previous swap's hours.
                $own?->kind === 'swap' && $own->delete();
                $theirs?->kind === 'swap' && $theirs->delete();
                $changes = self::changes($users->pluck('id'), $date, $date);
                [$a, $b] = [self::scheduleFor($user, $date, $changes), self::scheduleFor($with, $date, $changes)];
                if (! isset($a['start']) || ! isset($b['start'])) {
                    throw ValidationException::withMessages(['swap_with' => 'Both people must be scheduled to work that day']);
                }
                $row($user, 'swap', $b['start'], $b['end'], $with, $own);
                $row($with, 'swap', $a['start'], $a['end'], $user, $theirs);
                self::resnapshot($touched, $date);

                return;
            }
            $row($user, $kind, $kind === 'hours' ? $start : null, $kind === 'hours' ? $end : null, null, $own);
            self::resnapshot($touched, $date);
        });
    }

    /**
     * A one-day change saved after the person already clocked in counts for that day (ruling M): the records of the day take the schedule now in
     * force (and become regular or extra with it), so Late, Hours and Overtime follow. Day off and leave leave records alone. Audited per record.
     */
    private static function resnapshot(array $userIds, CarbonImmutable $date): void
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        $changes = self::changes($ids, $date, $date);
        foreach (User::whereIn('id', $ids)->get() as $u) {
            $u->loadMissing('schedules');
            $sched = self::scheduleFor($u, $date, $changes);
            if (in_array($sched['change'] ?? null, ['off', 'leave'], true)) {
                continue;
            }
            $working = isset($sched['start']);
            $new = ['scheduled_start' => $working ? $sched['start'] : null, 'scheduled_end' => $working ? $sched['end'] : null, 'kind' => $working ? 'regular' : 'extra'];
            foreach (Attendance::where('user_id', $u->id)->where('business_date', $date->toDateString())->lockForUpdate()->get() as $a) {
                $old = $a->only('scheduled_start', 'scheduled_end', 'kind');
                if ($old === $new) {
                    continue;
                }
                $a->forceFill($new)->save();
                Audit::log('attendance.rescheduled', $a, ['user_id' => $u->id, 'date' => $date->toDateString(), 'old' => $old, 'new' => $new]);
            }
        }
    }

    // ---- Owner: fix In/Out ---------------------------------------------------------------------------------------------------

    /** Sets a record's times (permission staff.shifts is checked by the caller). The record stays on its business day. Audited with old and new values. */
    public static function fix(Attendance $record, CarbonImmutable $in, ?CarbonImmutable $out, ?CarbonInterface $at = null): Attendance
    {
        $now = self::at($at);
        $in = $in->setTimezone(self::TZ);
        $out = $out?->setTimezone(self::TZ);

        return DB::transaction(function () use ($record, $in, $out, $now) {
            $a = Attendance::lockForUpdate()->findOrFail($record->id);
            Attendance::where('user_id', $a->user_id)->lockForUpdate()->get();
            if ($out === null && $a->clock_out_at !== null) {
                throw ValidationException::withMessages(['clock_out_at' => 'Enter a clock-out time']);
            }
            self::assertTimes($a, $a->user_id, $in, $out, $now);
            $old = ['clock_in_at' => $a->clock_in_at->toIso8601String(), 'clock_out_at' => $a->clock_out_at?->toIso8601String(), 'auto_closed' => $a->auto_closed];
            $a->forceFill(['clock_in_at' => $in, 'clock_out_at' => $out, 'auto_closed' => $out ? false : $a->auto_closed])->save();
            Audit::log('attendance.fixed', $a, ['user_id' => $a->user_id, 'old' => $old, 'new' => ['clock_in_at' => $in->toIso8601String(), 'clock_out_at' => $out?->toIso8601String(), 'auto_closed' => $a->auto_closed]]);

            return $a;
        });
    }

    /** Adds a record nobody made (someone forgot to clock in); permission staff.shifts is checked by the caller. Same checks and audit as fix(); the day's schedule is snapshotted, nobody is told "late". */
    public static function add(User $user, CarbonImmutable $in, ?CarbonImmutable $out, ?CarbonInterface $at = null): Attendance
    {
        $now = self::at($at);
        $in = $in->setTimezone(self::TZ);
        $out = $out?->setTimezone(self::TZ);
        if (! $user->is_active) {
            throw ValidationException::withMessages(['user_id' => 'This staff member is inactive']);
        }

        return DB::transaction(function () use ($user, $in, $out, $now) {
            User::whereKey($user->id)->lockForUpdate()->first(); // serialises two adds for one person, which the overlap check below relies on
            self::autoClose($now, $user->id);
            self::assertTimes(null, $user->id, $in, $out, $now);
            $user->loadMissing('schedules');
            [$date, $sched] = self::landingDay($user, $in);
            $working = isset($sched['start']);
            $a = Attendance::forceCreate([
                'user_id' => $user->id, 'business_date' => $date->toDateString(), 'clock_in_at' => $in, 'clock_out_at' => $out,
                'scheduled_start' => $working ? $sched['start'] : null, 'scheduled_end' => $working ? $sched['end'] : null, 'kind' => $working ? 'regular' : 'extra',
            ]);
            Audit::log('attendance.added', $a, ['user_id' => $user->id, 'new' => ['clock_in_at' => $in->toIso8601String(), 'clock_out_at' => $out?->toIso8601String()]]);
            self::autoClose($now, $user->id); // an open record for a day already over closes now, as a forgotten clock-out would

            return $a->refresh();
        });
    }

    /** The checks fix() and add() share: not in the future, out after in, no overlap with another record of the person. */
    private static function assertTimes(?Attendance $existing, int $userId, CarbonImmutable $in, ?CarbonImmutable $out, CarbonImmutable $now): void
    {
        if ($in > $now) {
            throw ValidationException::withMessages(['clock_in_at' => 'Clock-in cannot be in the future']);
        }
        if ($out && ($out > $now || $out <= $in)) {
            throw ValidationException::withMessages(['clock_out_at' => $out > $now ? 'Clock-out cannot be in the future' : 'Clock-out must be after clock-in']);
        }
        $overlap = Attendance::where('user_id', $userId)->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
            ->when($out, fn ($q) => $q->where('clock_in_at', '<', $out))
            ->where(fn ($q) => $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $in))->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['clock_in_at' => 'These times overlap another record of this person']);
        }
    }

    // ---- time helpers --------------------------------------------------------------------------------------------------------

    private static function day(CarbonInterface $d): CarbonImmutable
    {
        return CarbonImmutable::parse($d->toDateString(), self::TZ);
    }

    private static function cutoff(): string
    {
        return Setting::get('business_day_start');
    }

    private static function dayEnd(CarbonImmutable $d): CarbonImmutable
    {
        return self::startDt($d->addDay(), self::cutoff(), false);
    }

    /** Clock time $hm on business day $d (before the cutoff = after midnight, so the next calendar day). */
    private static function startDt(CarbonImmutable $d, string $hm, bool $shift = true): CarbonImmutable
    {
        $t = $d->setTimeFromTimeString($hm);

        return $shift && $hm < self::cutoff() ? $t->addDay() : $t;
    }

    private static function endDt(CarbonImmutable $d, string $start, string $end): CarbonImmutable
    {
        $s = self::startDt($d, $start);
        $e = $s->setTimeFromTimeString($end);

        return $e <= $s ? $e->addDay() : $e;
    }
}
