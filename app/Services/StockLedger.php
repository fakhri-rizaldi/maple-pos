<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/** The only writer of ingredients.stock_qty (and, on receipt, avg_cost). */
class StockLedger
{
    /**
     * Caller holds the transaction; the ingredient row stays locked until it commits.
     * unit_cost is the current avg_cost unless the caller knows the movement's own cost (a receipt's purchase price).
     */
    public static function move(Ingredient $ingredient, float $qtyChange, string $type, ?Model $reference = null, ?string $note = null, ?float $unitCost = null, ?string $idempotencyKey = null, ?string $wasteReason = null): StockMovement
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('StockLedger::move must run inside a transaction.');
        }

        $row = Ingredient::lockForUpdate()->findOrFail($ingredient->id);
        $before = $row->stock_qty;
        $qtyChange = round($qtyChange, 3);
        $balance = round($row->stock_qty + $qtyChange, 3);
        $row->forceFill(['stock_qty' => $balance])->save();

        // Keep the caller's instance current without touching its other attributes.
        foreach (['stock_qty' => $balance, 'avg_cost' => $row->avg_cost] as $key => $value) {
            $ingredient->setAttribute($key, $value)->syncOriginalAttribute($key);
        }

        $movement = StockMovement::create([
            'ingredient_id' => $row->id,
            'type' => $type,
            'qty_change' => $qtyChange,
            'balance_after' => $balance,
            'unit_cost' => round($unitCost ?? $row->avg_cost, 4),
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'user_id' => Auth::id(),
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
            'waste_reason' => $wasteReason,
        ]);
        Notify::safely(fn () => self::watch($row, $before, $balance, $movement));

        return $movement;
    }

    /**
     * Stock crossings, told once each. The ingredient row is locked here, so `$before` is exactly what the previous movement left:
     * two sales at the same moment take turns, and only the one that really crosses the line sees `before` on the good side.
     * "Below minimum" fires on going from at-or-above to below; it can fire again only after stock went back to the minimum or more.
     * "Sold out" fires for each menu item that this ingredient alone just made impossible (every other ingredient still covers it), and is
     * closed again when stock brings the item back. The movement id in the dedupe key makes each crossing its own occurrence.
     */
    private static function watch(Ingredient $i, float $before, float $after, StockMovement $m): void
    {
        $link = ['label' => 'Receive stock', 'url' => '/goods-receipts'];
        if ($after < $before) {
            if ($before >= $i->min_stock && $after < $i->min_stock) {
                Notify::event('ingredient_below_minimum', ['title' => "{$i->name} is below minimum stock", 'detail' => 'Now '.self::qty($after).' '.$i->baseUnit?->symbol.' · minimum '.self::qty($i->min_stock),
                    'subject' => "min:{$i->id}", 'action' => $link], "min:{$i->id}:{$m->id}");
            }
            foreach (self::itemsCrossed($i, $after, $before) as $item) {
                Notify::event('menu_sold_out', ['title' => "{$item->name} is sold out", 'detail' => "{$i->name} ran out", 'subject' => "soldout:{$item->id}", 'action' => $link], "soldout:{$item->id}:{$m->id}");
            }
        } elseif ($after > $before) {
            $before < $i->min_stock && $after >= $i->min_stock && Notify::done("min:{$i->id}");
            foreach (self::itemsCrossed($i, $before, $after) as $item) {
                Notify::done("soldout:{$item->id}");
            }
        }
    }

    private static function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 3, ',', '.'), '0'), ',');
    }

    /**
     * Sellable menu items whose need of this ingredient lies between the two stock levels (so this movement flipped them), and which every
     * other ingredient still covers. Two small queries at most, the second only when the first finds something.
     */
    private static function itemsCrossed(Ingredient $i, float $low, float $high)
    {
        $items = DB::table('recipe_lines as r')->join('menu_items as m', 'm.id', '=', 'r.menu_item_id')->join('menu_categories as c', 'c.id', '=', 'm.menu_category_id')
            ->where('r.ingredient_id', $i->id)->whereNull('m.archived_at')->where('m.is_available', true)->where('c.is_active', true)
            ->groupBy('m.id', 'm.name')->havingRaw('sum(r.base_qty) > ? and sum(r.base_qty) <= ?', [$low + 1e-9, $high + 1e-9])->get(['m.id', 'm.name']);
        if ($items->isEmpty()) {
            return $items;
        }
        $blocked = DB::table('recipe_lines as r')->join('ingredients as o', 'o.id', '=', 'r.ingredient_id')->whereIn('r.menu_item_id', $items->pluck('id'))->where('r.ingredient_id', '!=', $i->id)
            ->groupBy('r.menu_item_id', 'r.ingredient_id', 'o.stock_qty')->havingRaw('sum(r.base_qty) > o.stock_qty + 0.000000001')->pluck('r.menu_item_id');

        return $items->reject(fn ($item) => $blocked->contains($item->id))->values();
    }

    public static function receive(GoodsReceipt $gr): void
    {
        DB::transaction(function () use ($gr) {
            // Lock ingredients in id order so two receipts sharing ingredients cannot deadlock.
            $lines = $gr->lines()->with('purchaseUnit')->orderBy('ingredient_id')->orderBy('id')->get();
            $shares = self::spreadDiscount($lines->pluck('line_total')->all(), $gr->discount);
            // What the last posted receipt paid per base unit, read before this one adds its own movements (one query for all lines).
            $last = DB::table('stock_movements')->where('type', 'goods_receipt')->whereIn('ingredient_id', $lines->pluck('ingredient_id')->unique())
                ->selectRaw('ingredient_id, (array_agg(unit_cost order by id desc))[1] as cost')->groupBy('ingredient_id')->pluck('cost', 'ingredient_id');
            foreach ($lines as $n => $line) {
                $line->forceFill(['discount' => $shares[$n]])->save();
                $net = $line->line_total - $line->discount; // the cost basis: what was really paid for this line
                $ingredient = Ingredient::lockForUpdate()->findOrFail($line->ingredient_id);
                $ingredient->forceFill(['avg_cost' => self::averageAfter($ingredient->stock_qty, $ingredient->avg_cost, $net, $line->base_qty)])->save();
                self::move($ingredient, $line->base_qty, 'goods_receipt', $gr, unitCost: $net / $line->base_qty);
                isset($last[$line->ingredient_id]) && Notify::safely(fn () => self::priceUp($gr, $ingredient, $line->id, (float) $last[$line->ingredient_id], $net / $line->base_qty));
                $line->purchaseUnit->forceFill(['last_price' => $line->discount ? (int) round($net / $line->qty) : $line->price])->save();
            }
            // The due date is fixed now, so a later change of the supplier's term does not move it.
            $gr->forceFill(['status' => 'posted', 'posted_at' => now(), 'due_on' => $gr->received_on->copy()->addDays(ParameterValue::paymentDays($gr->supplier?->payment_terms))])->save();
        });
    }

    /** A purchase dearer than the last posted one by more than the limit (percent; 0 = every increase) tells the Owner. */
    private static function priceUp(GoodsReceipt $gr, Ingredient $i, int $lineId, float $old, float $new): void
    {
        $pct = $old > 0 ? ($new - $old) / $old * 100 : 0;
        if ($new <= $old || $pct <= NotifyEvents::limit('notify_price_increase')) {
            return;
        }
        $rp = fn (float $v) => 'Rp '.number_format($v, $v < 100 ? 2 : 0, ',', '.');
        Notify::event('purchase_price_up', ['title' => "{$i->name} price went up ".round($pct).'%', 'detail' => $rp($old).' → '.$rp($new).' per '.$i->loadMissing('baseUnit')->baseUnit?->symbol.' · '.$gr->number,
            'subject' => "price:{$gr->id}", 'action' => ['label' => 'View receipt', 'url' => "/goods-receipts/{$gr->id}"]], "price:{$gr->id}:{$lineId}");
    }

    /** Splits a receipt discount over lines in proportion to their totals; largest remainder, so the shares add up exactly. */
    public static function spreadDiscount(array $lineTotals, int $discount): array
    {
        $subtotal = array_sum($lineTotals);
        if ($discount <= 0 || $subtotal <= 0) {
            return array_fill(0, count($lineTotals), 0);
        }
        $shares = $rems = [];
        foreach (array_values($lineTotals) as $n => $t) {
            $shares[$n] = intdiv($discount * $t, $subtotal);
            $rems[$n] = ($discount * $t) % $subtotal;
        }
        arsort($rems); // stable: equal remainders keep line order
        foreach (array_slice(array_keys($rems), 0, $discount - array_sum($shares)) as $n) {
            $shares[$n]++;
        }

        return $shares;
    }

    /** Weighted average per base unit; with no stock on hand the old cost is meaningless, so the purchase price wins. */
    public static function averageAfter(float $stock, float $avgCost, int $lineTotal, float $baseQty): float
    {
        if ($baseQty <= 0) {
            throw new InvalidArgumentException('A receipt line must add a positive base quantity.');
        }

        return round($stock <= 0 ? $lineTotal / $baseQty : ($stock * $avgCost + $lineTotal) / ($stock + $baseQty), 4);
    }
}
