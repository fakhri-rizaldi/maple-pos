<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bundle extends Model
{
    protected $fillable = ['name', 'description', 'price', 'days', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'show_pos', 'show_qr', 'show_banner', 'is_active'];

    protected $casts = ['price' => 'int', 'days' => 'array', 'show_pos' => 'boolean', 'show_qr' => 'boolean', 'show_banner' => 'boolean', 'is_active' => 'boolean'];

    public function items(): HasMany
    {
        return $this->hasMany(BundleItem::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(BundleGroup::class)->orderBy('sort');
    }

    /** True once an order line points at it: such a bundle can only be deactivated, never deleted. */
    public function isReferenced(): bool
    {
        return OrderLine::where('bundle_id', $this->id)->exists();
    }
}
