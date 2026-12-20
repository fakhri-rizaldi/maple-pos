<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Goods bought at a shop that is not a registered supplier: supplier_id stays null, the shop is named here. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->string('store_name', 100)->nullable());
    }

    public function down(): void
    {
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->dropColumn('store_name'));
    }
};
