<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OptionGroup extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'min_select', 'max_select', 'sort'];

    public function choices(): HasMany
    {
        return $this->hasMany(OptionChoice::class)->orderBy('sort');
    }

    public function isRequired(): bool
    {
        return $this->min_select >= 1;
    }
}
