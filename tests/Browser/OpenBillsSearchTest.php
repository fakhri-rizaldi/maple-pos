<?php

use App\Models\MenuItem;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

it('filters open bills by guest name or table', function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $lines = [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]];
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T4')->id, 'guest_name' => 'Rina', 'lines' => $lines], $tazrin, (string) Str::uuid());
    OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'lines' => $lines], $tazrin, (string) Str::uuid());

    visit('/pos')->resize(1280, 800)->click('button:has-text("Open bills")')
        ->assertSee('Rina')->assertSee('Budi')
        ->fill('internal:label="Search name or table…"', 't4')->assertSee('Rina')->assertDontSee('Budi')
        ->fill('internal:label="Search name or table…"', 'budi')->assertSee('Budi')->assertDontSee('Rina')
        ->fill('internal:label="Search name or table…"', 'zzz')->assertSee('No open bills match')
        ->click('[aria-label="Clear search"]')->assertSee('Rina')->assertSee('Budi')
        ->assertNoJavaScriptErrors();
});
