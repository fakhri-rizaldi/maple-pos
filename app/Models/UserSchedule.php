<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row of a user's schedule history: in force from effective_from until a later row replaces it. */
class UserSchedule extends Model
{
    protected $fillable = ['user_id', 'effective_from', 'start', 'end', 'days_off'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'days_off' => 'array'];
    }
}
