<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One small table for every Parameters list that has no table of its own (units and menu categories do).
        Schema::create('parameter_values', function (Blueprint $table) {
            $table->id();
            $table->string('group', 40);
            $table->string('name');
            $table->smallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->json('meta')->nullable();
            $table->unique(['group', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parameter_values');
    }
};
