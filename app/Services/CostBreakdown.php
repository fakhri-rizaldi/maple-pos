<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Services\Insights\Forecast;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** What one portion costs: recipe + shared ingredients (HPP), then its share of the monthly operating costs. Computed on read, never stored. */
class CostBreakdown
{
    /** HPP of one portion as the menu page counts it: recipe + each shared ingredient's share. $perShared caches the shares across items. */
    public static function hpp(MenuItem $m, array &$perShared = []): int
    {
        return $m->portionCost() + $m->sharedIngredients->sum(fn ($i) => $perShared[$i->id] ??= SharedCosts::perPortion($i)['amount']);
    }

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
        // Paid lines only, in the payment window net sales uses (a live unpaid order has no sales yet, so no HPP).
        $lines = DB::table('order_lines as l')->join('orders as o', 'o.id', '=', 'l.order_id')->join('payments as p', 'p.id', '=', 'l.payment_id')
            ->whereNull('l.voided_at')->whereNull('p.refunded_at')->whereNotIn('o.status', ['rejected', 'voided'])
            ->where('p.created_at', '>=', $start)->where('p.created_at', '<', $end)
            ->whereNotNull('l.menu_item_id')->get(['l.menu_item_id', 'l.qty', 'l.unit_cost', 'l.choice_ids']);
        $byMenu = [];
        foreach ($lines as $l) {
            $byMenu[$l->menu_item_id] = ($byMenu[$l->menu_item_id] ?? 0) + (int) $l->qty;
        }
        $items = MenuItem::with(['sharedIngredients', 'recipeLines.ingredient'])->whereIn('id', array_keys($byMenu))->get()->keyBy('id');
        // Each line as made, frozen at sale time (extras included); a line without a stored cost is priced at today's cost.
        $priced = [];
        $hpp = 0;
        foreach ($lines as $l) {
            $ids = json_decode($l->choice_ids ?? '[]', true) ?: [];
            sort($ids);
            $hpp += (int) $l->qty * ($l->unit_cost ?? ($priced[$l->menu_item_id.'|'.implode(',', $ids)] ??= isset($items[$l->menu_item_id]) ? LineCost::of($items[$l->menu_item_id], $ids) : 0));
        }
        // The cycle share of shared ingredients (frying oil) for linked menus, as the menu page adds it; recipe amounts of a shared ingredient are already in unit_cost.
        $perShared = [];
        foreach ($items as $m) {
            $hpp += $m->sharedIngredients->sum(fn ($i) => $perShared[$i->id] ??= SharedCosts::perPortion($i)['amount']) * $byMenu[$m->id];
        }
        $operating = self::operating($from, $to);
        $portions = array_sum($byMenu);
        $gross = $net - $hpp;
        // Break-even answers "how many portions this month": the full month's operating costs over the margin so far.
        $full = self::operating($from->startOfMonth(), $to->endOfMonth()->startOfDay());

        return ['net_sales' => $net, 'hpp' => $hpp, 'operating' => $operating, 'net_profit' => $net - $hpp - $operating, 'portions' => $portions,
            'break_even_portions' => $portions > 0 && $gross > 0 ? intdiv($full * $portions + $gross - 1, $gross) : null];
    }

    /** Per cost, per calendar month: active days in the period ÷ days in that month × monthly amount; rounded once, on the total. */
    public static function operating(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $operating = 0.0;
        foreach (OperatingCost::where('active_from', '<=', $to)->where(fn ($q) => $q->whereNull('active_until')->orWhere('active_until', '>=', $from))->get() as $c) {
            for ($m = $from->startOfMonth(); $m <= $to; $m = $m->addMonth()) {
                $a = max($from, $m, CarbonImmutable::parse($c->active_from->toDateString()));
                $b = min($to, $m->endOfMonth()->startOfDay(), $c->active_until ? CarbonImmutable::parse($c->active_until->toDateString()) : $to);
                $a <= $b && $operating += $c->monthly_amount * ($a->diffInDays($b) + 1) / $m->daysInMonth;
            }
        }

        return (int) round($operating);
    }
}
