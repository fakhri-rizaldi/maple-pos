<?php

namespace App\Models;

use App\Services\Notify;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class MenuItem extends Model
{
    protected $fillable = ['menu_category_id', 'name', 'description', 'price', 'is_available', 'show_in_qr', 'allow_notes', 'archived_at'];

    protected $casts = ['archived_at' => 'datetime', 'price' => 'int', 'is_available' => 'boolean', 'show_in_qr' => 'boolean', 'allow_notes' => 'boolean'];

    protected static function booted(): void
    {
        // The other way an item becomes unavailable: someone switches it off. Switching it on closes the "sold out" item again (whatever caused it).
        static::updated(function (self $item) {
            if (! $item->wasChanged('is_available') || $item->archived_at) {
                return;
            }
            $item->is_available
                ? Notify::done("soldout:{$item->id}")
                : Notify::safely(fn () => Notify::event('menu_sold_out', ['title' => "{$item->name} is sold out", 'detail' => 'Switched off'.(Auth::user() ? ' by '.Auth::user()->name : ''), 'subject' => "soldout:{$item->id}"], "soldout:{$item->id}:off:".now()->timestamp));
        });
    }

    /** True once an order line points at it: such an item can only be archived, never deleted. */
    public function isReferenced(): bool
    {
        return OrderLine::where('menu_item_id', $this->id)->exists();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    /** Shared ingredients (frying oil...) whose cycle cost this item carries. */
    public function sharedIngredients(): BelongsToMany
    {
        return $this->belongsToMany(Ingredient::class, 'shared_ingredient_menu_item')->whereNotNull('ingredients.shared_batch_qty');
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }

    public function optionGroups(): HasMany
    {
        return $this->hasMany(OptionGroup::class)->orderBy('sort');
    }

    /** Cost of one portion without options, in whole rupiah. */
    public function portionCost(): int
    {
        return (int) round($this->loadMissing('recipeLines.ingredient')->recipeLines
            ->sum(fn (RecipeLine $l) => $l->base_qty * $l->ingredient->recipeCostPerBase()));
    }

    /**
     * Base units each ingredient needs for one portion with the chosen options.
     * Choices of other items are ignored; an ingredient never needs less than 0.
     *
     * @param  list<int>  $choiceIds
     * @return array<int, float>
     */
    public function ingredientNeeds(array $choiceIds = []): array
    {
        $needs = $this->loadMissing('recipeLines')->recipeLines->groupBy('ingredient_id')->map(fn ($lines) => $lines->sum('base_qty'))->all();

        $adjust = OptionRecipeLine::whereHas('choice.group', fn ($q) => $q->where('menu_item_id', $this->id))
            ->whereIn('option_choice_id', $choiceIds)->get();
        foreach ($adjust as $line) {
            $needs[$line->ingredient_id] = ($needs[$line->ingredient_id] ?? 0) + $line->base_qty;
        }

        return array_map(fn ($qty) => max(0.0, round((float) $qty, 3)), $needs);
    }
}
