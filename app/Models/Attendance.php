<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Written only by AttendanceService. */
class Attendance extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['business_date' => 'date:Y-m-d', 'clock_in_at' => 'datetime', 'clock_out_at' => 'datetime', 'auto_closed' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
