<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How many units one bundle holds. A split bill cuts lines in two, so the number of bundles cannot be read back from the lines without it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->smallInteger('bundle_units')->nullable());
        DB::statement('update order_lines l set bundle_units = g.n from (select bundle_group, count(*) as n from order_lines where bundle_group is not null group by bundle_group) g where g.bundle_group = l.bundle_group');
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('bundle_units'));
    }
};
