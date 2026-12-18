<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpnameLine extends Model
{
    public $timestamps = false;

    // snapshot_*, submit_movement_id, left_empty, expected_qty, difference and unit_cost are written by OpnameService only.
    protected $fillable = ['opname_id', 'ingredient_id', 'counted_qty', 'note', 'reason'];

    protected $casts = ['snapshot_qty' => 'float', 'counted_qty' => 'float', 'expected_qty' => 'float', 'difference' => 'float', 'unit_cost' => 'float', 'left_empty' => 'boolean'];

    public function opname(): BelongsTo
    {
        return $this->belongsTo(Opname::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
