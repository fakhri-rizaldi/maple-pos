<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OptionChoice extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'price_delta', 'sort', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(OptionGroup::class, 'option_group_id');
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(OptionRecipeLine::class);
    }
}
