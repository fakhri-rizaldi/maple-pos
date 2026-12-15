<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->unsignedInteger('discount')->default(0)->after('total'); // receipt-level; total is already net of it
            $table->string('photo_path')->nullable()->after('supplier_note_no');
        });
        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            $table->unsignedInteger('discount')->default(0)->after('line_total'); // this line's share, set when the receipt posts
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_lines', fn (Blueprint $t) => $t->dropColumn('discount'));
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->dropColumn(['discount', 'photo_path']));
    }
};
