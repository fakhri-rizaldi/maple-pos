<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->enum('type', ['percent', 'amount']);
            $table->unsignedInteger('value');
            $table->jsonb('days'); // ISO weekdays 1-7
            $table->time('starts_at')->nullable(); // both null = all day; ends_at <= starts_at runs past midnight
            $table->time('ends_at')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('menu_discount_item', function (Blueprint $table) {
            $table->foreignId('menu_discount_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->unique(['menu_discount_id', 'menu_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_discount_item');
        Schema::dropIfExists('menu_discounts');
    }
};
