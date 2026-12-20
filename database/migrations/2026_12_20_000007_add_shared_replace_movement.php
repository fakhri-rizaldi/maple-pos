<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TYPES = ['goods_receipt', 'sale', 'return_void', 'waste_void', 'adjustment', 'waste_spoiled'];

    public function up(): void
    {
        $this->setTypes([...self::TYPES, 'shared_replace']);
    }

    public function down(): void
    {
        DB::table('shared_replacements')->update(['stock_movement_id' => null]);
        DB::table('stock_movements')->where('type', 'shared_replace')->delete();
        $this->setTypes(self::TYPES);
    }

    /** Laravel's enum on PostgreSQL is a varchar with a check constraint. */
    private function setTypes(array $types): void
    {
        DB::statement('alter table stock_movements drop constraint stock_movements_type_check');
        DB::statement('alter table stock_movements add constraint stock_movements_type_check check (type in ('.implode(',', array_map(fn ($t) => "'$t'", $types)).'))');
    }
};
