<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Written only by PaymentService; every amount comes from BillMath. */
class Payment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected $casts = ['refunded_at' => 'datetime', 'refund_cash' => 'boolean', 'tax_included' => 'boolean', 'service_taxed' => 'boolean'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('id');
    }
}
