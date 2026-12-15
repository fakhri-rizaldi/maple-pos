<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Opname extends Model
{
    // status and the timestamps change only through OpnameService.
    protected $fillable = ['number', 'title', 'scope', 'user_id'];

    protected $casts = ['submitted_at' => 'datetime', 'posted_at' => 'datetime'];

    protected $attributes = ['status' => 'counting'];

    /** Counts that still hold their ingredients: no other count may include them. */
    public const OPEN = ['counting', 'submitted'];

    public function lines(): HasMany
    {
        return $this->hasMany(OpnameLine::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
