<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    protected $fillable = ['name', 'contact_name', 'phone', 'payment_terms', 'lead_time_days', 'delivery_days', 'note', 'is_active'];

    protected $casts = ['delivery_days' => 'array', 'is_active' => 'boolean'];

    public function ingredients(): HasMany
    {
        return $this->hasMany(Ingredient::class);
    }
}
