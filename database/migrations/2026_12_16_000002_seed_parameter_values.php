<?php

use App\Models\ParameterValue;
use Illuminate\Database\Migrations\Migration;

// Existing categories, areas and payment terms become Parameters values, so no record loses its value. Safe to re-run.
return new class extends Migration
{
    public function up(): void
    {
        ParameterValue::seedFromData();
    }

    public function down(): void
    {
        // Seeded values stay: records may already refer to them.
    }
};
