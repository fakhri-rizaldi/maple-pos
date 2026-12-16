<?php

namespace App\Services\Insights;

use App\Models\ParameterValue;
use App\Models\User;
use App\Services\OpeningHours;
use Carbon\CarbonImmutable;

/** Suggested staff per shift block (INSIGHTS-FORMULAS §7) against the staff schedules. Only counts leave this class, never names. */
class Staffing
{
    /** Who does the work is told by what people may do, not by role name: taking payments, and moving kitchen tickets. Someone with both counts for both. */
    private const ROLES = ['cashier' => 'pos.order', 'kitchen' => 'kitchen.update'];

    /**
     * Every block (active shift template) of today and the forecast days. `scheduled` and `diff` are null when nobody has a schedule at all.
     *
     * @return list<array{date: string, start: string, end: string, orders_per_hour: float, needed: array{cashier: int, kitchen: int}, scheduled: array{cashier: int, kitchen: int}|null, diff: array{cashier: int, kitchen: int}|null}>
     */
    public static function rows(Forecast $f): array
    {
        if (! $f->enough()) {
            return [];
        }
        $avg = Heatmap::averages($f);
        $hourly = array_filter($f->hourly, fn ($h) => ($f->days[$h->day]['week'] ?? INF) <= $f->p->get('heatmap.weeks'));
        $portions = array_sum(array_column($hourly, 'portions')) / max(1, array_sum(array_column($hourly, 'orders')));
        $trend = $f->model($f->orders, 'orders:')['trend'];
        $opening = OpeningHours::hours();
        $blocks = array_filter(array_map(ParameterValue::shiftTimes(...), ParameterValue::options('shift_template')));
        sort($blocks);
        $staff = User::where('is_active', true)->with('schedules', 'roles.permissions', 'permissions')->get()
            ->map(fn (User $u) => ['user' => $u, 'roles' => array_keys(array_filter(self::ROLES, fn ($permission) => $u->can($permission)))])->filter(fn ($s) => $s['roles'])->values();

        $known = false;
        $rows = [];
        for ($i = 0; $i <= $f->p->get('forecast.horizon_days'); $i++) {
            $day = $f->today->addDays($i);
            if (! Forecast::isOpen($day)) {
                continue;
            }
            $shifts = ['cashier' => [], 'kitchen' => []];
            foreach ($staff as ['user' => $user, 'roles' => $roles]) {
                $schedule = $user->scheduleOn($day);
                $known = $known || $schedule !== null;
                foreach (isset($schedule['start']) ? $roles : [] as $role) {
                    $shifts[$role][] = self::span($schedule['start'], $schedule['end']);
                }
            }
            foreach ($blocks as [$start, $end]) {
                [$from, $to] = self::span($start, $end);
                $need = ['cashier' => [], 'kitchen' => []];
                $peak = 0.0;
                for ($h = intdiv($from, 60); $h * 60 < $to; $h++) {
                    $orders = ($avg[$day->dayOfWeekIso][$h % 24] ?? 0) * $trend;
                    $peak = max($peak, $orders);
                    $isOpen = in_array($h % 24, $opening, true);
                    foreach (['cashier' => $orders, 'kitchen' => $orders * $portions] as $role => $load) {
                        $need[$role][$h] = max($isOpen ? $f->p->get("staff.min_$role") : 0, self::people($load, $f->p->get("staff.{$role}_capacity_per_hour")));
                    }
                }
                $row = ['date' => $day->toDateString(), 'start' => $start, 'end' => $end, 'orders_per_hour' => round($peak, 2), 'needed' => array_map(max(...), $need)];
                if (! array_filter($row['needed'])) {
                    continue; // a block outside the opening hours
                }
                foreach ($need as $role => $hours) {
                    // The fewest people present in an hour that needs the block's maximum.
                    $have = min(array_map(fn ($h) => count(array_filter($shifts[$role], fn ($s) => $s[0] < ($h + 1) * 60 && $s[1] > $h * 60)), array_keys($hours, $row['needed'][$role], true)));
                    $diff = $row['needed'][$role] - $have;
                    $row['scheduled'][$role] = $have;
                    $row['diff'][$role] = $diff < 0 && -$diff < $f->p->get('staff.min_surplus_to_flag') ? 0 : $diff;
                }
                $rows[] = $row;
            }
        }

        return $known ? $rows : array_map(fn ($r) => ['scheduled' => null, 'diff' => null] + $r, $rows);
    }

    /**
     * What the card lists on $today: the nearest blocks that are off (or, without schedules, simply the nearest), plus the largest block of the busiest day.
     *
     * @param  list<array>  $rows  from rows()
     */
    public static function pick(array $rows, CarbonImmutable $today, ?string $busiest, int $max): array
    {
        $ahead = array_filter($rows, fn ($r) => $r['date'] >= $today->toDateString());
        $picked = array_slice(array_filter($ahead, fn ($r) => $r['diff'] === null || array_filter($r['diff'])), 0, $max, true);
        $top = array_filter($ahead, fn ($r) => $r['date'] === $busiest);
        uasort($top, fn ($a, $b) => array_sum($b['needed']) <=> array_sum($a['needed']));
        $picked += array_slice($top, 0, 1, true);
        ksort($picked); // rows are in time order

        return array_values($picked);
    }

    public static function people(float $load, int $capacity): int
    {
        return (int) ceil(round($load / $capacity, 6)); // rounded first: 20.000000001 orders still fit one cashier
    }

    /** Minutes from the day's midnight; an end at or before the start is the next day. @return array{int, int} */
    private static function span(string $start, string $end): array
    {
        [$from, $to] = array_map(fn ($t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2), [$start, $end]);

        return [$from, $to <= $from ? $to + 1440 : $to];
    }
}
