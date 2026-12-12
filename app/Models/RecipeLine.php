<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['ingredient_id', 'qty', 'unit_id', 'base_qty'];

    protected $casts = ['qty' => 'float', 'base_qty' => 'float'];

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
