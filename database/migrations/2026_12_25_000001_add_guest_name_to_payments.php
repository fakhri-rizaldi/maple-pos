<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The name the cashier gave one guest of a split bill; it prints on that guest's receipt. */
    public function up(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->string('guest_name', 40)->nullable());
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('guest_name'));
    }
};
