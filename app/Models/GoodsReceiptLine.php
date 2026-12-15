<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['ingredient_id', 'purchase_unit_id', 'qty', 'price', 'line_total', 'discount', 'base_qty'];

    protected $casts = ['qty' => 'float', 'base_qty' => 'float'];

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(PurchaseUnit::class);
    }
}
