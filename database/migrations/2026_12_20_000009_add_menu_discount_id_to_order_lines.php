<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The promo a line was priced with at order time; the stored discount_* columns stay the truth. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->foreignId('menu_discount_id')->nullable()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('menu_discount_id');
        });
    }
};
