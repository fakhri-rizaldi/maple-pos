<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const INDEXES = [
        'order_lines' => ['order_id'], 'orders' => ['bill_id'],
        'payments' => ['created_at', 'refunded_at', 'shift_id', 'refund_shift_id'], 'shifts' => ['opened_at'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $cols) {
            foreach ($cols as $c) {
                DB::statement("create index if not exists {$table}_{$c}_index on {$table} ({$c})");
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $cols) {
            foreach ($cols as $c) {
                DB::statement("drop index if exists {$table}_{$c}_index");
            }
        }
    }
};
