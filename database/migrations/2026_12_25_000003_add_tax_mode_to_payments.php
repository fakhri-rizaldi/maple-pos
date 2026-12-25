<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How the payment was priced (Settings > Tax & service charge), so its receipt never changes: tax_included = menu prices held the tax,
     * which then was not added to the total. tax_rate is the rate it was priced at, for the receipt's "PPN 11% included"; older payments have none.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->boolean('tax_included')->default(false);
            $t->unsignedSmallInteger('tax_rate')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['tax_included', 'tax_rate']));
    }
};
