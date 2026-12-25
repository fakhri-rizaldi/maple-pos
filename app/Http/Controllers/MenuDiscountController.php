<?php

namespace App\Http\Controllers;

use App\Models\MenuDiscount;
use App\Services\Audit;
use App\Services\ShiftService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Scheduled promos on menu items. The list is MenuDiscountController::listing(); MenuItemController::index renders it. */
class MenuDiscountController extends Controller
{
    public static function listing(): array
    {
        return MenuDiscount::with(['items:id,name', 'categories:id,name'])->orderBy('name')->orderBy('id')->get()->map(fn (MenuDiscount $d) => $d->only('id', 'name', 'type', 'value', 'days', 'starts_on', 'ends_on', 'is_active', 'scope') + [
            'starts_at' => $d->starts_at ? substr($d->starts_at, 0, 5) : null,
            'ends_at' => $d->ends_at ? substr($d->ends_at, 0, 5) : null,
            'menu_item_ids' => $d->items->pluck('id')->all(),
            'item_names' => $d->items->pluck('name')->all(),
            'category_ids' => $d->categories->pluck('id')->all(),
            'category_names' => $d->categories->pluck('name')->all(),
        ])->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->persist(new MenuDiscount, $this->validated($request));
        Audit::log('menu_discount.saved', $d, ['name' => $d->name, 'type' => $d->type, 'value' => $d->value, 'created' => true]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Discount added']);

        return back();
    }

    public function update(Request $request, MenuDiscount $menuDiscount): RedirectResponse
    {
        $this->persist($menuDiscount, $this->validated($request));
        Audit::log('menu_discount.saved', $menuDiscount, ['name' => $menuDiscount->name, 'type' => $menuDiscount->type, 'value' => $menuDiscount->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Discount saved']);

        return back();
    }

    /** Never on an order: delete it. Otherwise switch it off, so order history keeps it. */
    public function destroy(MenuDiscount $menuDiscount): RedirectResponse
    {
        $deleted = DB::transaction(fn () => ! ($locked = MenuDiscount::lockForUpdate()->findOrFail($menuDiscount->id))->isReferenced() && $locked->delete());
        if ($deleted) {
            Audit::log('menu_discount.deleted', $menuDiscount, ['name' => $menuDiscount->name]);
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Discount deleted']);
        } else {
            $menuDiscount->update(['is_active' => false]);
            Audit::log('menu_discount.toggled', $menuDiscount, ['name' => $menuDiscount->name, 'is_active' => false]);
            Inertia::flash('toast', ['type' => 'success', 'message' => 'This discount is on past orders, so it was switched off instead.']);
        }

        return back();
    }

    private function validated(Request $request): array
    {
        $percent = $request->input('type') === 'percent';

        return validator($request->all(), [
            'name' => ['required', 'string', 'max:60'],
            'type' => ['required', 'in:percent,amount'],
            // A stored % above 100 would make BillMath throw at payment, so it is stopped here.
            'value' => ['required', 'integer', 'min:1', 'max:'.($percent ? 100 : ShiftService::MAX_CASH)],
            // Old clients send no scope: they pick items.
            'scope' => ['sometimes', 'in:all,categories,items'],
            'category_ids' => ['exclude_unless:scope,categories', 'required', 'array', 'min:1'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('menu_categories', 'id')],
            'menu_item_ids' => ['exclude_if:scope,all,categories', 'required', 'array', 'min:1'],
            'menu_item_ids.*' => ['integer', 'distinct', Rule::exists('menu_items', 'id')->whereNull('archived_at')],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7', 'distinct'],
            'starts_at' => ['nullable', 'required_with:ends_at', 'date_format:H:i'], // both empty = all day
            'ends_at' => ['nullable', 'required_with:starts_at', 'date_format:H:i'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'is_active' => ['required', 'boolean'],
        ], [
            'value.max' => $percent ? 'A discount cannot be more than 100%' : 'That amount is too large.',
            'menu_item_ids.required' => 'Pick at least one item',
            'menu_item_ids.min' => 'Pick at least one item',
            'category_ids.required' => 'Pick at least one category',
            'category_ids.min' => 'Pick at least one category',
        ])->validate() + ['scope' => 'items'];
    }

    private function persist(MenuDiscount $discount, array $data): MenuDiscount
    {
        DB::transaction(function () use ($discount, $data) {
            $discount->fill(array_merge(Arr::except($data, ['menu_item_ids', 'category_ids']), ['days' => array_map('intval', $data['days'])]))->save();
            // Only the chosen scope keeps links, so a later switch back starts clean.
            $discount->items()->sync($data['scope'] === 'items' ? $data['menu_item_ids'] : []);
            $discount->categories()->sync($data['scope'] === 'categories' ? $data['category_ids'] : []);
        });

        return $discount;
    }
}
