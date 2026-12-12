<?php

use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\StockLedger;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(UnitSeeder::class);
    $this->ingredient = Ingredient::create(['name' => 'Ground beef', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
});

it('moves stock only through the ledger with a running balance', function () {
    $i = $this->ingredient;
    $i->forceFill(['avg_cost' => 130])->save();

    DB::transaction(fn () => StockLedger::move($i, 3000, 'adjustment', note: 'Opening stock'));
    $sale = DB::transaction(fn () => StockLedger::move($i, -150, 'sale'));

    expect(StockMovement::orderBy('id')->pluck('balance_after')->map(fn ($v) => (float) $v)->all())->toBe([3000.0, 2850.0])
        ->and($i->fresh()->stock_qty)->toBe(2850.0)
        ->and($i->stock_qty)->toBe(2850.0)
        ->and((float) $sale->unit_cost)->toBe(130.0)
        ->and((float) $sale->qty_change)->toBe(-150.0);
});

it('rounds quantities to 3 decimals so float residue never reaches the database', function () {
    $i = $this->ingredient;
    DB::transaction(fn () => StockLedger::move($i, 0.1, 'adjustment'));
    $m = DB::transaction(fn () => StockLedger::move($i, 0.2, 'adjustment'));

    expect(DB::table('ingredients')->where('id', $i->id)->value('stock_qty'))->toBe('0.300')
        ->and(DB::table('stock_movements')->where('id', $m->id)->value('balance_after'))->toBe('0.300');
});

it('computes the weighted average, or the purchase price when stock is not positive', function () {
    expect(StockLedger::averageAfter(2050, 130, 435000, 3000))->toBe(138.9109)
        ->and(StockLedger::averageAfter(-20, 0, 16000, 1000))->toBe(16.0)
        ->and(StockLedger::averageAfter(0, 99, 16000, 1000))->toBe(16.0);
});

it('refuses an average cost for a receipt line that adds no quantity', function () {
    StockLedger::averageAfter(-20, 0, 16000, 0);
})->throws(InvalidArgumentException::class);
