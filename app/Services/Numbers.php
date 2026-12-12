<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Numbers
{
    /**
     * One atomic upsert: the row lock Postgres takes on conflict serialises concurrent callers,
     * and inside a caller's transaction the lock (and so the number) is held until commit/rollback.
     */
    public static function next(string $key, ?string $date = null, int $first = 1): int
    {
        return DB::selectOne(
            'insert into sequences ("key", business_date, value) values (?, ?, ?)
             on conflict ("key", business_date) do update set value = sequences.value + 1 returning value',
            [$key, $date ?? BusinessDay::date()->toDateString(), $first],
        )->value;
    }

    public static function pickup(): string
    {
        return 'T-'.str_pad((string) self::next('pickup'), 3, '0', STR_PAD_LEFT);
    }

    public static function bill(): string
    {
        return 'B'.self::next('bill', '2000-01-01', 10001);
    }

    public static function order(): string
    {
        return '#MK'.self::next('order', '2000-01-01', 10001);
    }
}
