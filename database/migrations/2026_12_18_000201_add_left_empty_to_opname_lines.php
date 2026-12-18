<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set at submit when the counter left a line empty (taken as the system quantity).
        Schema::table('opname_lines', fn (Blueprint $t) => $t->boolean('left_empty')->default(false));
    }

    public function down(): void
    {
        Schema::table('opname_lines', fn (Blueprint $t) => $t->dropColumn('left_empty'));
    }
};
