<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Append-only: written by StockLedger::move, never updated. */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['ingredient_id', 'type', 'qty_change', 'balance_after', 'unit_cost', 'reference_type', 'reference_id', 'user_id', 'note', 'idempotency_key', 'waste_reason'];

    protected $casts = ['qty_change' => 'float', 'balance_after' => 'float', 'unit_cost' => 'float'];

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
