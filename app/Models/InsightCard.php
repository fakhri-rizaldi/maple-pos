<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Written only by App\Services\Insights\Run. */
class InsightCard extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = ['score' => 'int', 'payload' => 'array'];
}
