<?php

use App\Services\BillMath;

it('follows the design example', function () {
    $lines = [
        ['amount' => 70000, 'discount' => BillMath::lineDiscount(70000, 'percent', 10)],
        ['amount' => 50000, 'discount' => 0],
        ['amount' => 28000, 'discount' => 0],
    ];

    expect($lines[0]['discount'])->toBe(7000)
        ->and(BillMath::quote($lines, 'percent', 10, 10, 0, 100))
        ->toBe(['subtotal' => 141000, 'bill_discount' => 14100, 'service' => 0, 'tax' => 12690, 'rounding' => 10, 'total' => 139600]);
});

it('never goes below zero', function () {
    $lines = [['amount' => 70000, 'discount' => BillMath::lineDiscount(70000, 'percent', 100)], ['amount' => 5000, 'discount' => BillMath::lineDiscount(5000, 'amount', 5000)]];

    expect(BillMath::quote($lines, 'percent', 100, 10, 5, 100))
        ->toBe(['subtotal' => 0, 'bill_discount' => 0, 'service' => 0, 'tax' => 0, 'rounding' => 0, 'total' => 0]);
});

it('rejects percent above 100 and amount above the line', function () {
    expect(fn () => BillMath::lineDiscount(10000, 'percent', 101))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BillMath::lineDiscount(10000, 'amount', 10001))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BillMath::lineDiscount(10000, 'amount', -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BillMath::lineDiscount(10000, 'bogus', 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BillMath::quote([['amount' => 1000, 'discount' => 0]], 'amount', 1001, 10, 0, 100))->toThrow(InvalidArgumentException::class)
        ->and(BillMath::lineDiscount(10000, null, 0))->toBe(0)
        ->and(BillMath::lineDiscount(9999, 'percent', 33))->toBe(3299); // floor
});

it('rounds half up to the nearest 100', function () {
    $total = fn (int $amount) => BillMath::quote([['amount' => $amount, 'discount' => 0]], null, 0, 0, 0, 100);

    expect($total(12345))->toMatchArray(['total' => 12300, 'rounding' => -45])
        ->and($total(12350))->toMatchArray(['total' => 12400, 'rounding' => 50])
        ->and(BillMath::quote([['amount' => 12345, 'discount' => 0]], null, 0, 0, 0, 1)['total'])->toBe(12345);
});
