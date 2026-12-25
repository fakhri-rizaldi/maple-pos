<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OperatingCostCategory extends Model
{
    protected $fillable = ['name', 'kind', 'sort'];

    protected $casts = ['sort' => 'integer'];

    public function costs(): HasMany
    {
        return $this->hasMany(OperatingCost::class, 'category_id');
    }
}
