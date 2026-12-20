<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\OperatingCost;

/** What one portion costs: recipe + shared ingredients (HPP), then its share of the monthly operating costs. Computed on read, never stored. */
class CostBreakdown
{
    /** Overhead is the monthly total over portions sold across ALL menus in 30 days; callers looping over items pass both once ($monthly, $sold). */
    public static function forItem(MenuItem $m, ?int $monthly = null, ?int $sold = null): array
    {
        $recipe = $m->portionCost();
        $shared = $m->sharedIngredients()->orderBy('name')->get()->map(fn ($i) => ['name' => $i->name] + SharedCosts::perPortion($i))->all();
        $hpp = $recipe + array_sum(array_column($shared, 'amount'));
        [$monthly, $sold] = [$monthly ?? self::monthly(), $sold ?? self::sold()];
        $overhead = $sold > 0 ? intdiv($monthly, $sold) : null;
        $full = $overhead === null ? null : $hpp + $overhead;

        return ['recipe' => $recipe, 'shared' => $shared, 'hpp' => $hpp, 'hpp_pct' => $m->price > 0 ? round($hpp / $m->price * 100, 1) : null,
            'overhead' => $overhead, 'full' => $full, 'net' => $full === null ? null : $m->price - $full];
    }

    public static function monthly(): int
    {
        $today = today();

        return (int) OperatingCost::where('active_from', '<=', $today)->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>=', $today))->sum('monthly_amount');
    }

    public static function sold(): int
    {
        return SharedCosts::portions(null, now()->subDays(30), now()->addSecond());
    }
}
