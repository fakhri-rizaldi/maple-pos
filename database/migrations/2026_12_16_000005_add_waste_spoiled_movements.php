<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TYPES = ['goods_receipt', 'sale', 'return_void', 'waste_void', 'adjustment'];

    public function up(): void
    {
        $this->setTypes([...self::TYPES, 'waste_spoiled']);
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->uuid('idempotency_key')->nullable()->unique();
            $t->string('waste_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn(['idempotency_key', 'waste_reason']));
        DB::table('stock_movements')->where('type', 'waste_spoiled')->delete();
        $this->setTypes(self::TYPES);
    }

    /** Laravel's enum on PostgreSQL is a varchar with a check constraint. */
    private function setTypes(array $types): void
    {
        DB::statement('alter table stock_movements drop constraint stock_movements_type_check');
        DB::statement('alter table stock_movements add constraint stock_movements_type_check check (type in ('.implode(',', array_map(fn ($t) => "'$t'", $types)).'))');
    }
};
