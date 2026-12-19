<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // null = refunded before this column existed: ShiftService reads it as "cash when the payment method is cash".
    public function up(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->boolean('refund_cash')->nullable());
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('refund_cash'));
    }
};
