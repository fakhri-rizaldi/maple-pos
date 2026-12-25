<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Whether the payment's service charge was taxed (Settings > Tax & service charge), so its order figures are re-priced as it was paid. Older payments were. */
    public function up(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->boolean('service_taxed')->default(true));
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('service_taxed'));
    }
};
