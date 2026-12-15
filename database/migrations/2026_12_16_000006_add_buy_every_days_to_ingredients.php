<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ingredients', fn (Blueprint $t) => $t->smallInteger('buy_every_days')->default(7)); // days between purchases; feeds Suggested to buy
    }

    public function down(): void
    {
        Schema::table('ingredients', fn (Blueprint $t) => $t->dropColumn('buy_every_days'));
    }
};
