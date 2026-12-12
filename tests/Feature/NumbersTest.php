<?php

use App\Services\Numbers;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('numbers pickups T-001, T-002 within a business day and restarts at 04:00', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:00', 'Asia/Jakarta'));
    expect(Numbers::pickup())->toBe('T-001')->and(Numbers::pickup())->toBe('T-002');

    Carbon::setTestNow(Carbon::parse('2026-12-13 03:59', 'Asia/Jakarta'));
    expect(Numbers::pickup())->toBe('T-003');

    Carbon::setTestNow(Carbon::parse('2026-12-13 04:00', 'Asia/Jakarta'));
    expect(Numbers::pickup())->toBe('T-001');
});

it('never repeats an order number', function () {
    $numbers = collect(range(1, 50))->map(fn () => Numbers::order());

    expect($numbers->unique())->toHaveCount(50)
        ->and($numbers->first())->toBe('#MK10001')
        ->and($numbers->last())->toBe('#MK10050');
});

it('keeps order numbers going across business days', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:00', 'Asia/Jakarta'));
    Numbers::order();
    Carbon::setTestNow(Carbon::parse('2026-12-14 10:00', 'Asia/Jakarta'));

    expect(Numbers::order())->toBe('#MK10002');
});
