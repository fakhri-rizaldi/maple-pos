<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A discount covers all items, some categories (items added later included) or picked items. Existing ones stay "items" with the same items. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_discounts', function (Blueprint $table) {
            $table->enum('scope', ['all', 'categories', 'items'])->default('items');
        });

        Schema::create('menu_discount_category', function (Blueprint $table) {
            $table->foreignId('menu_discount_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_category_id')->constrained()->cascadeOnDelete();
            $table->unique(['menu_discount_id', 'menu_category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_discount_category');
        Schema::table('menu_discounts', fn (Blueprint $table) => $table->dropColumn('scope'));
    }
};
