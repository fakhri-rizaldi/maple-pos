<?php

namespace App\Models;

use App\Services\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Table extends Model
{
    protected $fillable = ['name', 'area', 'seats', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'seats' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (Table $t) => $t->qr_token ??= Str::random(32));
    }

    public function guestUrl(): string
    {
        return rtrim(config('app.url'), '/').'/t/'.$this->qr_token;
    }

    public function regenerateToken(): void
    {
        $this->forceFill(['qr_token' => Str::random(32)])->save();
        Audit::log('table.qr_regenerated', $this);
    }

    public function hasOpenBill(): bool
    {
        return Bill::where('table_id', $this->id)->where('status', 'open')->exists();
    }

    /** In use: an open bill, or a bill paid early whose food is not all served yet. */
    public function isOccupied(): bool
    {
        return Bill::holdingTable()->where('table_id', $this->id)->exists();
    }
}
