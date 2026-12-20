<?php

namespace App\Models;

use App\Services\Notify;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoodsReceipt extends Model
{
    // status, total, discount, photo_path, idempotency_key and posted_at, due_on, paid_at and paid_by are set by the controller / stock ledger only.
    protected $fillable = ['number', 'supplier_id', 'store_name', 'received_on', 'supplier_note_no', 'user_id'];

    protected $casts = ['received_on' => 'date', 'posted_at' => 'datetime', 'due_on' => 'date', 'paid_at' => 'datetime'];

    protected $attributes = ['status' => 'draft', 'total' => 0, 'discount' => 0];

    protected static function booted(): void
    {
        // Paid (from the Suppliers page or anywhere else): the "Supplier payment due" item stops asking for action.
        static::updated(fn (self $gr) => $gr->wasChanged('paid_at') && $gr->paid_at !== null && Notify::done("payable:{$gr->id}"));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
