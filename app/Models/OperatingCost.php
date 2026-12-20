<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OperatingCost extends Model
{
    public const CATEGORIES = ['rent' => 'Rent', 'wages' => 'Wages', 'electricity' => 'Electricity', 'gas' => 'Gas', 'other' => 'Other'];

    protected $fillable = ['name', 'category', 'monthly_amount', 'active_from', 'active_until'];

    protected $casts = ['monthly_amount' => 'integer', 'active_from' => 'date', 'active_until' => 'date'];
}
