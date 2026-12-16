<?php

use App\Models\User;
use Database\Seeders\FidelitySeeder;
use Tests\Browser\Support\Fidelity;

beforeEach(fn () => $this->seed(FidelitySeeder::class));

/** Signs in as the design's sample user; the seed is Thursday 10 Dec 2026, 14:40. */
function attendancePage(string $key, string $query = '')
{
    FidelitySeeder::state($key);
    test()->actingAs($tazrin = User::firstWhere('username', 'tazrin.nahar'));

    return [visit('/reports/attendance'.str_replace('{id}', (string) $tazrin->id, $query))->resize(1440, 960), $tazrin];
}

it('matches the design: week 1, a closed week', function () {
    [$page] = attendancePage('attendance-overview', '?week=1');
    Fidelity::assertMatches($page->hover('h1:has-text("Attendance")'), 'attendance-overview');
});

it('matches the design: the week in progress', function () {
    [$page] = attendancePage('attendance-current-week', '?week=2');
    Fidelity::assertMatches($page->hover('h1:has-text("Attendance")'), 'attendance-current-week');
});

it('matches the design: staff sheet', function () {
    [$page] = attendancePage('attendance-staff-detail', '?week=1&open={id}&dweek=1');
    Fidelity::assertMatches($page->hover('h2:has-text("Tazrin Nahar"), [data-slot=sheet-title]'), 'attendance-staff-detail');
});

it('matches the design: change shift, swap picked', function () {
    [$page, $t] = attendancePage('attendance-change-shift', '?week=2&change={id}_2026-12-11');
    $page->click('#kind-swap')->click('[aria-labelledby="swap-with"]')->click('[role=option]:has-text("Nadia Islam")')->fill('[role=dialog] input[maxlength="200"]', 'Nadia has a doctor appointment in the afternoon');
    Fidelity::assertMatches($page->hover('[role=dialog] h2'), 'attendance-change-shift');
});
