<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Written only by OrderService; name, price and options are a snapshot taken at order time. */
class OrderLine extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['qty' => 'int', 'split_from_id' => 'int', 'unit_price' => 'int', 'bundle_units' => 'int', 'menu_discount_id' => 'int', 'takeaway' => 'bool', 'options' => 'array', 'choice_ids' => 'array', 'voided_at' => 'datetime'];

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
