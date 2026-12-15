<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Written only by ShiftService. */
class Shift extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['opened_at' => 'datetime', 'closed_at' => 'datetime'];

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
