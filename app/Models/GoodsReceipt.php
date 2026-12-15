<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GoodsReceipt extends Model
{
    // status, total, discount, photo_path, idempotency_key and posted_at, due_on, paid_at and paid_by are set by the controller / stock ledger only.
    protected $fillable = ['number', 'supplier_id', 'received_on', 'supplier_note_no', 'user_id'];

    protected $casts = ['received_on' => 'date', 'posted_at' => 'datetime', 'due_on' => 'date', 'paid_at' => 'datetime'];

    protected $attributes = ['status' => 'draft', 'total' => 0, 'discount' => 0];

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
