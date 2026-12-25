<?php

namespace App\Services;

use App\Models\MenuDiscount;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Scheduled per-item promos: which one applies to a line and how many rupiah it takes off. */
class MenuDiscounts
{
    /** @return Collection<int, MenuDiscount> active now, with their item and category ids */
    public static function active(?CarbonImmutable $at = null): Collection
    {
        return MenuDiscount::with(['items:id', 'categories:id'])->where('is_active', true)->orderBy('id')->get()->filter(fn (MenuDiscount $d) => Schedule::matches($d, $at))->values();
    }

    /** Percent is per line (as BillMath::lineDiscount); an amount is per unit, capped at the unit price. */
    public static function amount(string $type, int $value, int $unitPrice, int $qty): int
    {
        return $type === 'percent' ? intdiv($unitPrice * $qty * $value, 100) : min($value, $unitPrice) * $qty;
    }

    /**
     * The best promo for a priced line (largest rupiah, tie to the lowest id); bundle lines and uncovered items are returned unchanged.
     *
     * @param  Collection<int, MenuDiscount>  $active  ordered by id
     */
    public static function apply(array $line, Collection $active): array
    {
        if (isset($line['bundle_id'])) {
            return $line;
        }
        $best = null;
        $bestAmount = 0;
        foreach ($active as $d) {
            if (! $d->covers($line['item'])) {
                continue;
            }
            $amount = self::amount($d->type, $d->value, $line['unit_price'], $line['qty']);
            if ($amount > $bestAmount) { // a 0 rupiah promo (0-priced item) is no promo
                [$best, $bestAmount] = [$d, $amount];
            }
        }
        if ($best === null) {
            return $line;
        }

        return [...$line, 'menu_discount_id' => $best->id, 'discount_type' => $best->type, 'discount_amount' => $bestAmount,
            'discount_value' => $best->type === 'percent' ? $best->value : $bestAmount];
    }

    /** @return array<int, list<array{id: int, name: string, type: string, value: int}>> active promos by menu item id, for cards */
    public static function forMenu(): array
    {
        $out = [];
        $active = self::active();
        if ($active->isEmpty()) {
            return $out;
        }
        // Scopes "all" and "categories" reach items added after the promo was saved, so every live item is checked.
        $items = MenuItem::whereNull('archived_at')->get(['id', 'menu_category_id']);
        foreach ($active as $d) {
            foreach ($items as $i) {
                if ($d->covers($i)) {
                    $out[$i->id][] = ['id' => $d->id, 'name' => $d->name, 'type' => $d->type, 'value' => $d->value];
                }
            }
        }

        return $out;
    }
}
