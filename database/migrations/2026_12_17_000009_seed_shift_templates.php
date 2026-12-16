<?php

use App\Models\ParameterValue;
use Illuminate\Database\Migrations\Migration;

// Only the new list: re-running the full seed would bring back defaults staff deleted on purpose.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['08:00–16:00', '12:00–20:00', '16:00–23:00'] as $name) {
            ParameterValue::ensure('shift_template', $name);
        }
    }

    public function down(): void
    {
        // Values stay: schedules may have been picked from them.
    }
};
