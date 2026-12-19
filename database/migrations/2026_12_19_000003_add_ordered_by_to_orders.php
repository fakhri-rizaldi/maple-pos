<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who placed the order (guest's typed name or the cashier) and, for QR orders, the phone it came from.
        Schema::table('orders', function (Blueprint $table) {
            $table->string('ordered_by')->nullable();
            $table->string('device_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['ordered_by', 'device_id']));
    }
};
