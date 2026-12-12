<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MenuCategory extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'sort', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];
}
