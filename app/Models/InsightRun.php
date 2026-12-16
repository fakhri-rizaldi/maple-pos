<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One calculation of Insights & Forecast, with the parameters it used. Written only by App\Services\Insights\Run. */
class InsightRun extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = ['business_date' => 'date:Y-m-d', 'params' => 'array', 'result' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function cards(): HasMany
    {
        return $this->hasMany(InsightCard::class, 'run_id')->orderBy('sort');
    }

    /** What the page shows: a failed or running run never hides the last good one. */
    public static function lastGood(): ?self
    {
        return static::where('status', 'success')->latest('id')->first();
    }
}
