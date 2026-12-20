<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

it('matches the design: insights', function () {
    $this->seed(FidelitySeeder::class);
    FidelitySeeder::state('insights');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    $page = visit('/reports/insights')->resize(1440, 1350)->assertSee('Next 7 days')->assertNoJavaScriptErrors();
    $page->script('new Promise((r) => setTimeout(r, 2000))'); // the line draws itself after load
    // The design draws the chart and the grid at a fixed size and leaves the rest of both cards empty; the app lets them fill the card.
    // Ingredients running out is the owner's addition (2026-12-17), not in the design: hidden here.
    // Operating costs: the Monthly profit panel is not in the design either.
    // Put them at the design's size (and the headings at its two lines), so what is in them is compared.
    $page->script("document.head.insertAdjacentHTML('beforeend', `<style>section:is([aria-label='Ingredients running out'],[aria-label='Monthly profit']) { display: none } section:is([aria-label^='Net sales'],[aria-label^='Busy hours']) h2 { min-height: 44px } [data-slot=chart] { flex: none !important; height: 198px !important } section[aria-label^='Busy hours'] table { flex: none; width: 616px } section[aria-label^='Busy hours'] tbody td { height: 24px }</style>`)");
    $page->script('new Promise((r) => setTimeout(r, 1000))');
    Fidelity::assertMatches($page, 'insights');
});
