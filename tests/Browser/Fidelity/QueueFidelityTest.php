<?php

use App\Models\Setting;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

it('matches the design: TV queue', function () {
    FidelitySeeder::state('queue-tv');
    $page = visit('/queue?token='.Setting::get('queue_display_token'))->resize(1920, 1080)->assertSee('T-018')->assertSee('#MK10260');
    // The kitchen marks T-015 ready: the board shows it first, highlighted. No websocket in the test, so the TV is refreshed by hand.
    FidelitySeeder::state('queue-ready');
    $page->refresh()->assertSee('Just ready');

    // R17: the opening-hours footer line is not in the FigCraft design.
    $page->script("document.querySelector('[data-open-today]').style.display = 'none'");

    Fidelity::assertMatches($page, 'queue-tv');
});
