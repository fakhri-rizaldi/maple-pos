<?php

use App\Models\ParameterValue;
use Illuminate\Database\Migrations\Migration;

// Reasons for "Waste: restaurant mistake". Only the new list: re-running the full seed would bring back defaults staff deleted on purpose.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['Wrong item cooked', 'Dropped / damaged', 'Quality issue'] as $name) {
            ParameterValue::ensure('mistake_reason', $name);
        }
    }

    public function down(): void
    {
        // Values stay: lines may carry them.
    }
};
