<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'symbol', 'type', 'factor', 'is_base', 'is_active'];

    protected $casts = ['factor' => 'float', 'is_base' => 'boolean', 'is_active' => 'boolean'];

    public function toBase(float $qty): float
    {
        return $qty * $this->factor;
    }

    public function sameTypeAs(Unit $other): bool
    {
        return $this->type === $other->type;
    }
}
