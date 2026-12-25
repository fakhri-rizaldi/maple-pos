<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\ParameterValue;
use App\Models\PurchaseUnit;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Services\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;

class IngredientController extends Controller
{
    public function index(): Response
    {
        $usedIn = DB::table('recipe_lines')->groupBy('ingredient_id')->selectRaw('ingredient_id, count(distinct menu_item_id) as n')->pluck('n', 'ingredient_id');

        $referenced = Ingredient::whereExists(fn ($q) => $q->from('recipe_lines')->whereColumn('ingredient_id', 'ingredients.id'))
            ->orWhereExists(fn ($q) => $q->from('option_recipe_lines')->whereColumn('ingredient_id', 'ingredients.id'))
            ->orWhereExists(fn ($q) => $q->from('stock_movements')->whereColumn('ingredient_id', 'ingredients.id'))
            ->orWhereExists(fn ($q) => $q->from('goods_receipt_lines')->whereColumn('ingredient_id', 'ingredients.id'))
            ->orWhereExists(fn ($q) => $q->from('opname_lines')->whereColumn('ingredient_id', 'ingredients.id'))
            ->pluck('id');
        $liveUsers = Ingredient::liveRecipeUsersFor(Ingredient::pluck('id')->all());

        return Inertia::render('ingredients/index', [
            'ingredients' => Ingredient::with(['baseUnit', 'purchaseUnits', 'supplier', 'sharedMenuItems:id'])->orderBy('id')->get()->map(fn (Ingredient $i) => [
                'id' => $i->id,
                'archived' => $i->archived_at !== null,
                // Tells the confirm dialog what Delete will do; destroy() decides the same way.
                'referenced' => $referenced->contains($i->id),
                // Live menu items using it in a recipe: Delete is refused until they drop it.
                'used_in' => ($liveUsers[$i->id] ?? collect())->take(3)->values(),
                'menu_items_count' => (int) ($usedIn[$i->id] ?? 0),
                'name' => $i->name,
                'category' => $i->category,
                'base_unit_id' => $i->base_unit_id,
                'unit' => $i->baseUnit->symbol,
                'stock_qty' => $i->stock_qty,
                'min_stock' => $i->min_stock,
                'avg_cost' => $i->avg_cost,
                'recipe_cost' => round($i->recipeCostPerBase(), 4),
                'yield_pct' => $i->yield_pct,
                'low_stock' => $i->lowStock(),
                'supplier_id' => $i->supplier_id,
                'lead_time_days' => $i->lead_time_days,
                'effective_lead_time' => $i->effectiveLeadTime(),
                'buy_every_days' => $i->buy_every_days,
                'is_active' => $i->is_active,
                'shared_batch_qty' => $i->shared_batch_qty,
                'shared_menu_item_ids' => $i->sharedMenuItems->pluck('id'),
                'purchase_units' => $i->purchaseUnits->map(fn (PurchaseUnit $p) => $p->only('id', 'name', 'contains_qty', 'last_price')),
            ]),
            'category_options' => ParameterValue::options('ingredient_category'),
            'units' => Unit::where('is_active', true)->orderBy('id')->get(['id', 'name', 'symbol', 'type', 'factor', 'is_base']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name', 'lead_time_days']),
            // Shared-by-cycle settings are Owner-only (costs.manage).
            'menu_items' => auth()->user()->can('costs.manage') ? MenuItem::whereNull('archived_at')->orderBy('name')->get(['id', 'name']) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $ingredient = DB::transaction(fn () => $this->save(new Ingredient, $data));
        Audit::log('ingredient.created', $ingredient);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Ingredient added']);

        return back();
    }

    public function update(Request $request, Ingredient $ingredient): RedirectResponse
    {
        self::assertNotArchived($ingredient);
        $data = $this->validated($request, $ingredient);
        DB::transaction(fn () => $this->save($ingredient, $data));
        Audit::log('ingredient.updated', $ingredient);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Ingredient saved']);

        return back();
    }

    private static function assertNotArchived(Ingredient $ingredient): void
    {
        $ingredient->archived_at && throw ValidationException::withMessages(['archived' => 'Restore it first.']);
    }

    /** Never used: delete it. Otherwise archive (hidden everywhere, history intact). Refused while a live menu item's recipe uses it. */
    public function destroy(Ingredient $ingredient): RedirectResponse
    {
        // The row lock makes a concurrent reference (its FK check shares the row) wait, so the check and the delete agree.
        $deleted = false;
        try {
            DB::transaction(function () use ($ingredient, &$deleted) {
                $locked = Ingredient::lockForUpdate()->findOrFail($ingredient->id);
                $users = $locked->liveRecipeUsers();
                $users->isNotEmpty() && throw ValidationException::withMessages(['ingredient' => 'Used in recipes: '.$users->take(3)->implode(', ').'. Remove it from those recipes first.']);
                $locked->isReferenced() || ($deleted = $locked->delete());
            });
        } catch (QueryException $e) {
            // A reference slipped in anyway; archive instead of failing. PostgreSQL 18 reports RESTRICT as 23001, older as 23503.
            in_array($e->getCode(), ['23503', '23001'], true) || throw $e;
        }

        if ($deleted) {
            Audit::log('ingredient.deleted', $ingredient);
            $message = 'Ingredient deleted';
        } else {
            // is_active=false is what hides it from every picker.
            $ingredient->forceFill(['archived_at' => now(), 'is_active' => false])->save();
            Audit::log('ingredient.archived', $ingredient);
            $message = 'Ingredient archived';
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /** From the goods receipt line: one more way to buy this ingredient, counted in its base unit. */
    public function addPurchaseUnit(Request $request, Ingredient $ingredient): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'contains_qty' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ], ['contains_qty.gt' => 'Enter how much it holds, above 0.']);
        $ingredient->purchaseUnits()->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->exists()
            && throw ValidationException::withMessages(['name' => "This ingredient already has a unit called {$data['name']}."]);
        $ingredient->purchaseUnits()->create($data);
        Audit::log('purchase_unit.created', $ingredient, ['name' => $data['name']]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Purchase unit added']);

        return back();
    }

    public function restore(Ingredient $ingredient): RedirectResponse
    {
        $ingredient->forceFill(['archived_at' => null, 'is_active' => true])->save();
        Audit::log('ingredient.restored', $ingredient);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Ingredient restored']);

        return back();
    }

    private function validated(Request $request, ?Ingredient $ingredient = null): array
    {
        $activeSupplier = Rule::exists('suppliers', 'id')->where('is_active', true);

        $validator = validator($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100', ParameterValue::rule('ingredient_category', $ingredient?->category)],
            'base_unit_id' => ['required', Rule::exists('units', 'id')->where('is_base', true)],
            'yield_pct' => ['required', 'integer', 'min:1', 'max:100'],
            'min_stock' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'supplier_id' => ['nullable', $activeSupplier],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'buy_every_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:90'],
            'is_active' => ['required', 'boolean'],
            ...(($request->user()->can('costs.manage')) ? [
                'shared_batch_qty' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
                'shared_menu_item_ids' => ['nullable', 'array'],
                'shared_menu_item_ids.*' => ['integer', Rule::exists('menu_items', 'id')->whereNull('archived_at')],
            ] : []),
            'purchase_units' => ['present', 'array'],
            'purchase_units.*.id' => ['nullable', 'integer'],
            'purchase_units.*.name' => ['required', 'string', 'max:100'],
            'purchase_units.*.contains_qty' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'purchase_units.*.unit_id' => ['required', Rule::exists('units', 'id')],
        ], [
            'purchase_units.*.name' => 'Purchase unit :position needs a name.',
            'purchase_units.*.contains_qty' => 'Purchase unit :position: enter how much it holds, above 0.',
            'purchase_units.*.unit_id' => 'Purchase unit :position: pick a unit.',
        ]);

        // A purchase unit is counted in units of the base unit's type (weight never turns into volume).
        $validator->after(function (Validator $v) use ($ingredient) {
            // A shared ingredient is costed by cycle; a recipe that still uses it would charge it twice.
            if ($ingredient && ($v->getData()['shared_batch_qty'] ?? null) && ($users = $ingredient->liveRecipeUsers())->isNotEmpty()) {
                $v->errors()->add('shared_batch_qty', 'Used in recipes: '.$users->take(3)->implode(', ').'. Remove it from those recipes first.');
            }
            // Stock, average cost and min stock are stored in base units; changing the unit would misstate them.
            if ($ingredient && (int) ($v->getData()['base_unit_id'] ?? 0) !== $ingredient->base_unit_id) {
                if ($ingredient->stock_qty != 0) {
                    $v->errors()->add('base_unit_id', 'The base unit cannot change while the ingredient has stock.');
                } elseif (StockMovement::where('ingredient_id', $ingredient->id)->exists()) {
                    $v->errors()->add('base_unit_id', 'The base unit cannot change once the ingredient has stock movements.');
                }
            }
            // Receipt lines point at purchase units (restricting FK), so a used one can't be dropped from the list.
            if ($ingredient) {
                $kept = collect($v->getData()['purchase_units'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id);
                $used = $ingredient->purchaseUnits()->whereNotIn('id', $kept)
                    ->whereExists(fn ($q) => $q->from('goods_receipt_lines')->whereColumn('purchase_unit_id', 'purchase_units.id'))->pluck('name');
                foreach ($used as $name) {
                    $v->errors()->add('purchase_units', "Purchase unit '$name' is used by goods receipts.");
                }
            }
            $base = Unit::find($v->getData()['base_unit_id'] ?? null);
            if (! $base) {
                return;
            }
            $units = Unit::whereIn('id', collect($v->getData()['purchase_units'] ?? [])->pluck('unit_id')->filter()->all())->get()->keyBy('id');
            foreach ($v->getData()['purchase_units'] ?? [] as $n => $line) {
                $unit = $units[$line['unit_id'] ?? null] ?? null;
                if ($unit && ! $unit->sameTypeAs($base)) {
                    $v->errors()->add("purchase_units.$n.unit_id", "Unit must be a {$base->type} unit");
                }
            }
        });

        return $validator->validate();
    }

    private function save(Ingredient $ingredient, array $data): Ingredient
    {
        $ingredient->fill($data)->save();
        // Absent = no costs.manage: leave the shared setting as it is. Unshared ingredients keep no links.
        if (array_key_exists('shared_menu_item_ids', $data)) {
            $ingredient->sharedMenuItems()->sync($ingredient->shared_batch_qty ? $data['shared_menu_item_ids'] ?? [] : []);
        } elseif (array_key_exists('shared_batch_qty', $data) && ! $ingredient->shared_batch_qty) {
            $ingredient->sharedMenuItems()->sync([]);
        }

        $units = Unit::whereIn('id', collect($data['purchase_units'])->pluck('unit_id'))->get()->keyBy('id');
        $kept = [];
        foreach ($data['purchase_units'] as $line) {
            $attrs = ['name' => $line['name'], 'contains_qty' => $units[$line['unit_id']]->toBase((float) $line['contains_qty'])];
            // Only ids that belong to this ingredient are reused, so another ingredient's row can't be hijacked.
            $unit = $ingredient->purchaseUnits()->find($line['id'] ?? null);
            $kept[] = $unit ? tap($unit)->update($attrs)->id : $ingredient->purchaseUnits()->create($attrs)->id;
        }
        $ingredient->purchaseUnits()->whereNotIn('id', $kept)->delete();
        $ingredient->ensureBasePurchaseUnit();

        return $ingredient;
    }
}
