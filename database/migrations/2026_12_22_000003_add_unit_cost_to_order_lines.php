<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ingredient cost of one unit as made (recipe + chosen options), frozen at order time like unit_price. Null: not known, priced on read. */
    public function up(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->integer('unit_cost')->nullable());
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
    }
};
