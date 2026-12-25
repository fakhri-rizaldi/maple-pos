<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A variable cost's amount for one month (`month` is its first day). */
class OperatingCostMonth extends Model
{
    protected $fillable = ['operating_cost_id', 'month', 'amount'];

    protected $casts = ['month' => 'date:Y-m-d', 'amount' => 'integer'];
}
