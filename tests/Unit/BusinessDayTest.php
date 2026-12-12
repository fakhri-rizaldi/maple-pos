<?php

use App\Services\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('counts 03:59 as the previous business day', function () {
    $at = CarbonImmutable::parse('2026-12-13 03:59', 'Asia/Jakarta');

    expect(BusinessDay::date($at)->toDateString())->toBe('2026-12-12');
});

it('starts a new day at 04:00', function () {
    $at = CarbonImmutable::parse('2026-12-13 04:00', 'Asia/Jakarta');

    expect(BusinessDay::date($at)->toDateString())->toBe('2026-12-13');
});

it('reads the UTC instant in Jakarta time', function () {
    expect(BusinessDay::date(CarbonImmutable::parse('2026-12-12 20:59', 'UTC'))->toDateString())->toBe('2026-12-12'); // 03:59 WIB
});
