<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Locks in a row since the last good PIN: the first lasts 15 minutes, later ones an hour. */
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->smallInteger('pin_locks')->default(0));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('pin_locks'));
    }
};
