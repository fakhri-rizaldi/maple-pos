<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operating_costs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category'); // rent|wages|electricity|gas|other, checked in the controller like other parameter lists
            $table->unsignedInteger('monthly_amount'); // whole rupiah
            $table->date('active_from');
            $table->date('active_until')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_costs');
    }
};
