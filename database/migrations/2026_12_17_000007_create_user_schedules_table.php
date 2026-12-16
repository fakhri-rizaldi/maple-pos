<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Schedule history: the row with the latest effective_from on or before a day is the one in force that day. No row = no schedule.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            $table->string('start', 5)->nullable(); // HH:MM; null start = no default shift
            $table->string('end', 5)->nullable(); // earlier than start = night shift ending the next day
            $table->json('days_off'); // ISO weekdays, 1 = Monday … 7 = Sunday
            $table->timestamps();
            $table->unique(['user_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_schedules');
    }
};
