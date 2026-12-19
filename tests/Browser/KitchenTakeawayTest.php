<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

it('marks a takeaway line on a dine-in ticket on the kitchen display', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($cashier = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place([
        'type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1, 'choice_ids' => [], 'takeaway' => true]],
    ], $cashier, (string) Str::uuid());

    actingAsDemo('budi');
    visit('/kitchen')->resize(1024, 768)->assertSee('TAKEAWAY')->assertNoJavaScriptErrors();
});
