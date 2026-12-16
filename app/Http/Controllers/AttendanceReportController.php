<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\BusinessDay;
use App\Services\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports > Attendance. Every status, hour and late count comes from AttendanceService::dayStatuses (four queries for the whole month and
 * all staff); this class only picks the week, adds up and words the cards. Route middleware: staff.attendance (export also reports.export,
 * changing a day staff.shifts). The month, week, staff filter, open staff sheet and open dialog all live in the query string.
 */
class AttendanceReportController extends Controller
{
    private const TZ = 'Asia/Jakarta';

    private const WEEKDAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /** The query keys that make up the view, carried through the change-shift redirect. */
    private const VIEW_KEYS = ['month', 'week', 'staff', 'open', 'dweek'];

    /** Month, weeks and the people and statuses in them (shared by the page and the CSV export). */
    private function load(Request $request): array
    {
        $q = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'week' => ['nullable', 'integer', 'between:1,5'],
            'staff' => ['nullable', 'integer'],
            'open' => ['nullable', 'integer'],
            'dweek' => ['nullable', 'integer', 'between:1,5'],
            'change' => ['nullable', 'regex:/^\d+_\d{4}-\d{2}-\d{2}$/'],
        ]);
        $now = AttendanceService::now();
        $today = BusinessDay::date($now);
        $thisMonth = $today->startOfMonth();
        // A month after the current one has nothing in it: fall back to the current month.
        $month = isset($q['month']) ? CarbonImmutable::parse($q['month'].'-01', self::TZ) : $thisMonth;
        $month = $month > $thisMonth ? $thisMonth : $month;
        $monthEnd = $month->endOfMonth()->startOfDay();

        // 1–7, 8–14, 15–21, 22–28, 29–end.
        $weeks = [];
        for ($n = 1; $month->addDays(7 * ($n - 1)) <= $monthEnd; $n++) {
            $from = $month->addDays(7 * ($n - 1));
            $weeks[$n] = ['n' => $n, 'from' => $from, 'to' => $from->addDays(6)->min($monthEnd)];
        }
        $inMonth = $today->isSameMonth($month);
        $week = min((int) ($q['week'] ?? ($inMonth ? intdiv($today->day - 1, 7) + 1 : 1)), count($weeks));
        $dweek = min((int) ($q['dweek'] ?? $week), count($weeks));

        // Active staff, plus anyone inactive who has records in the month.
        $recorded = Attendance::whereBetween('business_date', [$month->toDateString(), $monthEnd->toDateString()])->select('user_id');
        $users = User::with(['roles', 'schedules'])->where(fn ($w) => $w->where('is_active', true)->orWhereIn('id', $recorded))->orderBy('id')->get();

        // The previous period of the shown week may lie in the previous month, so the range starts there.
        $len = (int) $weeks[$week]['from']->diffInDays($weeks[$week]['to']) + 1;
        $rangeFrom = $month->min($weeks[$week]['from']->subDays($len));
        $days = $this->hideAfterDeactivation($users, AttendanceService::dayStatuses($users, $rangeFrom, $monthEnd, $now));

        return compact('q', 'now', 'today', 'month', 'monthEnd', 'weeks', 'week', 'dweek', 'users', 'days', 'len');
    }

    /** A person who was switched off is not Absent (or Late, Off ...) on the days after that: those days read "—" unless a record exists. */
    private function hideAfterDeactivation(EloquentCollection $users, array $days): array
    {
        foreach ($users as $u) {
            if ($u->is_active || ! $u->deactivated_at) {
                continue;
            }
            $last = BusinessDay::date($u->deactivated_at)->toDateString();
            foreach ($days[$u->id] as $d => $day) {
                if ($d > $last && ! $day['records']) {
                    $days[$u->id][$d] = [...$day, 'status' => 'none', 'scheduled' => null, 'change' => null, 'late_minutes' => 0, 'scheduled_minutes' => 0];
                }
            }
        }

        return $days;
    }

    public function index(Request $request): Response
    {
        $c = $this->load($request);
        ['q' => $q, 'now' => $now, 'today' => $today, 'month' => $month, 'monthEnd' => $monthEnd, 'weeks' => $weeks, 'week' => $week, 'users' => $users, 'days' => $days, 'len' => $len] = $c;
        $user = $request->user();
        $canShifts = $user->can('staff.shifts');
        $w = $weeks[$week];
        $dates = fn (array $x) => collect(range(0, (int) $x['from']->diffInDays($x['to'])))->map(fn ($i) => $x['from']->addDays($i));

        $inProgress = $w['from'] <= $today && $today < $w['to'];
        $upto = $w['from'] > $today ? 0 : ($inProgress ? (int) $w['from']->diffInDays($today) + 1 : $len); // days of the week that have started
        $prevFrom = $w['from']->subDays($len);

        $swaps = AttendanceService::changes($users->pluck('id'), $month->min($prevFrom), $monthEnd)->where('kind', 'swap');
        $partners = $this->partnerNames($users, $swaps);

        $monthDates = $dates(['from' => $month, 'to' => $monthEnd])->filter(fn ($d) => $d <= $today)->map->toDateString()->all(); // month to date
        $rows = $users->map(function (User $u) use ($days, $w, $dates, $today, $monthDates, $upto) {
            $mine = collect($dates($w))->map(fn ($d) => $days[$u->id][$d->toDateString()]);
            $shown = $mine->filter(fn ($d) => $d['date'] <= $today->toDateString());
            $row = $u->scheduleRowOn($w['from'] > $today ? $w['from'] : $today->min($w['to']));

            return [
                'id' => $u->id, 'name' => $u->name, 'role' => $u->roles->first()?->name, 'photo_url' => $u->photoUrl(), 'active' => $u->is_active,
                'schedule' => $row?->start ? "{$row->start}–{$row->end}" : null,
                'days' => $mine->map(fn ($d) => $this->chip($d))->values(),
                'present' => $shown->filter(fn ($d) => $this->present($d))->count(),
                'scheduled' => $shown->filter(fn ($d) => $this->due($d))->count(),
                'late' => $shown->filter(fn ($d) => $d['status'] === 'late' && $d['in'])->count(),
                'minutes' => (int) $mine->sum('worked_minutes'),
                'month_minutes' => (int) collect($monthDates)->sum(fn ($d) => $days[$u->id][$d]['worked_minutes']),
            ];
        })->values();

        return Inertia::render('reports/attendance', [
            'today' => $today->toDateString(),
            'month' => $month->format('Y-m'),
            'months' => $this->months($month, $today),
            'weeks' => collect($weeks)->map(fn ($x) => ['n' => $x['n'], 'label' => $x['n'] < 5 ? "Week {$x['n']} · {$x['from']->day}–{$x['to']->day}" : "{$x['from']->day}–{$x['to']->day}", 'upcoming' => $x['from'] > $today])->values(),
            'week' => $week,
            'period' => ['title' => "Week {$week} · {$w['from']->day}–{$w['to']->format('j F Y')}", 'in_progress' => $inProgress, 'late_minutes' => (int) Setting::get('attendance_late_minutes')],
            'columns' => $dates($w)->map(fn ($d) => ['date' => $d->toDateString(), 'weekday' => $d->format('D'), 'day' => $d->day])->values(),
            'filter' => $q['staff'] ?? null,
            'staff_options' => $rows->map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']])->values(),
            'rows' => $rows->when($q['staff'] ?? null, fn ($r, $id) => $r->where('id', (int) $id))->values(),
            'cards' => $this->cards($users, $days, $w, $upto, $prevFrom, $today, $now, $rows),
            'can' => ['shifts' => $canShifts, 'export' => $user->can('reports.export'), 'edit_user' => $canShifts && $user->can('master.users')],
            // The staff sheet and the change-shift dialog are loaded only while they are open.
            'detail' => isset($q['open']) ? $this->detail($c, (int) $q['open'], $partners, $rows, $swaps) : null,
            'change' => $canShifts && isset($q['change']) ? $this->change($q['change']) : null,
        ]);
    }

    /** @return array<int, array{value: string, label: string}> months from the first record to the current one (newest last), always including the shown month */
    private function months(CarbonImmutable $month, CarbonImmutable $today): array
    {
        $first = Attendance::min('business_date');
        $from = collect([$first ? CarbonImmutable::parse($first, self::TZ)->startOfMonth() : $today->startOfMonth(), $month])->min()->max($today->startOfMonth()->subMonths(36));
        $out = [];
        for ($m = $from; $m <= $today->startOfMonth(); $m = $m->addMonth()) {
            $out[] = ['value' => $m->format('Y-m'), 'label' => $m->format('F Y')];
        }

        return $out;
    }

    private function present(array $d): bool
    {
        return in_array($d['status'], ['on_time', 'late'], true) && $d['in'] !== null;
    }

    /** A working day that has come due: counts toward "x / y" even when nobody clocked in (yet). */
    private function due(array $d): bool
    {
        return in_array($d['status'], ['on_time', 'late', 'absent'], true);
    }

    private function chip(array $d): array
    {
        return ['date' => $d['date'], 'status' => $d['status'], 'change' => $d['change'], 'no_clock_out' => $d['auto_closed'], 'late_minutes' => $d['late_minutes'], 'in' => (bool) $d['in']];
    }

    /** "Nadia 6–7 Dec, Budi 9 Dec": per person, runs of consecutive days joined with a dash; at most three people. */
    private function describe(Collection $items): string
    {
        $people = $items->groupBy(fn ($i) => $i[0])->map(function ($g, $name) {
            $dates = $g->pluck(1)->sortBy(fn ($d) => $d->toDateString())->values();
            $runs = [];
            foreach ($dates as $d) {
                $last = array_key_last($runs);
                if ($last !== null && $runs[$last][1]->addDay()->isSameDay($d)) {
                    $runs[$last][1] = $d;
                } else {
                    $runs[] = [$d, $d];
                }
            }
            $text = collect($runs)->map(fn ($r) => $r[0]->is($r[1]) ? $r[0]->day : $r[0]->day.'–'.$r[1]->day)->implode(', ');

            return "$name $text {$dates[0]->format('M')}";
        })->values();

        return $people->take(3)->implode(', ').($people->count() > 3 ? ' +'.($people->count() - 3).' more' : '');
    }

    private function cards(EloquentCollection $users, array $days, array $w, int $upto, CarbonImmutable $prevFrom, CarbonImmutable $today, CarbonImmutable $now, Collection $rows): array
    {
        $first = fn (User $u) => strtok($u->name, ' ');
        // The shown week so far, and the same number of days of the period before it (a week half way is not compared with a whole one).
        $window = fn (CarbonImmutable $from) => $upto ? collect(range(0, $upto - 1))->map(fn ($i) => $from->addDays($i)->toDateString()) : collect();
        $cur = $window($w['from']);
        $prev = $window($prevFrom);
        $each = fn (Collection $dates) => $users->flatMap(fn (User $u) => $dates->map(fn ($d) => [$u, $days[$u->id][$d]]));
        $c = $each($cur);
        $p = $each($prev);
        $lates = fn (Collection $x) => $x->filter(fn ($e) => $e[1]['status'] === 'late' && $e[1]['in']);
        $of = fn (Collection $x, string $status) => $x->filter(fn ($e) => $e[1]['status'] === $status);
        $item = fn ($e) => [$first($e[0]), CarbonImmutable::parse($e[1]['date'], self::TZ)];

        // On shift now: who is clocked in, out of the active staff scheduled today; compared with the same moment a week ago.
        $active = $users->where('is_active', true);
        $changes = AttendanceService::changes($active->pluck('id'), $today, $today);
        $scheduled = $active->filter(fn (User $u) => isset(AttendanceService::scheduleFor($u, $today, $changes)['start']))->count();
        $open = Attendance::whereNull('clock_out_at')->whereIn('user_id', $active->pluck('id'))->pluck('user_id');
        $then = $now->subWeek();
        $before = Attendance::whereIn('user_id', $active->pluck('id'))->where('clock_in_at', '<=', $then)
            ->where(fn ($q) => $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $then))->distinct()->count('user_id');

        $minutes = (int) $c->sum(fn ($e) => $e[1]['worked_minutes']);
        // The % compares finished days only: today is still running, so it is left out (and so are the same days of the week before).
        $done = $w['from'] > $today ? 0 : min(count($this->weekDates($w)), (int) $w['from']->diffInDays($today));
        $doneMinutes = fn (CarbonImmutable $from) => (int) $each($done ? collect(range(0, $done - 1))->map(fn ($i) => $from->addDays($i)->toDateString()) : collect())->sum(fn ($e) => $e[1]['worked_minutes']);
        $now_minutes = $doneMinutes($w['from']);
        $before_minutes = $doneMinutes($prevFrom);
        $leave = $of($c, 'leave');
        $absent = $of($c, 'absent');

        return [
            'on_shift' => ['value' => $open->count(), 'of' => $scheduled, 'delta' => $open->count() - $before, 'detail' => $active->whereIn('id', $open)->map($first)->implode(', ') ?: '—'],
            'late' => ['value' => $lates($c)->count(), 'delta' => $lates($c)->count() - $lates($p)->count(), 'detail' => $lates($c)->isEmpty() ? '—' : $this->describe($lates($c)->map($item))],
            'absent' => ['value' => $absent->count(), 'delta' => $absent->count() - $of($p, 'absent')->count(),
                'detail' => $absent->isNotEmpty() ? $this->describe($absent->map($item)).', no notice' : ($leave->isNotEmpty() ? 'Leave: '.$this->describe($leave->map($item)) : '—')],
            'hours' => ['minutes' => $minutes, 'pct' => $before_minutes ? round(($now_minutes - $before_minutes) / $before_minutes * 100) : null,
                'partial' => $done < count($this->weekDates($w)) && $w['from'] <= $today ? ['days' => $done, 'of' => count($this->weekDates($w))] : null,
                'month_minutes' => (int) $rows->sum('month_minutes')],
        ];
    }

    private function weekDates(array $w): array
    {
        return range(0, (int) $w['from']->diffInDays($w['to']));
    }

    /** First names of the swap partners, loading only the ones not already in the list. */
    private function partnerNames(EloquentCollection $users, Collection $swaps): Collection
    {
        $names = $users->pluck('name', 'id');
        $missing = $swaps->pluck('swap_user_id')->filter()->unique()->diff($names->keys());

        return $missing->isEmpty() ? $names : $names->union(User::whereIn('id', $missing)->pluck('name', 'id'));
    }

    /** One person's week for the sheet: every day with its times, hours and note; records are what Fix In/Out edits. */
    private function detail(array $c, int $id, Collection $partners, Collection $rows, Collection $swapWith): ?array
    {
        $u = $c['users']->firstWhere('id', $id);
        $weeks = $c['weeks'];
        if (! $u) {
            return null;
        }
        $w = $weeks[$c['dweek']];
        $fmt = fn ($t) => $t?->setTimezone(self::TZ)->format('H:i');
        $mine = collect($this->weekDates($w))->map(fn ($i) => $c['days'][$u->id][$w['from']->addDays($i)->toDateString()]);
        $shown = $mine->filter(fn ($d) => $d['date'] <= $c['today']->toDateString());
        $row = $u->scheduleRowOn($w['from'] > $c['today'] ? $w['from'] : $c['today']->min($w['to']));
        $working = $row?->start ? collect(range(1, 7))->reject(fn ($i) => in_array($i, $row->days_off, true))->values() : collect();
        $monthRow = $rows->firstWhere('id', $u->id);

        return [
            'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->roles->first()?->name, 'photo_url' => $u->photoUrl(), 'active' => $u->is_active,
                'schedule' => $row?->start ? "{$row->start}–{$row->end}".($working->isNotEmpty() ? ' · '.$this->weekdays($working) : '') : null],
            'week' => $c['dweek'], 'from' => $w['from']->toDateString(), 'to' => $w['to']->toDateString(), 'weeks' => count($weeks),
            'title' => "Week {$c['dweek']} · {$w['from']->day}–{$w['to']->format('j F Y')}",
            'summary' => ['present' => $shown->filter(fn ($d) => $this->present($d))->count(), 'scheduled' => $shown->filter(fn ($d) => $this->due($d))->count(),
                'late' => $shown->filter(fn ($d) => $d['status'] === 'late' && $d['in'])->count(), 'minutes' => (int) $mine->sum('worked_minutes'), 'month_minutes' => $monthRow['month_minutes'] ?? 0],
            'days' => $mine->map(function ($d) use ($u, $fmt, $swapWith, $partners, $c) {
                $date = CarbonImmutable::parse($d['date'], self::TZ);
                $partner = $d['change'] === 'swap' ? $partners->get($swapWith->get($u->id.'|'.$d['date'])?->swap_user_id) : null;

                return [
                    ...$this->chip($d), 'label' => $date->format('D, j M'), 'in' => $fmt($d['in']), 'out' => $fmt($d['out']), 'minutes' => $d['worked_minutes'],
                    'note' => $this->note($d, $partner), 'editable' => $u->is_active, 'addable' => $u->is_active && $d['date'] <= $c['today']->toDateString(),
                    'records' => collect($d['records'])->map(fn ($r) => ['id' => $r['id'], 'in' => $r['in']->setTimezone(self::TZ)->format('Y-m-d\TH:i'), 'out' => $r['out']?->setTimezone(self::TZ)->format('Y-m-d\TH:i'), 'auto_closed' => $r['auto_closed']])->all(),
                ];
            })->values(),
        ];
    }

    /** "Mon–Fri, Sun" from ISO weekday numbers. */
    private function weekdays(Collection $days): string
    {
        $runs = [];
        foreach ($days as $d) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last][1] === $d - 1) {
                $runs[$last][1] = $d;
            } else {
                $runs[] = [$d, $d];
            }
        }

        return collect($runs)->map(fn ($r) => $r[0] === $r[1] ? self::WEEKDAYS[$r[0]] : self::WEEKDAYS[$r[0]].'–'.self::WEEKDAYS[$r[1]])->implode(', ');
    }

    private function note(array $d, ?string $partner): string
    {
        return collect([
            match ($d['status']) { 'late' => $d['in'] ? "Late {$d['late_minutes']} min" : 'Not in yet', 'absent' => 'Absent', 'leave' => 'Leave', 'off' => 'Day off', 'extra' => 'Extra day', default => null },
            $d['overtime_minutes'] ? "Overtime {$d['overtime_minutes']} min" : null,
            $d['auto_closed'] ? 'No clock-out' : null,
            $d['open'] ? 'Working now' : null,
            $d['change'] === 'swap' ? 'Swapped with '.($partner ?? 'a colleague') : ($d['change'] === 'hours' ? 'Different hours' : null),
        ])->filter()->implode(' · ');
    }

    /** What the Change shift dialog needs for "<userId>_<date>": the usual shift, the change in force and who may be swapped with that day. */
    private function change(string $key): ?array
    {
        [$id, $d] = explode('_', $key);
        if (! checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
            return null;
        }
        $date = CarbonImmutable::parse($d, self::TZ);
        $user = User::with(['roles', 'schedules'])->find($id);
        if (! $user || ! $user->is_active) {
            return null;
        }
        $active = User::with(['roles', 'schedules'])->where('is_active', true)->get();
        $changes = AttendanceDayChange::where('date', $d)->get()->keyBy(fn ($x) => $x->user_id.'|'.$d);
        // The service lets go of existing swaps before it looks at hours, so the candidates and the preview do the same.
        $free = $changes->reject(fn ($x) => $x->kind === 'swap');
        $hours = fn (?array $s) => isset($s['start']) ? ['start' => $s['start'], 'end' => $s['end']] : null;
        $usual = $user->scheduleOn($date);
        $own = $changes->get($user->id.'|'.$d);

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->roles->first()?->name],
            'date' => $d, 'label' => $date->format('D, j M Y'), 'short' => $date->format('D j M'),
            'usual' => $hours($usual), 'usual_off' => isset($usual['off']),
            'mine' => $hours(AttendanceService::scheduleFor($user, $date, $free)),
            'current' => $own ? ['kind' => $own->kind, 'start' => $own->start, 'end' => $own->end, 'reason' => $own->reason, 'swap_with' => $own->swap_user_id] : null,
            'candidates' => $active->reject(fn (User $x) => $x->is($user))->map(fn (User $x) => ['id' => $x->id, 'name' => $x->name, 'role' => $x->roles->first()?->name, 'shift' => $hours(AttendanceService::scheduleFor($x, $date, $free))])
                ->filter(fn ($x) => $x['shift'])->values(),
        ];
    }

    public function changeDay(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'date' => ['required', 'date_format:Y-m-d', 'after:2020-01-01', 'before:'.now()->addYear()->toDateString()],
            'kind' => ['required', Rule::in(AttendanceService::KINDS)],
            'start' => ['nullable', 'date_format:H:i'],
            'end' => ['nullable', 'date_format:H:i'],
            'swap_with' => ['nullable', 'integer', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        AttendanceService::changeDay(User::findOrFail($data['user_id']), CarbonImmutable::parse($data['date'], self::TZ), $data['kind'], $data['start'] ?? null, $data['end'] ?? null, $data['reason'] ?? null,
            isset($data['swap_with']) ? User::find($data['swap_with']) : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Shift changed']);

        return redirect()->route('reports.attendance', array_filter($request->only(self::VIEW_KEYS)));
    }

    /** CSV of the shown week for everyone (or the staff filter), or of one person's month when `open` names them. No phone numbers. */
    public function export(Request $request): StreamedResponse
    {
        $c = $this->load($request);
        $mine = isset($c['q']['open']);
        $w = $c['weeks'][$c['week']];
        [$from, $to] = $mine ? [$c['month'], $c['monthEnd']] : [$w['from'], $w['to']];
        $users = $c['users']->when($mine, fn ($u) => $u->where('id', (int) $c['q']['open']), fn ($u) => $u->when($c['q']['staff'] ?? null, fn ($x, $id) => $x->where('id', (int) $id)));
        $name = $mine ? 'attendance-'.str($users->first()?->username ?? 'staff')->slug().'-'.$c['month']->format('Y-m') : "attendance-{$from->toDateString()}_{$to->toDateString()}";
        $fmt = fn ($t) => $t?->setTimezone(self::TZ)->format('H:i');

        return Csv::download("$name.csv", function (callable $write) use ($users, $c, $from, $to, $fmt) {
            $write(['Staff', 'Role', 'Date', 'Status', 'Scheduled', 'In', 'Out', 'Worked (min)', 'Late (min)', 'Overtime (min)', 'No clock-out', 'Note']);
            foreach ($users as $u) {
                for ($d = $from; $d <= $to; $d = $d->addDay()) {
                    $day = $c['days'][$u->id][$d->toDateString()];
                    $write([$u->name, $u->roles->first()?->name, $day['date'], $day['status'] === 'late' && ! $day['in'] ? 'Not in yet' : ucfirst(str_replace('_', ' ', $day['status'])), $day['scheduled'] ? "{$day['scheduled']['start']}–{$day['scheduled']['end']}" : '',
                        $fmt($day['in']), $fmt($day['out']), $day['worked_minutes'], $day['in'] ? $day['late_minutes'] : 0, $day['overtime_minutes'], $day['auto_closed'] ? 'Yes' : 'No', $this->note($day, null)]);
                }
            }
        });
    }
}
