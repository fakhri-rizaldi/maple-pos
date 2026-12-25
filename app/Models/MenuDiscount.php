<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class MenuDiscount extends Model
{
    protected $fillable = ['name', 'type', 'value', 'days', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'is_active', 'scope'];

    protected $attributes = ['scope' => 'items'];

    protected $casts = ['value' => 'int', 'days' => 'array', 'is_active' => 'boolean'];

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'menu_discount_item');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(MenuCategory::class, 'menu_discount_category');
    }

    /** Whether this promo reaches the item: all items, the item's category (items added later too), or the picked items. */
    public function covers(MenuItem $item): bool
    {
        return match ($this->scope) {
            'all' => true,
            'categories' => $this->categories->contains('id', $item->menu_category_id),
            default => $this->items->contains('id', $item->id),
        };
    }

    /** True once an order line points at it: such a promo can only be deactivated, never deleted. */
    public function isReferenced(): bool
    {
        return OrderLine::where('menu_discount_id', $this->id)->exists();
    }
}
