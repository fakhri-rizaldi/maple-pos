<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\Setting;
use App\Services\Insights\Params;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Suggested to buy: what to order, from the last 14 business days of consumption (Phase 4 swaps usage for the forecast). */
class Restock
{
    public const DAYS = 14;

    public const LIMIT = 5;

    /** @return list<array<string, mixed>> the ingredients running out first, at most LIMIT */
    public static function suggestions(?CarbonImmutable $now = null, bool $withStock = true): array
    {
        $now = $now ?? CarbonImmutable::now();
        $today = BusinessDay::date($now);
        [$h, $m] = array_map('intval', explode(':', Setting::get('business_day_start')));
        $from = $today->subDays(self::DAYS - 1)->setTime($h, $m); // the window includes the running business day

        // One grouped query for all usage. Sales are negative and return_void (a voided sale) positive, so they net out, as does an undone shared_replace (positive, same type); a negative total counts as no usage.
        $usage = DB::table('stock_movements')->whereIn('type', ['sale', 'return_void', 'waste_void', 'waste_spoiled', 'shared_replace'])->where('created_at', '>=', $from)
            ->groupBy('ingredient_id')->selectRaw('ingredient_id, -sum(qty_change) as used')->havingRaw('-sum(qty_change) > 0')->pluck('used', 'ingredient_id');
        if ($usage->isEmpty()) {
            return [];
        }

        // The purchase unit last received from the ingredient's supplier (posted receipts only).
        $lastUnit = DB::table('goods_receipt_lines as l')->join('goods_receipts as g', 'g.id', '=', 'l.goods_receipt_id')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->where('g.status', 'posted')->whereColumn('g.supplier_id', 'i.supplier_id')->whereIn('l.ingredient_id', $usage->keys())
            ->orderBy('l.ingredient_id')->orderByDesc('g.posted_at')->orderByDesc('l.id')
            ->selectRaw('distinct on (l.ingredient_id) l.ingredient_id, l.purchase_unit_id')->pluck('purchase_unit_id', 'ingredient_id');

        $params = Params::current();
        $rows = [];
        foreach (Ingredient::with(['baseUnit', 'supplier', 'purchaseUnits' => fn ($q) => $q->orderBy('id')])->where('is_active', true)->whereIn('id', $usage->keys())->get() as $i) {
            $daily = (float) $usage[$i->id] / self::DAYS;
            $unit = $i->purchaseUnits->firstWhere('id', $lastUnit[$i->id] ?? null) ?? $i->purchaseUnits->first();
            if (! $unit) {
                continue; // every ingredient has one; guards a hand-edited row
            }
            $lead = $i->effectiveLeadTime();
            $stock = $i->stock_qty;
            $buy = max(0.0, $daily * ($lead + $i->buy_every_days) + $i->min_stock - $stock);
            $units = (int) ceil(round($buy / $unit->contains_qty, 6));
            $left = max(0.0, $stock / $daily);
            $rows[] = [
                'id' => $i->id,
                'name' => $i->name,
                'stock' => $stock,
                'daily_usage' => $daily,
                'days_left' => $left,
                'tone' => $left <= $params->get('stock.danger_days') ? 'danger' : ($left <= $params->get('stock.warning_days') ? 'warning' : 'success'),
                'buy_units' => $units,
                'unit_name' => $unit->name,
                'base_qty' => $units * $unit->contains_qty,
                'base_unit' => $i->baseUnit->symbol,
                'order_by' => $today->addDays((int) floor(max(0, $left - $lead)))->toDateString(),
                'enough_until' => $units === 0 ? $today->addDays((int) floor($left))->toDateString() : null,
            ];
        }
        usort($rows, fn ($a, $b) => [$a['days_left'], $a['name']] <=> [$b['days_left'], $b['name']]);
        // Without stock.history the card shows only what to buy and when to order; rows with nothing to buy are dropped (their "enough until" date would give the stock away).
        if (! $withStock) {
            $rows = array_filter($rows, fn ($r) => $r['buy_units'] > 0);
        }
        $rows = array_slice($rows, 0, self::LIMIT);

        return $withStock ? $rows : array_map(fn ($r) => array_diff_key($r, array_flip(['stock', 'days_left', 'tone', 'daily_usage', 'enough_until'])), $rows);
    }
}
