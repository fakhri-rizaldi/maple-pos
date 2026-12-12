<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OptionRecipeLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['ingredient_id', 'base_qty'];

    protected $casts = ['base_qty' => 'float'];

    public function choice(): BelongsTo
    {
        return $this->belongsTo(OptionChoice::class, 'option_choice_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
