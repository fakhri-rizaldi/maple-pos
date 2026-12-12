<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tables', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('area');
            $table->smallInteger('seats');
            $table->string('qr_token', 32)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Minimal bills table so "open bill" checks are real; Task 10 extends it.
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_id')->nullable()->constrained('tables')->restrictOnDelete();
            $table->string('status')->default('open');
            $table->timestamps();
        });
        DB::statement("create unique index bills_one_open_per_table on bills (table_id) where status = 'open'");
    }

    public function down(): void
    {
        Schema::dropIfExists('bills');
        Schema::dropIfExists('tables');
    }
};
