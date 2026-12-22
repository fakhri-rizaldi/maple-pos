<?php

namespace App\Models;

use App\Services\LineCost;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Written only by OrderService; name, price and options are a snapshot taken at order time. */
class OrderLine extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['qty' => 'int', 'split_from_id' => 'int', 'unit_price' => 'int', 'unit_cost' => 'int', 'bundle_units' => 'int', 'menu_discount_id' => 'int', 'takeaway' => 'bool', 'options' => 'array', 'choice_ids' => 'array', 'voided_at' => 'datetime'];

    protected static function booted(): void
    {
        // Every way a line is written (cashier, QR, bundle parts, seeders) freezes what it cost to make; a split copy keeps it via replicate().
        static::creating(function (self $l) {
            $l->menu_item_id && $l->unit_cost === null && $l->unit_cost = LineCost::of($l->menuItem, $l->choice_ids ?? []);
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function menuDiscount(): BelongsTo
    {
        return $this->belongsTo(MenuDiscount::class);
    }
}
