<?php

use App\Models\OrderLine;
use App\Services\LineCost;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Lines sold before unit_cost existed get today's recipe cost with their options, once: from here on reports stop moving with ingredient prices. */
    public function up(): void
    {
        $memo = [];
        OrderLine::whereNull('unit_cost')->whereNotNull('menu_item_id')->with('menuItem')->chunkById(500, function ($lines) use (&$memo) {
            foreach ($lines as $l) {
                if (! $l->menuItem) {
                    continue;
                }
                $ids = $l->choice_ids ?? [];
                sort($ids);
                $l->forceFill(['unit_cost' => $memo[$l->menu_item_id.'|'.implode(',', $ids)] ??= LineCost::of($l->menuItem, $ids)])->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        // The column migration owns the column; nothing to undo here.
    }
};
