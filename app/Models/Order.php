<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Status and money columns are written only by OrderService. */
class Order extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['accepted_at' => 'datetime', 'cooking_at' => 'datetime', 'ready_at' => 'datetime', 'done_at' => 'datetime'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('id');
    }
}
