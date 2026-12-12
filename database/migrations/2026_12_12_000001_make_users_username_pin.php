<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email', 'password']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->unique();
            $table->string('pin');
            $table->boolean('is_active')->default(true);
            $table->smallInteger('failed_pin_attempts')->default(0);
            $table->timestamp('locked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'pin', 'is_active', 'failed_pin_attempts', 'locked_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->unique();
            $table->string('password');
        });
    }
};
