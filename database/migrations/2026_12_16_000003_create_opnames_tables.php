<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opnames', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->string('title');
            $table->string('scope'); // "All ingredients", a category name, or "Chosen items"
            $table->enum('status', ['counting', 'submitted', 'posted', 'cancelled'])->default('counting')->index();
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // who started and counted
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('opname_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opname_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete()->index();
            // Taken under the ingredient's row lock at start: stock then, and the last ledger movement already in it.
            $table->decimal('snapshot_qty', 14, 3);
            $table->unsignedBigInteger('snapshot_movement_id')->default(0);
            $table->decimal('counted_qty', 14, 3)->nullable();
            $table->string('note')->nullable();
            // Frozen when the count is posted.
            $table->decimal('expected_qty', 14, 3)->nullable();
            $table->decimal('difference', 14, 3)->nullable();
            $table->decimal('unit_cost', 14, 4)->nullable();
            $table->string('reason')->nullable();
            $table->unique(['opname_id', 'ingredient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opname_lines');
        Schema::dropIfExists('opnames');
    }
};
