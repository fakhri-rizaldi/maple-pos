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
        $qtyChange = round($qtyChange, 3);
        $balance = round($row->stock_qty + $qtyChange, 3);
        $row->forceFill(['stock_qty' => $balance])->save();

        // Keep the caller's instance current without touching its other attributes.
        foreach (['stock_qty' => $balance, 'avg_cost' => $row->avg_cost] as $key => $value) {
            $ingredient->setAttribute($key, $value)->syncOriginalAttribute($key);
        }

        return StockMovement::create([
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
    }

    public static function receive(GoodsReceipt $gr): void
    {
        DB::transaction(function () use ($gr) {
            // Lock ingredients in id order so two receipts sharing ingredients cannot deadlock.
            $lines = $gr->lines()->with('purchaseUnit')->orderBy('ingredient_id')->orderBy('id')->get();
            $shares = self::spreadDiscount($lines->pluck('line_total')->all(), $gr->discount);
            foreach ($lines as $n => $line) {
                $line->forceFill(['discount' => $shares[$n]])->save();
                $net = $line->line_total - $line->discount; // the cost basis: what was really paid for this line
                $ingredient = Ingredient::lockForUpdate()->findOrFail($line->ingredient_id);
                $ingredient->forceFill(['avg_cost' => self::averageAfter($ingredient->stock_qty, $ingredient->avg_cost, $net, $line->base_qty)])->save();
                self::move($ingredient, $line->base_qty, 'goods_receipt', $gr, unitCost: $net / $line->base_qty);
                $line->purchaseUnit->forceFill(['last_price' => $line->discount ? (int) round($net / $line->qty) : $line->price])->save();
            }
            // The due date is fixed now, so a later change of the supplier's term does not move it.
            $gr->forceFill(['status' => 'posted', 'posted_at' => now(), 'due_on' => $gr->received_on->copy()->addDays(ParameterValue::paymentDays($gr->supplier?->payment_terms))])->save();
        });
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
