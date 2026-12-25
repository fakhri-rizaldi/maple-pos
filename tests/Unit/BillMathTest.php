<?php

use App\Services\BillMath;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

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

// R5: takeaway lines carry no service unless service_on_takeaway is on. Tax 10%, service 5%, rounding 100.
// [lines, bill discount type, value, expected with the setting off, expected with it on (= every line charged, as before R5)]
$dineIn = ['subtotal' => 80000, 'bill_discount' => 8000, 'service' => 3600, 'tax' => 7560, 'rounding' => 40, 'total' => 83200];
$takeaway = [
    'all dine-in (same as before)' => [[['amount' => 50000, 'discount' => 0], ['amount' => 30000, 'discount' => 0, 'takeaway' => false]], 'percent', 10, $dineIn, $dineIn],
    'dine 50.000 + takeaway 30.000' => [[['amount' => 50000, 'discount' => 0], ['amount' => 30000, 'discount' => 0, 'takeaway' => true]], null, 0,
        ['subtotal' => 80000, 'bill_discount' => 0, 'service' => 2500, 'tax' => 8250, 'rounding' => 50, 'total' => 90800],
        ['subtotal' => 80000, 'bill_discount' => 0, 'service' => 4000, 'tax' => 8400, 'rounding' => 0, 'total' => 92400]],
    'same with 10% bill discount' => [[['amount' => 50000, 'discount' => 0], ['amount' => 30000, 'discount' => 0, 'takeaway' => true]], 'percent', 10,
        ['subtotal' => 80000, 'bill_discount' => 8000, 'service' => 2250, 'tax' => 7425, 'rounding' => 25, 'total' => 81700], $dineIn],
    'only takeaway' => [[['amount' => 30000, 'discount' => 0, 'takeaway' => true]], null, 0,
        ['subtotal' => 30000, 'bill_discount' => 0, 'service' => 0, 'tax' => 3000, 'rounding' => 0, 'total' => 33000],
        ['subtotal' => 30000, 'bill_discount' => 0, 'service' => 1500, 'tax' => 3150, 'rounding' => 50, 'total' => 34700]],
];

it('charges service on dine-in lines only, unless the setting charges takeaway too', function (array $lines, ?string $type, int $value, array $off, array $on) {
    expect(BillMath::quote($lines, $type, $value, 10, 5, 100))->toBe($off)
        ->and(BillMath::quote($lines, $type, $value, 10, 5, 100, true))->toBe($on);
})->with($takeaway);

it('gives the same numbers in the client quote (money.ts)', function (bool $serviceOnTakeaway) use ($takeaway) {
    (new ExecutableFinder)->find('node') ?? test()->markTestSkipped('node is not on PATH: the client parity check needs it to run money.ts');
    $cases = array_values(array_map(fn ($c) => ['lines' => $c[0], 'bill' => $c[1] ? ['type' => $c[1], 'value' => $c[2]] : null], $takeaway));
    // Node strips the TS types itself; money.ts has no imports. A file URL, because Windows paths are not valid ESM specifiers.
    $js = 'const {pathToFileURL} = await import("node:url"); const {quote} = await import(pathToFileURL(process.argv[1]).href); const [cases, st] = JSON.parse(process.argv[2]);'
        .' console.log(JSON.stringify(cases.map((c) => quote(c.lines, c.bill, {tax: 10, service: 5, rounding: 100, service_takeaway: st}))))';
    $p = new Process(['node', '--input-type=module', '-e', $js, dirname(__DIR__, 2).'/resources/js/lib/money.ts', json_encode([$cases, $serviceOnTakeaway])]);
    $p->mustRun();

    $client = array_map(fn ($q) => ['subtotal' => $q['subtotal'], 'bill_discount' => $q['billDiscount'], 'service' => $q['service'], 'tax' => $q['tax'], 'rounding' => $q['rounding'], 'total' => $q['total']],
        json_decode($p->getOutput(), true));
    expect($client)->toBe(array_values(array_column($takeaway, $serviceOnTakeaway ? 4 : 3)));
})->with([false, true]);

// R16: menu prices before tax or including it; service taxed or not. One fixture for the PHP and the client quote.
$modes = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/bill-math-tax-modes.json'), true);

it('prices each tax and service mode', function (array $c) {
    expect(BillMath::quote($c['lines'], $c['bill']['type'] ?? null, $c['bill']['value'] ?? 0, $c['tax'], $c['service'], $c['rounding'], false, $c['tax_included'], $c['service_taxed']))
        ->toBe($c['expected']);
})->with(fn () => array_combine(array_column($modes, 'name'), array_map(fn ($c) => [$c], $modes)));

it('keeps today\'s numbers when the two modes are left at their defaults', function () {
    $lines = [['amount' => 50000, 'discount' => 0], ['amount' => 30000, 'discount' => 0, 'takeaway' => true]];

    expect(BillMath::quote($lines, 'percent', 10, 10, 5, 100, false, false, true))->toBe(BillMath::quote($lines, 'percent', 10, 10, 5, 100));
});

it('gives the same numbers for each tax and service mode in the client quote (money.ts)', function () use ($modes) {
    (new ExecutableFinder)->find('node') ?? test()->markTestSkipped('node is not on PATH: the client parity check needs it to run money.ts');
    $js = 'const {pathToFileURL} = await import("node:url"); const {quote} = await import(pathToFileURL(process.argv[1]).href); const cases = JSON.parse(process.argv[2]);'
        .' console.log(JSON.stringify(cases.map((c) => quote(c.lines, c.bill, {tax: c.tax, service: c.service, rounding: c.rounding, tax_included: c.tax_included, service_taxed: c.service_taxed}))))';
    $p = new Process(['node', '--input-type=module', '-e', $js, dirname(__DIR__, 2).'/resources/js/lib/money.ts', json_encode($modes)]);
    $p->mustRun();

    $client = array_map(fn ($q) => ['subtotal' => $q['subtotal'], 'bill_discount' => $q['billDiscount'], 'service' => $q['service'], 'tax' => $q['tax'], 'rounding' => $q['rounding'], 'total' => $q['total']],
        json_decode($p->getOutput(), true));
    expect($client)->toBe(array_column($modes, 'expected'));
});

// A menu price as revenue: with tax included the PPN inside it is not the outlet's money. One fixture for PHP and money.ts.
$beforeTax = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/before-tax.json'), true);

it('takes the PPN out of a price only when prices include it', function (array $c) {
    expect(BillMath::beforeTax($c['price'], $c['rate'], $c['included']))->toBe($c['expected'])
        // The same split as a bill: price − PPN inside it.
        ->and($c['included'] ? $c['price'] - BillMath::quote([['amount' => $c['price'], 'discount' => 0]], null, 0, $c['rate'], 0, 1, false, true)['tax'] : $c['price'])->toBe($c['expected']);
})->with(fn () => array_combine(array_column($beforeTax, 'name'), array_map(fn ($c) => [$c], $beforeTax)));

it('gives the same price before tax in the client (money.ts)', function () use ($beforeTax) {
    (new ExecutableFinder)->find('node') ?? test()->markTestSkipped('node is not on PATH: the client parity check needs it to run money.ts');
    $js = 'const {pathToFileURL} = await import("node:url"); const {beforeTax} = await import(pathToFileURL(process.argv[1]).href); const cases = JSON.parse(process.argv[2]);'
        .' console.log(JSON.stringify(cases.map((c) => beforeTax(c.price, c.rate, c.included))))';
    $p = new Process(['node', '--input-type=module', '-e', $js, dirname(__DIR__, 2).'/resources/js/lib/money.ts', json_encode($beforeTax)]);
    $p->mustRun();

    expect(json_decode($p->getOutput(), true))->toBe(array_column($beforeTax, 'expected'));
});
