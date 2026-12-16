<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Clock in/out records. business_date = the trading day the record belongs to (set at clock-in, never moved).
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('business_date');
            $table->timestamp('clock_in_at');
            $table->timestamp('clock_out_at')->nullable();
            $table->boolean('auto_closed')->default(false); // "No clock-out": closed by the system
            $table->string('scheduled_start', 5)->nullable(); // snapshot of the schedule in force at clock-in (null = none: Extra)
            $table->string('scheduled_end', 5)->nullable();
            $table->string('kind', 10)->default('regular'); // regular | extra
            $table->timestamps();
            $table->index(['business_date', 'user_id']);
        });
        // At most one open record per user, enforced by the database too.
        DB::statement('create unique index attendances_one_open_per_user on attendances (user_id) where clock_out_at is null');

        // One-day overrides of the default schedule (usual = no row).
        Schema::create('attendance_day_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('kind', 10); // hours | off | leave | swap
            $table->string('start', 5)->nullable();
            $table->string('end', 5)->nullable();
            $table->foreignId('swap_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_day_changes');
        Schema::dropIfExists('attendances');
    }
};
