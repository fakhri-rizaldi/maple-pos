<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_favourites', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'menu_item_id']);
        });

        // One feedback link per bill: the random token is the only key, split receipts share it.
        Schema::create('bill_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->timestamp('sent_at')->nullable(); // set once, with the ratings
            $table->timestamps();
        });

        Schema::create('item_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_feedback_id')->constrained('bill_feedback')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('stars');
            $table->string('comment', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['bill_feedback_id', 'menu_item_id']);
            $table->index('menu_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_ratings');
        Schema::dropIfExists('bill_feedback');
        Schema::dropIfExists('menu_favourites');
    }
};
