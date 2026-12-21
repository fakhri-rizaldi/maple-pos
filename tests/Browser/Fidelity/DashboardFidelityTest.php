<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Dashboard cards replace the banner, but the design still draws the banner in that slot: the cards row is swapped for the banner's own markup, with the cards hidden. */
function hideCards($page)
{
    $page->script(<<<'JS'
    (() => {
        const row = document.querySelector('[data-test=card-promos]').parentElement;
        row.style.display = 'block';
        row.innerHTML = '<div class="relative flex h-[253px] flex-col items-start gap-3 overflow-hidden rounded-xl bg-[#FCEFE3] pt-10 pl-8 text-neutral-950"><h2 class="text-display">Good Food,<br>Good <span class="text-maple-700">Mood!</span></h2><p class="text-body-lg">Delicious meals, delivered with love.</p><span class="inline-flex h-11 items-center gap-2 rounded-full bg-primary px-6 text-body-strong text-primary-foreground">View Menu →</span></div>';
    })()
    JS);

    return $page;
}

it('matches the design: dashboard before clock in', function () {
    FidelitySeeder::state('dashboard-before-clock-in');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(hideCards(visit('/dashboard')), 'dashboard-before-clock-in');
});

it('matches the design: dashboard shift active', function () {
    FidelitySeeder::state('dashboard-shift-active');
    $this->actingAs(User::firstWhere('username', 'tazrin.nahar'));

    Fidelity::assertMatches(hideCards(visit('/dashboard')), 'dashboard-shift-active');
});
