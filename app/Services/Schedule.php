<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/** The day/date/hours rule shared by bundles and menu discounts (wall-clock in the outlet timezone). */
class Schedule
{
    /** Inside the model's day, date and hours. Hours that run past midnight belong to the day they started. */
    public static function matches(Model $m, ?CarbonImmutable $at = null): bool
    {
        $t = CarbonImmutable::instance($at ?? now())->setTimezone(Setting::get('timezone'));
        $day = $t;
        if ($m->starts_at !== null && $m->ends_at !== null) {
            [$now, $from, $to] = [$t->hour * 60 + $t->minute, self::minutes($m->starts_at), self::minutes($m->ends_at)];
            if ($to > $from ? $now < $from || $now >= $to : $now < $from && $now >= $to) {
                return false;
            }
            if ($to <= $from && $now < $to) {
                $day = $t->subDay();
            }
        }
        $date = $day->toDateString();

        return in_array($day->dayOfWeekIso, $m->days) && (! $m->starts_on || $date >= $m->starts_on) && (! $m->ends_on || $date <= $m->ends_on);
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
