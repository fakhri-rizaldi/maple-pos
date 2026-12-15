<?php

use App\Models\Ingredient;
use Illuminate\Database\Migrations\Migration;

// Ingredients saved without a purchase unit could not be received ("lines.0.purchase_unit_id is required").
return new class extends Migration
{
    public function up(): void
    {
        Ingredient::with('baseUnit')->doesntHave('purchaseUnits')->each(fn (Ingredient $i) => $i->ensureBasePurchaseUnit());
    }

    public function down(): void
    {
        // Kept: the rows may already be used by goods receipts.
    }
};
