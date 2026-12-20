<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Ingredient extends Model
{
    // stock_qty and avg_cost are deliberately not fillable: only the stock ledger changes them.
    protected $fillable = ['name', 'category', 'base_unit_id', 'yield_pct', 'min_stock', 'supplier_id', 'lead_time_days', 'buy_every_days', 'is_active', 'shared_batch_qty'];

    protected $casts = ['archived_at' => 'datetime', 'stock_qty' => 'float', 'avg_cost' => 'float', 'min_stock' => 'float', 'shared_batch_qty' => 'float', 'is_active' => 'boolean'];

    /** True once recipes, stock or receipts point at it: such an ingredient can only be archived, never deleted. */
    public function isReferenced(): bool
    {
        return RecipeLine::where('ingredient_id', $this->id)->exists()
            || OptionRecipeLine::where('ingredient_id', $this->id)->exists()
            || StockMovement::where('ingredient_id', $this->id)->exists()
            || GoodsReceiptLine::where('ingredient_id', $this->id)->exists()
            || OpnameLine::where('ingredient_id', $this->id)->exists();
    }

    /** Names of menu items that are not archived and use this ingredient in a recipe or option recipe. */
    public function liveRecipeUsers(): Collection
    {
        return static::liveRecipeUsersFor([$this->id])->get($this->id, collect());
    }

    /** @return Collection<int, Collection<int, string>> ingredient id => item names */
    public static function liveRecipeUsersFor(array $ids): Collection
    {
        $direct = DB::table('recipe_lines as r')->join('menu_items as m', 'm.id', '=', 'r.menu_item_id')
            ->whereIn('r.ingredient_id', $ids)->whereNull('m.archived_at')->select('r.ingredient_id', 'm.name');
        $options = DB::table('option_recipe_lines as r')->join('option_choices as c', 'c.id', '=', 'r.option_choice_id')
            ->join('option_groups as g', 'g.id', '=', 'c.option_group_id')->join('menu_items as m', 'm.id', '=', 'g.menu_item_id')
            ->whereIn('r.ingredient_id', $ids)->whereNull('m.archived_at')->select('r.ingredient_id', 'm.name');

        return $direct->union($options)->get()->groupBy('ingredient_id')->map(fn ($rows) => $rows->pluck('name')->unique()->sort()->values());
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** Menu items that carry this ingredient's cycle cost (only when shared_batch_qty is set). */
    public function sharedMenuItems(): BelongsToMany
    {
        return $this->belongsToMany(MenuItem::class, 'shared_ingredient_menu_item');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseUnits(): HasMany
    {
        return $this->hasMany(PurchaseUnit::class);
    }

    /** Goods receipts only take purchase units, so an ingredient with none gets its base unit (×1). */
    public function ensureBasePurchaseUnit(): void
    {
        if (! $this->purchaseUnits()->exists()) {
            $this->purchaseUnits()->create(['name' => $this->baseUnit->symbol, 'contains_qty' => 1]);
        }
    }

    /** Cost of one usable base unit: average cost spread over the yield. */
    public function recipeCostPerBase(): float
    {
        return $this->avg_cost / ($this->yield_pct / 100);
    }

    public function lowStock(): bool
    {
        return $this->stock_qty < $this->min_stock;
    }

    public function effectiveLeadTime(): int
    {
        return $this->lead_time_days ?? $this->supplier?->lead_time_days ?? 1;
    }
}
