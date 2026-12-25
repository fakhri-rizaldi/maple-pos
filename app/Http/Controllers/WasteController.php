<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\StockLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Spoiled or dropped ingredients: one "waste_spoiled" ledger movement at the current average cost. */
class WasteController extends Controller
{
    /** Props for the Log waste dialog (Stock History and Kitchen Display). */
    public static function dialogProps(): array
    {
        return [
            'ingredients' => Ingredient::where('is_active', true)->orderBy('name')->get(['id', 'name', 'base_unit_id', 'shared_batch_qty'])->map(fn (Ingredient $i) => ['id' => $i->id, 'name' => $i->name, 'base_unit_id' => $i->base_unit_id, 'shared' => $i->shared_batch_qty !== null])->all(),
            'units' => Unit::where('is_active', true)->orderBy('factor')->get(['id', 'symbol', 'type', 'factor']),
            'reasons' => ParameterValue::options('waste_reason'),
            // Per-portion base quantities, from recipe lines only: a cycle-cost link alone is not stock the dish uses.
            'dishes' => MenuItem::whereNull('archived_at')->orderBy('name')->with('recipeLines.ingredient')->get()->map(fn (MenuItem $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'lines' => $m->recipeLines->filter(fn ($l) => $l->ingredient->is_active)->values()
                    ->map(fn ($l) => ['ingredient_id' => $l->ingredient_id, 'base_qty' => (float) $l->base_qty])->all(),
            ])->all(),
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

    /** A whole wasted dish: one movement per ingredient row, all or none. Rows are base-unit quantities the user may have edited. */
    public function storeDish(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'menu_item_id' => ['required', 'integer', 'exists:menu_items,id,archived_at,NULL'],
            'portions' => ['required', 'integer', 'between:1,99'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.ingredient_id' => ['required', 'integer', 'distinct', 'exists:ingredients,id,is_active,1'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'reason' => ['required', 'string', ParameterValue::rule('waste_reason')],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'lines.*.ingredient_id' => 'Row :position: pick an active ingredient, once only.',
            'lines.*.qty' => 'Row :position: enter a quantity above 0.',
        ]);

        $menu = MenuItem::findOrFail($data['menu_item_id']);
        $lines = collect($data['lines'])->map(fn ($l, $i) => ['i' => $i, 'id' => (int) $l['ingredient_id'], 'qty' => round((float) $l['qty'], 3)])->sortBy('id')->values();
        foreach ($lines as $l) {
            $l['qty'] > 0 || throw ValidationException::withMessages(["lines.{$l['i']}.qty" => 'Quantity is too small for the base unit.']);
        }
        $note = "{$data['portions']} × {$menu->name} · {$data['reason']}".(filled($data['note'] ?? null) ? " · {$data['note']}" : '');
        $canSee = $request->user()->can('stock.history');

        DB::transaction(function () use ($data, $lines, $note, $canSee, $menu) {
            /** @var Collection<int, Ingredient> $locked */
            $locked = Ingredient::whereIn('id', $lines->pluck('id'))->orderBy('id')->lockForUpdate()->with('baseUnit')->get()->keyBy('id');
            // The first row (lowest ingredient id) carries the request key itself; the others a key derived from it.
            $key = fn (int $n, int $ingredientId) => $n === 0 ? $data['idempotency_key'] : Uuid::uuid5($data['idempotency_key'], (string) $ingredientId)->toString();
            if ($existing = StockMovement::firstWhere('idempotency_key', $data['idempotency_key'])) {
                ($existing->ingredient_id === $lines[0]['id'] && str_starts_with((string) $existing->note, "{$data['portions']} × {$menu->name} · ")) || throw new ConflictHttpException('This idempotency key belongs to another waste entry');

                return;
            }
            $recipe = $menu->recipeLines()->pluck('ingredient_id');
            foreach ($lines as $l) {
                $ing = $locked[$l['id']];
                $ing->shared_batch_qty === null || $recipe->contains($ing->id) || throw ValidationException::withMessages(["lines.{$l['i']}.ingredient_id" => 'Shared ingredients cannot be wasted as part of a dish.']);
                if ($l['qty'] > $ing->stock_qty) {
                    // Without stock.history, no row and no amount: repeated tries must not narrow down the stock (the route is throttled too).
                    throw ValidationException::withMessages($canSee ? ["lines.{$l['i']}.qty" => "Only {$ing->stock_qty} {$ing->baseUnit->symbol} in stock."] : ['lines' => 'More than the stock on hand for this dish.']);
                }
            }
            foreach ($lines as $n => $l) {
                StockLedger::move($locked[$l['id']], -$l['qty'], 'waste_spoiled', note: $note, idempotencyKey: $key($n, $l['id']), wasteReason: $data['reason']);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Waste logged']);

        return back();
    }
}
