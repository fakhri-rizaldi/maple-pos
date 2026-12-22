<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Opening cash near the int4 cap plus the day's cash sales overflowed expected_cash, and the shift could never close. */
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $t) {
            foreach (['opening_cash', 'counted_cash', 'expected_cash', 'difference'] as $c) {
                $t->bigInteger($c)->nullable($c !== 'opening_cash')->change();
            }
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $t) {
            foreach (['opening_cash', 'counted_cash', 'expected_cash', 'difference'] as $c) {
                $t->integer($c)->nullable($c !== 'opening_cash')->change();
            }
        });
    }
};
