<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bill extends Model
{
    protected $fillable = ['number', 'type', 'table_id', 'guest_name', 'guest_phone', 'business_date', 'is_new_table', 'opened_at'];

    protected $casts = ['business_date' => 'date', 'is_new_table' => 'boolean', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(Table::class, 'table_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
