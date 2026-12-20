<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_replacements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->decimal('batch_qty', 14, 3);
            $table->unsignedInteger('unit_cost'); // whole rupiah for the batch at replace time
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('replaced_at');
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_replacements');
    }
};
