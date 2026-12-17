<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ItemRating extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    /** Average and count per item from this many ratings up, in one query; a smaller crowd says too little. */
    public const MIN_SHOWN = 3;

    public static function summary(): array
    {
        return static::selectRaw('menu_item_id, avg(stars) as avg, count(*) as n')->groupBy('menu_item_id')->havingRaw('count(*) >= ?', [self::MIN_SHOWN])
            ->get()->mapWithKeys(fn ($r) => [$r->menu_item_id => ['avg' => round((float) $r->avg, 1), 'count' => (int) $r->n]])->all();
    }
}
