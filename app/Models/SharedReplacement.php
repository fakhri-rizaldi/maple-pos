<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** unit_cost is the batch total in whole rupiah (batch_qty × average cost at replace time), not a cost per base unit. */
class SharedReplacement extends Model
{
    protected $fillable = ['ingredient_id', 'batch_qty', 'unit_cost', 'user_id', 'replaced_at', 'undone_at', 'stock_movement_id'];

    protected $casts = ['batch_qty' => 'float', 'unit_cost' => 'integer', 'replaced_at' => 'datetime', 'undone_at' => 'datetime'];

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
