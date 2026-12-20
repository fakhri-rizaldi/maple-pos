<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MenuDiscount extends Model
{
    protected $fillable = ['name', 'type', 'value', 'days', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'is_active'];

    protected $casts = ['value' => 'int', 'days' => 'array', 'is_active' => 'boolean'];

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'menu_discount_item');
    }

    /** True once an order line points at it: such a promo can only be deactivated, never deleted. */
    public function isReferenced(): bool
    {
        return OrderLine::where('menu_discount_id', $this->id)->exists();
    }
}
