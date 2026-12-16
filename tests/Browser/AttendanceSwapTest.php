<?php

use App\Models\AttendanceDayChange;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;

// Thursday 10 Dec 2026, 14:40 Jakarta: the Owner swaps Ana (08:00-16:00) with Bea (12:00-20:00) for Friday 11 Dec.
it('swaps two shifts from a day chip, end to end', function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    $this->seed(PermissionSeeder::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 14:40', 'Asia/Jakarta'));
    $owner = tap(User::factory()->create(['name' => 'Boss Owner']), fn ($u) => $u->assignRole('Owner'));
    $ana = tap(User::factory()->create(['name' => 'Ana A']), fn ($u) => $u->assignRole('Kasir'));
    $bea = tap(User::factory()->create(['name' => 'Bea B']), fn ($u) => $u->assignRole('Kasir'));
    $ana->schedules()->create(['effective_from' => '2026-01-01', 'start' => '08:00', 'end' => '16:00', 'days_off' => []]);
    $bea->schedules()->create(['effective_from' => '2026-01-01', 'start' => '12:00', 'end' => '20:00', 'days_off' => []]);
    $this->actingAs($owner);

    $page = visit('/reports/attendance?week=2')->resize(1440, 960)
        ->click('button:has-text("Ana A, Fri, 11 Dec")')
        ->assertSee('Change shift · Fri, 11 Dec 2026')
        ->click('#kind-swap')
        ->assertSee('Ana on Fri 11 Dec')->assertSee('Bea on Fri 11 Dec')
        ->fill('[role=dialog] input[maxlength="200"]', 'Doctor')
        ->click('button:has-text("Save change")')
        ->assertSee('Shift changed')
        ->assertSee('Swapped shift')
        ->assertDontSee('Change shift · Fri');
    $page->assertNoJavaScriptErrors();

    expect(AttendanceDayChange::where('date', '2026-12-11')->orderBy('user_id')->get(['user_id', 'kind', 'start', 'end', 'swap_user_id', 'reason'])->toArray())->toBe([
        ['user_id' => $ana->id, 'kind' => 'swap', 'start' => '12:00', 'end' => '20:00', 'swap_user_id' => $bea->id, 'reason' => 'Doctor'],
        ['user_id' => $bea->id, 'kind' => 'swap', 'start' => '08:00', 'end' => '16:00', 'swap_user_id' => $ana->id, 'reason' => 'Doctor'],
    ]);
    CarbonImmutable::setTestNow();
});

// Ruling N: Thursday 10 Dec, 14:40. Ana forgot to clock in on Wednesday; the Owner adds the record from her staff sheet.
it('adds a forgotten clock-in from the staff sheet', function () {
    config(['app.timezone' => 'Asia/Jakarta']);
    $this->seed(PermissionSeeder::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 14:40', 'Asia/Jakarta'));
    $owner = tap(User::factory()->create(['name' => 'Boss Owner']), fn ($u) => $u->assignRole('Owner'));
    $ana = tap(User::factory()->create(['name' => 'Ana A']), fn ($u) => $u->assignRole('Kasir'));
    $ana->schedules()->create(['effective_from' => '2026-01-01', 'start' => '08:00', 'end' => '16:00', 'days_off' => []]);
    $this->actingAs($owner);

    $page = visit("/reports/attendance?week=2&open={$ana->id}&dweek=2")->resize(1440, 960)
        ->click('[aria-label="Add In/Out, Wed, 9 Dec"]')
        ->assertSee('Add In / Out · Wed, 9 Dec')
        ->fill('internal:label="Clock in"i', '2026-12-09T08:10')
        ->fill('internal:label="Clock out"i', '2026-12-09T16:00');
    $page->click('button:has-text("Add record")')->assertSee('Attendance added')->assertNoJavaScriptErrors();

    expect(App\Models\Attendance::where('user_id', $ana->id)->sole())->scheduled_start->toBe('08:00')->kind->toBe('regular');
    CarbonImmutable::setTestNow();
});
