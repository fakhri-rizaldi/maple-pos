<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OperatingCost extends Model
{
    protected $fillable = ['category_id', 'name', 'user_id', 'role_label', 'monthly_amount', 'asset_value', 'life_months', 'active_from', 'active_until'];

    protected $casts = ['monthly_amount' => 'integer', 'asset_value' => 'integer', 'life_months' => 'integer', 'active_from' => 'date', 'active_until' => 'date'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(OperatingCostCategory::class, 'category_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function months(): HasMany
    {
        return $this->hasMany(OperatingCostMonth::class);
    }

    /** The full amount this cost has in the month of $month; 0 outside the months it runs. Callers looping eager-load category and months. */
    public function monthAmount(CarbonImmutable $month): int
    {
        $month = $month->startOfMonth();
        $key = $month->format('Y-m');
        if ($key < $this->active_from->format('Y-m') || ($this->active_until && $key > $this->active_until->format('Y-m'))) {
            return 0;
        }

        return match ($this->category->kind) {
            'variable' => (int) $this->months->filter(fn (OperatingCostMonth $m) => $m->month->format('Y-m') <= $key)->sortByDesc('month')->first()?->amount,
            'depreciation' => ($month->year - $this->active_from->year) * 12 + $month->month - $this->active_from->month < $this->life_months
                ? intdiv((int) $this->asset_value, (int) $this->life_months) : 0,
            default => $this->monthly_amount,
        };
    }

    /** Whether the cost counts on this day. Depreciation is charged by whole months from the month it starts. */
    public function runsOn(CarbonImmutable $day): bool
    {
        $date = $day->toDateString();

        return ($this->category->kind === 'depreciation' || $this->active_from->toDateString() <= $date)
            && (! $this->active_until || $this->active_until->toDateString() >= $date);
    }
}
