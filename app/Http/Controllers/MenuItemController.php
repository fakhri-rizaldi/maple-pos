<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\ItemRating;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OptionChoice;
use App\Models\OptionGroup;
use App\Models\OptionRecipeLine;
use App\Models\RecipeLine;
use App\Models\Unit;
use App\Services\Audit;
use App\Services\Bundles;
use App\Services\CostBreakdown;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class MenuItemController extends Controller
{
    /** Items and Bundles tabs: each is null for a user without its permission, who then never sees that tab. */
    public function index(Request $request): Response
    {
        [$canItems, $canBundles] = [$request->user()->can('master.menu'), $request->user()->can('master.bundles')];
        abort_unless($canItems || $canBundles, 403);
        $items = MenuItem::with(['category', 'recipeLines.ingredient', 'sharedIngredients', 'optionGroups.choices.recipeLines.ingredient'])->orderBy('sort')->orderBy('name')->get();
        // Option adjustments are stored in base units; the form edits them in each ingredient's base unit.
        $baseUnit = Ingredient::pluck('base_unit_id', 'id');
        $referenced = DB::table('order_lines')->distinct()->pluck('menu_item_id');
        // Ratings and comments are for people who manage the menu; plain text, newest first, at most 50 comments per item.
        $ratings = $canItems ? ItemRating::selectRaw('menu_item_id, avg(stars) as avg, count(*) as n')->groupBy('menu_item_id')->get()->keyBy('menu_item_id') : collect();
        $comments = $canItems ? ItemRating::whereNotNull('comment')->latest('created_at')->latest('id')->get(['menu_item_id', 'stars', 'comment', 'created_at'])->groupBy('menu_item_id') : collect();

        // Owner only: other roles never get the prop. The two overhead inputs are the same for every item, so they are read once.
        // shortcut: the per-item part (shared ingredient cycles via perPortion) still costs a few queries per item; fine for a menu of tens, batch when it grows.
        $monthly = $sold = null;
        $canCosts = $canItems && $request->user()->can('costs.manage');
        $seesCost = $canBundles || $request->user()->can('costs.manage'); // catalog cost feeds the bundle margin
        $canCosts && [$monthly, $sold] = [CostBreakdown::monthly(), CostBreakdown::sold()];
        $breakdowns = $canCosts ? $items->mapWithKeys(fn (MenuItem $m) => [$m->id => CostBreakdown::forItem($m, $monthly, $sold)]) : null;
        $perShared = [];
        // The bundle form's overhead: operating costs per portion, as each item's breakdown counts it. Owner (costs.manage) only.
        $canOverhead = $request->user()->can('costs.manage');
        $canOverhead && $monthly === null && [$monthly, $sold] = [CostBreakdown::monthly(), CostBreakdown::sold()];

        return Inertia::render('menu/index', [
            // The server clock decides what "Today" means in the Updated column, not the device's.
            'now' => now()->toIso8601String(),
            'bundles' => $canBundles ? Bundles::listing() : null,
            'discounts' => $canItems ? MenuDiscountController::listing() : null,
            // What a bundle can be made of, with the figures behind its normal price and margin. Archived items stay so an old bundle still adds up.
            'catalog' => $canBundles || $canItems ? $items->map(fn (MenuItem $m) => $m->only('id', 'name', 'price', 'menu_category_id') + ['archived' => $m->archived_at !== null, 'cost' => ($known = $seesCost && $m->recipeLines->isNotEmpty()) ? CostBreakdown::hpp($m, $perShared) : null, 'option_cost' => $known ? self::requiredOptionCost($m) : null]) : [],
            'overhead_per_portion' => $canOverhead && $sold > 0 ? intdiv($monthly, $sold) : null,
            'items' => ! $canItems ? null : $items->map(function (MenuItem $m) use ($baseUnit, $referenced, $ratings, $comments) {
                $cost = $m->portionCost();

                return [
                    'id' => $m->id,
                    'archived' => $m->archived_at !== null,
                    // Tells the confirm dialog what Delete will do; destroy() decides the same way.
                    'referenced' => $referenced->contains($m->id),
                    'menu_category_id' => $m->menu_category_id,
                    'category' => $m->category->name,
                    'name' => $m->name,
                    'description' => $m->description,
                    'price' => $m->price,
                    'photo_url' => $m->photo_path ? Storage::disk('public')->url($m->photo_path) : null,
                    'is_available' => $m->is_available,
                    'show_in_qr' => $m->show_in_qr,
                    'allow_notes' => $m->allow_notes,
                    'updated_at' => $m->updated_at->toIso8601String(),
                    'rating' => isset($ratings[$m->id]) ? ['avg' => round((float) $ratings[$m->id]->avg, 1), 'count' => (int) $ratings[$m->id]->n] : null,
                    'comments' => ($comments[$m->id] ?? collect())->take(50)->map(fn ($r) => ['stars' => $r->stars, 'comment' => $r->comment, 'date' => $r->created_at->setTimezone('Asia/Jakarta')->toDateString()])->values(),
                    'cost' => $cost,
                    'margin' => $m->recipeLines->isNotEmpty() && $m->price > 0 ? (int) round(($m->price - $cost) / $m->price * 100) : null,
                    'recipe' => $m->recipeLines->map(fn (RecipeLine $l) => $l->only('ingredient_id', 'qty', 'unit_id'))->values(),
                    'option_groups' => $m->optionGroups->map(fn (OptionGroup $g) => $g->only('id', 'name', 'min_select', 'max_select') + [
                        'choices' => $g->choices->map(fn (OptionChoice $c) => $c->only('id', 'name', 'price_delta', 'is_active') + [
                            'recipe' => $c->recipeLines->map(fn (OptionRecipeLine $l) => [
                                'ingredient_id' => $l->ingredient_id, 'qty' => $l->base_qty, 'unit_id' => $baseUnit[$l->ingredient_id],
                            ])->values(),
                        ])->values(),
                    ])->values(),
                ];
            }),
            'breakdowns' => $breakdowns,
            'categories' => MenuCategory::where('is_active', true)->orderBy('sort')->get(['id', 'name']),
            'ingredients' => ! $canItems ? [] : Ingredient::with('baseUnit')->where('is_active', true)->whereNull('shared_batch_qty')->orderBy('name')->get()->map(fn (Ingredient $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'base_unit_id' => $i->base_unit_id,
                'unit' => $i->baseUnit->symbol,
                'stock_qty' => $i->stock_qty,
                'low_stock' => $i->lowStock(),
                'recipe_cost' => round($i->recipeCostPerBase(), 4),
            ]),
            'units' => ! $canItems ? [] : Unit::where('is_active', true)->orderBy('id')->get(['id', 'symbol', 'type', 'factor']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $item = $this->persist(new MenuItem, $data, $request);
        Audit::log('menu.item_saved', $item, ['name' => $item->name, 'price' => $item->price, 'created' => true]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Menu item added']);

        return back();
    }

    public function update(Request $request, MenuItem $menuItem): RedirectResponse
    {
        $menuItem->archived_at && throw ValidationException::withMessages(['archived' => 'Restore it first.']);
        $data = $this->validated($request);
        $old = $menuItem->price;
        $this->persist($menuItem, $data, $request);
        Audit::log('menu.item_saved', $menuItem, ['name' => $menuItem->name, 'price' => $menuItem->price, 'old_price' => $old]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Menu item saved']);

        return back();
    }

    /** Never ordered: delete it (and its photo). Otherwise archive, so history and reports keep it. */
    public function destroy(MenuItem $menuItem): RedirectResponse
    {
        // The row lock makes a concurrent order (its FK check shares the row) wait, so the check and the delete agree.
        $deleted = false;
        try {
            DB::transaction(function () use ($menuItem, &$deleted) {
                $locked = MenuItem::lockForUpdate()->findOrFail($menuItem->id);
                $locked->isReferenced() || ($deleted = $locked->delete());
            });
        } catch (QueryException $e) {
            // An order slipped in anyway; archive instead of failing. PostgreSQL 18 reports RESTRICT as 23001, older as 23503.
            in_array($e->getCode(), ['23503', '23001'], true) || throw $e;
        }

        if ($deleted) {
            $menuItem->photo_path && Storage::disk('public')->delete($menuItem->photo_path);
            Audit::log('menu.item_deleted', $menuItem, ['name' => $menuItem->name]);
            $message = 'Menu item deleted';
        } else {
            $menuItem->update(['archived_at' => now()]);
            Audit::log('menu.item_archived', $menuItem, ['name' => $menuItem->name]);
            $message = 'Menu item archived';
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    public function restore(MenuItem $menuItem): RedirectResponse
    {
        $archived = Ingredient::whereNotNull('archived_at')->where(fn ($q) => $q
            ->whereIn('id', RecipeLine::where('menu_item_id', $menuItem->id)->select('ingredient_id'))
            ->orWhereIn('id', OptionRecipeLine::whereHas('choice.group', fn ($g) => $g->where('menu_item_id', $menuItem->id))->select('ingredient_id')))
            ->orderBy('name')->pluck('name');
        $archived->isNotEmpty() && throw ValidationException::withMessages(['archived' => 'Restore these ingredients first: '.$archived->take(3)->implode(', ').'.']);

        // Made shared while this item was archived: its recipe would charge the ingredient twice.
        Ingredient::whereNotNull('shared_batch_qty')->where(fn ($q) => $q
            ->whereIn('id', RecipeLine::where('menu_item_id', $menuItem->id)->select('ingredient_id'))
            ->orWhereIn('id', OptionRecipeLine::whereHas('choice.group', fn ($g) => $g->where('menu_item_id', $menuItem->id))->select('ingredient_id')))->exists()
            && throw ValidationException::withMessages(['shared' => 'Shared ingredients are costed by cycle, not in recipes.']);

        $menuItem->update(['archived_at' => null]);
        Audit::log('menu.item_restored', $menuItem, ['name' => $menuItem->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Menu item restored']);

        return back();
    }

    private function validated(Request $request): array
    {
        $line = fn (string $qty) => [
            'ingredient_id' => ['required', Rule::exists('ingredients', 'id')->whereNull('archived_at')],
            'qty' => $qty,
            'unit_id' => ['required', Rule::exists('units', 'id')],
        ];
        $validator = validator($request->all(), [
            'menu_category_id' => ['required', Rule::exists('menu_categories', 'id')->where('is_active', true)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'is_available' => ['required', 'boolean'],
            'show_in_qr' => ['required', 'boolean'],
            'allow_notes' => ['required', 'boolean'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_photo' => ['sometimes', 'boolean'],
            // Absent key = leave untouched; null/[] = clear (the form sends '' for an empty list because multipart drops empty arrays).
            'recipe' => ['sometimes', 'nullable', 'array', 'max:50'],
            'recipe.*.ingredient_id' => ['required', Rule::exists('ingredients', 'id')->whereNull('archived_at'), 'distinct'],
            'recipe.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'recipe.*.unit_id' => $line('')['unit_id'],
            'option_groups' => ['sometimes', 'nullable', 'array', 'max:20'],
            'option_groups.*.id' => ['nullable', 'integer'],
            'option_groups.*.name' => ['required', 'string', 'max:100'],
            'option_groups.*.min_select' => ['required', 'integer', 'min:0', 'max:50'],
            'option_groups.*.max_select' => ['required', 'integer', 'min:1', 'max:50'],
            'option_groups.*.choices' => ['required', 'array', 'min:1', 'max:50'],
            'option_groups.*.choices.*.id' => ['nullable', 'integer'],
            'option_groups.*.choices.*.name' => ['required', 'string', 'max:100'],
            'option_groups.*.choices.*.price_delta' => ['required', 'integer', 'between:-100000000,100000000'],
            'option_groups.*.choices.*.is_active' => ['sometimes', 'boolean'],
            'option_groups.*.choices.*.recipe' => ['sometimes', 'nullable', 'array', 'max:50'],
            'option_groups.*.choices.*.recipe.*.ingredient_id' => $line('')['ingredient_id'],
            // A negative adjustment removes an ingredient ("No cheese"); zero would do nothing.
            'option_groups.*.choices.*.recipe.*.qty' => ['required', 'numeric', 'not_in:0', 'between:-99999999,99999999'],
            'option_groups.*.choices.*.recipe.*.unit_id' => $line('')['unit_id'],
        ], [
            'recipe.*.ingredient_id.distinct' => 'Recipe row :position: this ingredient is already in the recipe.',
            'recipe.*.ingredient_id' => 'Recipe row :position: pick an ingredient.',
            'recipe.*.qty' => 'Recipe row :position: enter a quantity above 0.',
            'recipe.*.unit_id' => 'Recipe row :position: pick a unit.',
            'option_groups.*.name' => 'Option :position needs a name, like "Temperature".',
            'option_groups.*.min_select' => 'Option :position: enter a Min of 0 or more.',
            'option_groups.*.max_select' => 'Option :position: enter a Max of 1 or more.',
            'option_groups.*.choices' => 'Option :position needs at least one choice.',
            'option_groups.*.choices.*.name' => 'Choice :second-position in option :first-position needs a name.',
            'option_groups.*.choices.*.price_delta' => 'Choice :second-position in option :first-position: enter a whole rupiah amount.',
            'option_groups.*.choices.*.recipe.*.ingredient_id' => 'Choice :second-position in option :first-position, row :third-position: pick an ingredient.',
            'option_groups.*.choices.*.recipe.*.qty' => 'Choice :second-position in option :first-position, row :third-position: enter a quantity other than 0.',
            'option_groups.*.choices.*.recipe.*.unit_id' => 'Choice :second-position in option :first-position, row :third-position: pick a unit.',
        ]);

        $validator->after(function (Validator $v) {
            $data = $v->getData();
            $this->checkUnits($v, $data['recipe'] ?? [], 'recipe');
            foreach ($data['option_groups'] ?? [] as $g => $group) {
                $count = count($group['choices'] ?? []);
                if (is_numeric($group['min_select'] ?? null) && is_numeric($group['max_select'] ?? null) && $group['min_select'] > $group['max_select']) {
                    $v->errors()->add("option_groups.$g.min_select", 'Option '.($g + 1).": Max can't be smaller than Min.");
                }
                if (is_numeric($group['max_select'] ?? null) && $group['max_select'] > $count) {
                    $v->errors()->add("option_groups.$g.max_select", 'Option '.($g + 1).": Max can't be more than the number of choices.");
                }
                foreach ($group['choices'] ?? [] as $c => $choice) {
                    $this->checkUnits($v, $choice['recipe'] ?? [], "option_groups.$g.choices.$c.recipe");
                }
            }
        });

        return $validator->validate();
    }

    /** Each line must not be a shared ingredient, its unit must measure the same thing as the ingredient's base unit, and must not round away to nothing. */
    private function checkUnits(Validator $v, array $lines, string $prefix): void
    {
        $units = Unit::whereIn('id', collect($lines)->pluck('unit_id')->filter()->all())->get()->keyBy('id');
        $ingredients = Ingredient::with('baseUnit')->whereIn('id', collect($lines)->pluck('ingredient_id')->filter()->all())->get()->keyBy('id');
        foreach ($lines as $n => $l) {
            if (($ingredients[$l['ingredient_id'] ?? null] ?? null)?->shared_batch_qty) {
                $v->errors()->add("$prefix.$n.ingredient_id", 'Shared ingredients are costed by cycle, not in recipes.');
            }
            $unit = $units[$l['unit_id'] ?? null] ?? null;
            $base = ($ingredients[$l['ingredient_id'] ?? null] ?? null)?->baseUnit;
            if (! $unit || ! $base || ! is_numeric($l['qty'] ?? null)) {
                continue;
            }
            if (! $unit->sameTypeAs($base)) {
                $v->errors()->add("$prefix.$n.unit_id", "Unit must be a {$base->type} unit");
            } elseif (round($unit->toBase((float) $l['qty']), 3) == 0) {
                $v->errors()->add("$prefix.$n.qty", 'Quantity is too small for the base unit.');
            }
        }
    }

    /** Saves in one transaction; photo files change only around the commit so a rollback never loses or orphans one. */
    private function persist(MenuItem $item, array $data, Request $request): MenuItem
    {
        $newPhoto = $request->hasFile('photo') ? $request->file('photo')->store('menu', 'public') : null;
        $oldPhoto = $item->photo_path;
        $changePhoto = $newPhoto || ($data['remove_photo'] ?? false);

        try {
            DB::transaction(function () use ($item, $data, $newPhoto, $changePhoto) {
                $this->save($item, $data);
                $changePhoto && $item->forceFill(['photo_path' => $newPhoto])->save();
            });
        } catch (Throwable $e) {
            $newPhoto && Storage::disk('public')->delete($newPhoto);
            throw $e;
        }
        $changePhoto && $oldPhoto && Storage::disk('public')->delete($oldPhoto);

        return $item;
    }

    private function save(MenuItem $item, array $data): MenuItem
    {
        $item->fill($data)->save();

        $units = Unit::all()->keyBy('id');
        $base = fn (array $l) => round($units[$l['unit_id']]->toBase((float) $l['qty']), 3);

        if (array_key_exists('recipe', $data)) {
            $item->recipeLines()->delete();
            foreach ($data['recipe'] ?? [] as $l) {
                $item->recipeLines()->create($l + ['base_qty' => $base($l)]);
            }
        }

        // Groups and choices keep their ids across saves so later order lines can point at them.
        $keptGroups = [];
        foreach (array_key_exists('option_groups', $data) ? $data['option_groups'] ?? [] : [] as $g => $groupData) {
            $group = $item->optionGroups()->find($groupData['id'] ?? null) ?? $item->optionGroups()->make();
            $group->fill($groupData + ['sort' => $g])->save();
            $keptGroups[] = $group->id;

            $keptChoices = [];
            foreach ($groupData['choices'] as $c => $choiceData) {
                $choice = $group->choices()->find($choiceData['id'] ?? null) ?? $group->choices()->make();
                $choice->fill($choiceData + ['sort' => $c, 'is_active' => true])->save();
                $keptChoices[] = $choice->id;
                if (array_key_exists('recipe', $choiceData)) {
                    $choice->recipeLines()->delete();
                    foreach ($choiceData['recipe'] ?? [] as $l) {
                        $choice->recipeLines()->create(['ingredient_id' => $l['ingredient_id'], 'base_qty' => $base($l)]);
                    }
                }
            }
            $group->choices()->whereNotIn('id', $keptChoices)->delete();
        }
        array_key_exists('option_groups', $data) && $item->optionGroups()->whereNotIn('id', $keptGroups)->delete();

        return $item;
    }

    /**
     * Extra ingredient cost of the options a bundle asks for (required groups only): [cheapest, dearest], each group's min_select choices summed.
     * shortcut: ignores the clamp ingredientNeeds() applies when a choice removes more than the recipe has; fine for a range shown while editing.
     *
     * @return array{int, int}
     */
    private static function requiredOptionCost(MenuItem $m): array
    {
        $range = [0, 0];
        foreach ($m->optionGroups->filter(fn ($g) => $g->min_select >= 1) as $g) {
            $costs = $g->choices->where('is_active', true)->map(fn ($c) => $c->recipeLines->sum(fn ($l) => $l->base_qty * $l->ingredient->recipeCostPerBase()))->sort()->values();
            $range[0] += $costs->take($g->min_select)->sum();
            $range[1] += $costs->reverse()->take($g->min_select)->sum();
        }

        return [(int) round($range[0]), (int) round($range[1])];
    }
}
