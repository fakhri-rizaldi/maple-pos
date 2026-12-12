<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class BusinessDay
{
    /** The trading day a moment belongs to: before the day-start time it is still the previous date. */
    public static function date(?CarbonInterface $at = null): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', Setting::get('business_day_start')));

        return CarbonImmutable::instance($at ?? now())->setTimezone('Asia/Jakarta')->subHours($h)->subMinutes($m)->startOfDay();
    }
}
