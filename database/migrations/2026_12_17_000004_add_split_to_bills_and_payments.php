<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // split_mode: how a bill is being paid in parts ('guest' = lines per guest, 'equal' = shares of a locked total); set by the first split payment.
        Schema::table('bills', function (Blueprint $table) {
            $table->string('split_mode', 10)->nullable();
            $table->unsignedSmallInteger('split_parts')->nullable();
            $table->unsignedInteger('split_total')->nullable();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('guest_no')->nullable(); // which guest / share of a split bill this payment settles
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('guest_no'));
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn(['split_mode', 'split_parts', 'split_total']));
    }
};
