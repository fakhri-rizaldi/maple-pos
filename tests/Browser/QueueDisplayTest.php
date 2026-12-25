<?php

use App\Models\Setting;
use Carbon\CarbonImmutable;
use Database\Seeders\FidelitySeeder;

it('shows the closed screen outside opening hours', function () {
    Setting::put('opens', '10:00');
    Setting::put('closes', '22:00');
    Setting::put('open_days', [1, 2, 3, 4, 5, 6, 7]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 23:00', 'Asia/Jakarta'));

    visit('/queue?token='.Setting::get('queue_display_token'))->resize(1920, 1080)
        ->assertSee("We're closed")->assertSee('Opens at 10:00 tomorrow')->assertDontSee('Preparing');
});

it('keeps ready orders on the closed screen, with the next opening', function () {
    $this->seed(FidelitySeeder::class);
    FidelitySeeder::state('queue-tv'); // 14:32: some orders preparing, some ready
    $this->travelTo(CarbonImmutable::parse('2026-12-10 23:00', 'Asia/Jakarta'));

    visit('/queue?token='.Setting::get('queue_display_token'))->resize(1920, 1080)
        ->assertSee("We're closed")->assertSee('Opens at 10:00 tomorrow')->assertSee('T-016')
        ->assertDontSee('Preparing')->assertDontSee('Watch for your order number')->assertDontSee('Your number moves to Ready');
});
