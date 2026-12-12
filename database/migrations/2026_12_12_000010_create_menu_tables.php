<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->smallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_category_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('description')->nullable();
            $table->unsignedInteger('price');
            $table->string('photo_path')->nullable();
            $table->boolean('is_available')->default(true);
            $table->boolean('show_in_qr')->default(true);
            $table->boolean('allow_notes')->default(true);
            $table->smallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 10, 3); // as typed, in unit_id
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->decimal('base_qty', 14, 3); // what stock deducts
        });

        Schema::create('option_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->smallInteger('min_select')->default(0);
            $table->smallInteger('max_select')->default(1);
            $table->smallInteger('sort')->default(0);
        });

        Schema::create('option_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('option_group_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->integer('price_delta')->default(0);
            $table->smallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('option_recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('option_choice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('base_qty', 14, 3); // may be negative: "No cheese" = -1 slice
        });
    }

    public function down(): void
    {
        foreach (['option_recipe_lines', 'option_choices', 'option_groups', 'recipe_lines', 'menu_items', 'menu_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
