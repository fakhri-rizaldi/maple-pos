<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Staff profile extras. Existing rows keep NULL ("unknown"), so the Users page shows a dash instead of an invented date.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('username'); // normalised: 62812…
            $table->string('photo_path')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('pin_changed_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->boolean('must_change_pin')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['phone', 'photo_path', 'last_login_at', 'pin_changed_at', 'deactivated_at', 'must_change_pin']));
    }
};
