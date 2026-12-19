<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The line a copy was cut from (a split-by-item payment or a part void): the sale stock stays on that root line, voids share it out by units. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->foreignId('split_from_id')->nullable()->index()->constrained('order_lines')->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropConstrainedForeignId('split_from_id'));
    }
};
