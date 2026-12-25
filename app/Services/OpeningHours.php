<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** The outlet's trading hours (Settings › Opening hours). A close time at or before the open time means "after midnight" (10:00–02:00). */
class OpeningHours
{
    private static function minutes(string $key): int
    {
        [$h, $m] = array_map('intval', explode(':', Setting::get($key)));

        return $h * 60 + $m;
    }

    /** Clock hours (0-23) of the busy-hours columns: the open hour up to the last hour before closing, plus any extra hour that sold outside them, in trading order (from the business-day start). */
    public static function hours(array $extra = []): array
    {
        $open = intdiv(self::minutes('opens'), 60);
        $end = (int) ceil(self::minutes('closes') / 60);
        $end <= $open && $end += 24; // after midnight; equal means round the clock
        $hours = array_map(fn ($h) => $h % 24, range($open, $end - 1));
        $hours = array_values(array_unique([...$hours, ...$extra]));
        $start = intdiv(self::minutes('business_day_start'), 60);
        usort($hours, fn ($a, $b) => ($a - $start + 24) % 24 <=> ($b - $start + 24) % 24);

        return $hours;
    }

    /** Whether orders are accepted at this moment: today's open day, or yesterday's when the hours run past midnight. */
    public static function isOpen(?CarbonInterface $at = null): bool
    {
        $t = CarbonImmutable::instance($at ?? now())->setTimezone(Setting::get('timezone'));
        [$opens, $closes] = [self::minutes('opens'), self::minutes('closes')];
        $now = $t->hour * 60 + $t->minute;
        $days = Setting::get('open_days');

        return $closes > $opens
            ? in_array($t->dayOfWeekIso, $days) && $now >= $opens && $now < $closes
            : ($now >= $opens && in_array($t->dayOfWeekIso, $days)) || ($now < $closes && in_array($t->subDay()->dayOfWeekIso, $days));
    }

    /** The calendar day whose hours apply at this moment: yesterday while its hours still run past midnight. */
    public static function day(?CarbonInterface $at = null): CarbonImmutable
    {
        $t = CarbonImmutable::instance($at ?? now())->setTimezone(Setting::get('timezone'));
        [$opens, $closes] = [self::minutes('opens'), self::minutes('closes')];
        $late = $closes <= $opens && $t->hour * 60 + $t->minute < $closes && in_array($t->subDay()->dayOfWeekIso, Setting::get('open_days'));

        return $late ? $t->subDay() : $t;
    }

    /** "10:00", "tomorrow 10:00" or "Wed 10:00": the next time the doors open. Null when no day is open. */
    public static function nextOpening(?CarbonInterface $at = null): ?string
    {
        $t = CarbonImmutable::instance($at ?? now())->setTimezone(Setting::get('timezone'));
        $opens = Setting::get('opens');
        [$h, $m] = array_map('intval', explode(':', $opens));
        for ($d = 0; $d <= 7; $d++) {
            $day = $t->addDays($d)->setTime($h, $m);
            if ($day > $t && in_array($day->dayOfWeekIso, Setting::get('open_days'))) {
                return ($d === 0 ? '' : ($d === 1 ? 'tomorrow ' : $day->format('D').' ')).$opens;
            }
        }

        return null;
    }

    /** The sentence a guest sees while the table QR menu is closed. */
    public static function closedMessage(): string
    {
        $next = self::nextOpening();

        return "We're closed right now".($next ? ", open again at $next" : '').'.';
    }
}
