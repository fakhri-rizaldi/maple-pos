<?php

use App\Models\Ingredient;
use App\Models\Supplier;
use App\Models\Unit;

it('converts 2 kg to 2000 g', function () {
    $kg = new Unit(['symbol' => 'kg', 'type' => 'weight', 'factor' => 1000]);

    expect($kg->toBase(2))->toBe(2000.0)
        ->and($kg->sameTypeAs(new Unit(['type' => 'weight'])))->toBeTrue()
        ->and($kg->sameTypeAs(new Unit(['type' => 'volume'])))->toBeFalse();
});

it('costs lettuce in recipes at average ÷ yield', function () {
    $lettuce = new Ingredient(['yield_pct' => 80]);
    $lettuce->avg_cost = 16;

    expect($lettuce->recipeCostPerBase())->toEqualWithDelta(20.0, 0.0001);
});

it('flags low stock below the minimum', function () {
    $i = new Ingredient(['min_stock' => 3]);
    $i->stock_qty = 2.5;

    expect($i->lowStock())->toBeTrue();
});

it('lead time follows the main supplier unless set on the ingredient', function () {
    $i = new Ingredient;
    $i->setRelation('supplier', new Supplier(['lead_time_days' => 2]));
    expect($i->effectiveLeadTime())->toBe(2);

    $i->lead_time_days = 1;
    expect($i->effectiveLeadTime())->toBe(1);
});
