<?php

namespace App\Services;

use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Services\Insights\Forecast;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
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

        $revenue = BillMath::revenue($m->price); // the price less any PPN inside it

        return ['recipe' => $recipe, 'shared' => $shared, 'hpp' => $hpp, 'hpp_pct' => $revenue > 0 ? round($hpp / $revenue * 100, 1) : null,
            'overhead' => $overhead, 'full' => $full, 'net' => $full === null ? null : $revenue - $full];
    }

    /** This month's total of the costs running today. */
    public static function monthly(): int
    {
        $today = CarbonImmutable::parse(today()->toDateString());

        return self::costs()->sum(fn (OperatingCost $c) => $c->runsOn($today) ? $c->monthAmount($today) : 0);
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

    /** Each day costs that month's amounts of the costs running that day ÷ days in the month; rounded once, on the total. */
    public static function operating(CarbonImmutable $from, CarbonImmutable $to, ?Collection $costs = null): int
    {
        $costs ??= self::costs();
        $operating = 0.0;
        for ($m = $from->startOfMonth(); $m <= $to; $m = $m->addMonth()) {
            $a = max($from, $m);
            $b = min($to, $m->endOfMonth()->startOfDay());
            foreach ($costs as $c) {
                if ($amount = $c->monthAmount($m)) {
                    $days = 0;
                    for ($d = $a; $d <= $b; $d = $d->addDay()) {
                        $days += (int) $c->runsOn($d);
                    }
                    $operating += $amount * $days / $m->daysInMonth;
                }
            }
        }

        return (int) round($operating);
    }

    private static function costs(): Collection
    {
        return OperatingCost::with(['category', 'months'])->get();
    }
}
