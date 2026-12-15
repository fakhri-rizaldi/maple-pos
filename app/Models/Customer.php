<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Written only by App\Services\Customers (from orders) and CustomerController (staff edits, removing personal data). */
class Customer extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['first_seen_at' => 'datetime', 'anonymised_at' => 'datetime'];

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }
}
