<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category')->nullable();
            $table->foreignId('base_unit_id')->constrained('units');
            $table->decimal('stock_qty', 14, 3)->default(0); // changed only by the stock ledger
            $table->decimal('avg_cost', 14, 4)->default(0); // per base unit; changed only by the stock ledger
            $table->smallInteger('yield_pct')->default(100);
            $table->decimal('min_stock', 14, 3)->default(0);
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->smallInteger('lead_time_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ingredients');
    }
};
