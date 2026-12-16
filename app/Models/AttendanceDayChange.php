<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Written only by AttendanceService. */
class AttendanceDayChange extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }
}
