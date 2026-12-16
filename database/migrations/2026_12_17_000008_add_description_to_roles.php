<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->string('description', 120)->nullable());
        foreach (['Owner' => 'Full access, cannot be changed', 'Kasir' => 'Cashier, also serves tables', 'Dapur' => 'Kitchen Display, deliveries, waste and stock counts'] as $name => $text) {
            DB::table('roles')->where('name', $name)->whereNull('description')->update(['description' => $text]);
        }
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('description'));
    }
};
