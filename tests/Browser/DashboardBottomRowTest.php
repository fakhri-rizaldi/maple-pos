<?php

use Database\Seeders\DemoSeeder;

it('shows the kitchen strip alone in the bottom row, with Total Orders only in the overview', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/dashboard')->resize(1440, 960)
        ->assertSee('Kitchen Status')
        ->assertCount('text=Total Orders', 1)
        ->assertNoJavaScriptErrors();
});
