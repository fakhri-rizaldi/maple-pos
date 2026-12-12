<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->enum('type', ['goods_receipt', 'sale', 'return_void', 'waste_void', 'adjustment']);
            $table->decimal('qty_change', 14, 3);
            $table->decimal('balance_after', 14, 3);
            $table->decimal('unit_cost', 14, 4); // per base unit: purchase price for goods_receipt, else avg_cost when written
            $table->nullableMorphs('reference');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete(); // required when posting
            $table->date('received_on');
            $table->string('supplier_note_no')->nullable();
            $table->enum('status', ['draft', 'posted'])->default('draft');
            $table->integer('total')->default(0);
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_unit_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 10, 3);
            $table->integer('price');
            $table->integer('line_total');
            $table->decimal('base_qty', 14, 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('stock_movements');
    }
};
