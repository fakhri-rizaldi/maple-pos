<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\MenuItem;

/** Ingredient cost of one unit of a menu item as made with these choices: the needs the stock deduction uses, at each ingredient's recipe cost. */
class LineCost
{
    /** @param  list<int>  $choiceIds */
    public static function of(MenuItem $item, array $choiceIds): int
    {
        $needs = $item->ingredientNeeds($choiceIds);
        $costs = Ingredient::whereKey(array_keys($needs))->get()->mapWithKeys(fn (Ingredient $i) => [$i->id => $i->recipeCostPerBase()]);

        return (int) round(collect($needs)->sum(fn ($qty, $id) => $qty * ($costs[$id] ?? 0)));
    }
}
