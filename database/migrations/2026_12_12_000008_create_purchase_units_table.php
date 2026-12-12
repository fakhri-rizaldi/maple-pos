<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->decimal('contains_qty', 14, 3); // in the ingredient's base unit
            $table->unsignedInteger('last_price')->nullable(); // rupiah per purchase unit, set by goods receipts
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_units');
    }
};
