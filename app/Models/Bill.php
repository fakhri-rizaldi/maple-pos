<?php

namespace App\Models;

use App\Services\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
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

    /** Bills that hold their table: open, or paid early today with food still pending/cooking/ready (Ruling R4-1). Open ones sort first. */
    public function scopeHoldingTable(Builder $q): Builder
    {
        return $q->whereNotNull('table_id')->where(fn ($q) => $q->where('status', 'open')
            ->orWhere(fn ($q) => $q->where('status', 'paid')->where('type', 'dine_in')->whereDate('business_date', BusinessDay::date())
                ->whereHas('orders', fn ($o) => $o->whereIn('status', ['pending', 'cooking', 'ready']))))->orderBy('status');
    }
}
