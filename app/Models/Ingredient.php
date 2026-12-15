<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ingredient extends Model
{
    // stock_qty and avg_cost are deliberately not fillable: only the stock ledger changes them.
    protected $fillable = ['name', 'category', 'base_unit_id', 'yield_pct', 'min_stock', 'supplier_id', 'lead_time_days', 'buy_every_days', 'is_active'];

    protected $casts = ['archived_at' => 'datetime', 'stock_qty' => 'float', 'avg_cost' => 'float', 'min_stock' => 'float', 'is_active' => 'boolean'];

    /** True once recipes, stock or receipts point at it: such an ingredient can only be archived, never deleted. */
    public function isReferenced(): bool
    {
        return RecipeLine::where('ingredient_id', $this->id)->exists()
            || OptionRecipeLine::where('ingredient_id', $this->id)->exists()
            || StockMovement::where('ingredient_id', $this->id)->exists()
            || GoodsReceiptLine::where('ingredient_id', $this->id)->exists()
            || OpnameLine::where('ingredient_id', $this->id)->exists();
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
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
