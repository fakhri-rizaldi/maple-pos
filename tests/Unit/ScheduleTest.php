<?php

use App\Models\MenuDiscount;
use App\Services\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function schedPromo(array $over = []): MenuDiscount
{
    return new MenuDiscount($over + ['days' => [1, 2, 3, 4, 5, 6, 7]]);
}

function schedAt(string $t): CarbonImmutable
{
    return CarbonImmutable::parse("$t Asia/Jakarta");
}

it('matches inside and outside the hours', function () {
    $p = schedPromo(['starts_at' => '11:00:00', 'ends_at' => '14:00:00']);

    expect(Schedule::matches($p, schedAt('2026-12-10 11:00')))->toBeTrue()
        ->and(Schedule::matches($p, schedAt('2026-12-10 13:59')))->toBeTrue()
        ->and(Schedule::matches($p, schedAt('2026-12-10 14:00')))->toBeFalse()
        ->and(Schedule::matches($p, schedAt('2026-12-10 10:59')))->toBeFalse();
});

it('counts the after-midnight part of an overnight window as the day it started', function () {
    $p = schedPromo(['days' => [4], 'starts_at' => '22:00:00', 'ends_at' => '02:00:00']); // Thursday night

    expect(Schedule::matches($p, schedAt('2026-12-11 01:00')))->toBeTrue()
        ->and(Schedule::matches($p, schedAt('2026-12-10 01:00')))->toBeFalse()
        ->and(Schedule::matches($p, schedAt('2026-12-10 23:00')))->toBeTrue();
});

it('checks the days of the week, the first and last day, and all day', function () {
    $p = schedPromo(['days' => [4], 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-17']);

    expect(Schedule::matches($p, schedAt('2026-12-10 03:00')))->toBeTrue() // all day
        ->and(Schedule::matches($p, schedAt('2026-12-17 23:59')))->toBeTrue()
        ->and(Schedule::matches($p, schedAt('2026-12-24 12:00')))->toBeFalse() // after the last day
        ->and(Schedule::matches($p, schedAt('2026-12-03 12:00')))->toBeFalse() // before the first day
        ->and(Schedule::matches($p, schedAt('2026-12-11 12:00')))->toBeFalse(); // Friday
});
