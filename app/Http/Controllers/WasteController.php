<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\StockLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Spoiled or dropped ingredients: one "waste_spoiled" ledger movement at the current average cost. */
class WasteController extends Controller
{
    /** Props for the Log waste dialog (Stock History and Kitchen Display). */
    public static function dialogProps(): array
    {
        return [
            'ingredients' => Ingredient::where('is_active', true)->orderBy('name')->get(['id', 'name', 'base_unit_id']),
            'units' => Unit::where('is_active', true)->orderBy('factor')->get(['id', 'symbol', 'type', 'factor']),
            'reasons' => ParameterValue::options('waste_reason'),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'ingredient_id' => ['required', 'integer', 'exists:ingredients,id,is_active,1'],
            'qty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'unit_id' => ['required', 'integer', 'exists:units,id,is_active,1'],
            'reason' => ['required', 'string', ParameterValue::rule('waste_reason')],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $ingredient = Ingredient::with('baseUnit')->findOrFail($data['ingredient_id']);
        $unit = Unit::findOrFail($data['unit_id']);
        if (! $unit->sameTypeAs($ingredient->baseUnit)) {
            throw ValidationException::withMessages(['unit_id' => "Unit must be a {$ingredient->baseUnit->type} unit"]);
        }
        $qty = round($unit->toBase((float) $data['qty']), 3);
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Quantity is too small for the base unit.']);
        }

        DB::transaction(function () use ($data, $ingredient, $qty, $request) {
            // The row lock serialises double submits and the stock check: the second caller waits, then sees the key.
            $locked = Ingredient::lockForUpdate()->findOrFail($ingredient->id);
            if ($existing = StockMovement::firstWhere('idempotency_key', $data['idempotency_key'])) {
                $existing->ingredient_id === $locked->id || throw new ConflictHttpException('This idempotency key belongs to another waste entry');

                return;
            }
            if ($qty > $locked->stock_qty) {
                // Users without stock.history must not learn the count from the error.
                throw ValidationException::withMessages(['qty' => $request->user()->can('stock.history') ? "Only {$locked->stock_qty} {$ingredient->baseUnit->symbol} in stock." : 'More than the stock on hand.']);
            }
            $note = $data['reason'].(filled($data['note'] ?? null) ? " · {$data['note']}" : '');
            StockLedger::move($locked, -$qty, 'waste_spoiled', note: $note, idempotencyKey: $data['idempotency_key'], wasteReason: $data['reason']);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Waste logged']);

        return back();
    }
}
