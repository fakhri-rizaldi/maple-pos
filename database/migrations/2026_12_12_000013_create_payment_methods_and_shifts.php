<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->boolean('is_cash')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
        // Reference data the app cannot run without, so it ships with the schema rather than a seeder.
        DB::table('payment_methods')->insert([
            ['name' => 'Cash', 'is_cash' => true, 'is_active' => true],
            ['name' => 'QRIS', 'is_cash' => false, 'is_active' => false],
            ['name' => 'Debit', 'is_cash' => false, 'is_active' => false],
        ]);

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->integer('opening_cash');
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->integer('counted_cash')->nullable();
            $table->integer('expected_cash')->nullable();
            $table->integer('difference')->nullable();
            $table->string('close_note')->nullable();
            $table->timestamps();
        });
        // One open shift per outlet: at most one row without closed_at.
        DB::statement('create unique index shifts_one_open on shifts ((1)) where closed_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('payment_methods');
    }
};
