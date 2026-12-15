<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\OptionChoice;
use Illuminate\Validation\ValidationException;

/** Sold-out rules from stock; every call reads the database fresh. */
class Availability
{
    /** @return list<int> */
    public static function soldOutItemIds(): array
    {
        $stock = Ingredient::pluck('stock_qty', 'id');

        return MenuItem::with('category', 'recipeLines')->get()
            ->filter(fn (MenuItem $i) => ! $i->is_available || ! $i->category->is_active || ! self::covers(self::recipeNeeds($i), $stock))
            ->pluck('id')->values()->all();
    }

    /** @return list<int> */
    public static function disabledChoiceIds(): array
    {
        $stock = Ingredient::pluck('stock_qty', 'id');
        $ids = [];
        foreach (MenuItem::with('recipeLines', 'optionGroups.choices.recipeLines')->get() as $item) {
            foreach ($item->optionGroups->flatMap->choices as $choice) {
                if (! self::choiceAvailable($item, $choice, $stock)) {
                    $ids[] = $choice->id;
                }
            }
        }

        return $ids;
    }

    /** @param  list<int>  $choiceIds */
    public static function assertOrderable(MenuItem $item, array $choiceIds, int $qty): void
    {
        $item->load('category', 'recipeLines', 'optionGroups.choices.recipeLines');
        $stock = Ingredient::pluck('stock_qty', 'id');

        if ($item->archived_at) {
            throw ValidationException::withMessages(['item' => "{$item->name} is no longer on the menu"]);
        }
        if (! $item->is_available || ! $item->category->is_active || ! self::covers(self::recipeNeeds($item), $stock)) {
            throw ValidationException::withMessages(['item' => "{$item->name} is sold out"]);
        }
        foreach ($item->optionGroups->flatMap->choices->whereIn('id', $choiceIds) as $choice) {
            if (! self::choiceAvailable($item, $choice, $stock)) {
                throw ValidationException::withMessages(['choices' => "{$choice->name} is not available"]);
            }
        }
        // ingredientNeeds applies chosen options (incl. negatives) and the 0 floor.
        if (! self::covers($item->ingredientNeeds($choiceIds), $stock, $qty)) {
            throw ValidationException::withMessages(['qty' => "Not enough stock for {$qty} x {$item->name}"]);
        }
    }

    /**
     * Whole-order check: per-line checks alone let two lines of one order share the last portion.
     *
     * @param  array<int, float>  $needs  base qty per ingredient id, summed over all lines × qty
     */
    public static function assertCovers(array $needs): void
    {
        if (! self::covers($needs, Ingredient::whereKey(array_keys($needs))->pluck('stock_qty', 'id'))) {
            throw ValidationException::withMessages(['lines' => 'Not enough stock for this order']);
        }
    }

    /** @return array<int, float> */
    private static function recipeNeeds(MenuItem $item): array
    {
        return $item->recipeLines->groupBy('ingredient_id')->map(fn ($l) => $l->sum('base_qty'))->all();
    }

    private static function choiceAvailable(MenuItem $item, OptionChoice $choice, $stock): bool
    {
        if (! $choice->is_active) {
            return false;
        }
        $needs = self::recipeNeeds($item);
        foreach ($choice->recipeLines->where('base_qty', '>', 0) as $line) {
            $needs[$line->ingredient_id] = ($needs[$line->ingredient_id] ?? 0) + $line->base_qty;
        }

        return self::covers($needs, $stock);
    }

    /** @param array<int, float> $needs */
    private static function covers(array $needs, $stock, int $qty = 1): bool
    {
        foreach ($needs as $ingredientId => $need) {
            if ($need * $qty > ($stock[$ingredientId] ?? 0) + 1e-9) {
                return false;
            }
        }

        return true;
    }
}
