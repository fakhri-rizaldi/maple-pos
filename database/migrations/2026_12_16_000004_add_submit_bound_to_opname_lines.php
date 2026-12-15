<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opname_lines', function (Blueprint $table) {
            // Last ledger movement of the ingredient when the count was submitted; later movements are not part of the count.
            $table->unsignedBigInteger('submit_movement_id')->nullable()->after('snapshot_movement_id');
        });
    }

    public function down(): void
    {
        Schema::table('opname_lines', fn (Blueprint $table) => $table->dropColumn('submit_movement_id'));
    }
};
