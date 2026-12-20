<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Services\Insights\Forecast;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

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

    /** Profit over the business days $from..$to (inclusive): net sales as Insights counts them, HPP of the portions sold, operating costs prorated by days. */
    public static function forPeriod(CarbonInterface $from, CarbonInterface $to): array
    {
        [$from, $to] = [CarbonImmutable::parse($from->toDateString()), CarbonImmutable::parse($to->toDateString())];
        [$start, $end] = SalesFigures::window($from, $to);
        $net = array_sum(Forecast::salesByDay($from, $to));
        $byMenu = SharedCosts::portionsByMenu($start, $end);
        $perShared = [];
        $hpp = 0;
        foreach (MenuItem::with('sharedIngredients')->whereIn('id', array_keys($byMenu))->get() as $m) {
            $each = $m->portionCost() + $m->sharedIngredients->sum(fn ($i) => $perShared[$i->id] ??= SharedCosts::perPortion($i)['amount']);
            $hpp += $each * $byMenu[$m->id];
        }
        // Per cost, per calendar month: active days in the period ÷ days in that month × monthly amount; rounded once, on the total.
        $operating = 0.0;
        foreach (OperatingCost::where('active_from', '<=', $to)->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>=', $from))->get() as $c) {
            for ($m = $from->startOfMonth(); $m <= $to; $m = $m->addMonth()) {
                $a = max($from, $m, CarbonImmutable::parse($c->active_from->toDateString()));
                $b = min($to, $m->endOfMonth()->startOfDay(), $c->active_until ? CarbonImmutable::parse($c->active_until->toDateString()) : $to);
                $a <= $b && $operating += $c->monthly_amount * ($a->diffInDays($b) + 1) / $m->daysInMonth;
            }
        }
        $operating = (int) round($operating);
        $portions = array_sum($byMenu);
        $margin = $portions > 0 ? ($net - $hpp) / $portions : 0;

        return ['net_sales' => $net, 'hpp' => $hpp, 'operating' => $operating, 'net_profit' => $net - $hpp - $operating, 'portions' => $portions,
            'break_even_portions' => $margin > 0 ? (int) ceil($operating / $margin) : null];
    }
}
