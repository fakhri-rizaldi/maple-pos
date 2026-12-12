<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseUnit extends Model
{
    protected $fillable = ['name', 'contains_qty'];

    protected $casts = ['contains_qty' => 'float'];
}
