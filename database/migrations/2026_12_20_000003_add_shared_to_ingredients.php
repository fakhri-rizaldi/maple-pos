<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Non-null = costed by replacement cycle (e.g. frying oil), not in recipes. The value is one batch in the base unit.
    public function up(): void
    {
        Schema::table('ingredients', fn (Blueprint $table) => $table->decimal('shared_batch_qty', 14, 3)->nullable());
    }

    public function down(): void
    {
        Schema::table('ingredients', fn (Blueprint $table) => $table->dropColumn('shared_batch_qty'));
    }
};
