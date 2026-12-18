<?php

namespace App\Http\Controllers;

use App\Models\Bundle;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

/** Bundle admin. The list is Bundles::listing(); MenuItemController::index renders it. */
class BundleController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $bundle = $this->persist(new Bundle, $this->validated($request), $request);
        Audit::log('bundle.saved', $bundle, ['name' => $bundle->name, 'price' => $bundle->price, 'created' => true]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Bundle added']);

        return back();
    }

    public function update(Request $request, Bundle $bundle): RedirectResponse
    {
        $old = $bundle->price;
        $this->persist($bundle, $this->validated($request), $request);
        Audit::log('bundle.saved', $bundle, ['name' => $bundle->name, 'price' => $bundle->price, 'old_price' => $old]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Bundle saved']);

        return back();
    }

    public function toggle(Bundle $bundle): RedirectResponse
    {
        $bundle->update(['is_active' => ! $bundle->is_active]);
        Audit::log('bundle.toggled', $bundle, ['name' => $bundle->name, 'is_active' => $bundle->is_active]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $bundle->is_active ? 'Bundle activated' : 'Bundle deactivated']);

        return back();
    }

    /** Never ordered: delete it. Otherwise deactivate, so order history keeps it. */
    public function destroy(Bundle $bundle): RedirectResponse
    {
        $deleted = DB::transaction(function () use ($bundle) {
            $locked = Bundle::lockForUpdate()->findOrFail($bundle->id);

            return ! $locked->isReferenced() && $locked->delete();
        });
        if ($deleted) {
            $bundle->photo_path && Storage::disk('public')->delete($bundle->photo_path);
            Audit::log('bundle.deleted', $bundle, ['name' => $bundle->name]);
        } else {
            $bundle->update(['is_active' => false]);
            Audit::log('bundle.toggled', $bundle, ['name' => $bundle->name, 'is_active' => false]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $deleted ? 'Bundle deleted' : 'Bundle deactivated, it is in order history']);

        return back();
    }

    private function validated(Request $request): array
    {
        $item = ['required', 'integer', Rule::exists('menu_items', 'id')->whereNull('archived_at')];

        $validator = validator($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_photo' => ['sometimes', 'boolean'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7', 'distinct'],
            'starts_at' => ['nullable', 'required_with:ends_at', 'date_format:H:i'], // both empty = all day
            'ends_at' => ['nullable', 'required_with:starts_at', 'date_format:H:i'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'show_pos' => ['required', 'boolean'],
            'show_qr' => ['required', 'boolean'],
            'show_banner' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'items' => ['nullable', 'array', 'max:20'], // multipart drops an empty list and sends ''
            'items.*.menu_item_id' => $item,
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'groups' => ['nullable', 'array', 'max:10'],
            'groups.*.name' => ['required', 'string', 'max:100'],
            'groups.*.pick' => ['required', 'integer', 'min:1', 'max:10'],
            'groups.*.options' => ['required', 'array', 'min:1', 'max:30'],
            'groups.*.options.*.menu_item_id' => $item,
            'groups.*.options.*.upcharge' => ['required', 'integer', 'min:0', 'max:100000000'],
        ], [
            'items.*.menu_item_id' => 'Item row :position: pick a menu item.',
            'items.*.qty' => 'Item row :position: enter a quantity from 1 to 20.',
            'groups.*.name' => 'Choice group :position needs a name.',
            'groups.*.pick' => 'Choice group :position: enter how many to pick, from 1 to 10.',
            'groups.*.options' => 'Choice group :position needs at least one option.',
            'groups.*.options.*.menu_item_id' => 'Option :second-position in choice group :first-position: pick a menu item.',
            'groups.*.options.*.upcharge' => 'Option :second-position in choice group :first-position: enter a whole rupiah amount.',
            'days.*' => 'Day :position: pick a valid, unrepeated day.',
        ]);
        $validator->after(fn ($v) => ($v->getData()['items'] ?? []) === [] && ($v->getData()['groups'] ?? []) === [] && $v->errors()->add('items', 'Add at least one item or choice group.'));

        return $validator->validate();
    }

    /** One transaction; the photo file changes only around the commit so a rollback never loses or orphans one. */
    private function persist(Bundle $bundle, array $data, Request $request): Bundle
    {
        $newPhoto = $request->hasFile('photo') ? $request->file('photo')->store('bundles', 'public') : null;
        $oldPhoto = $bundle->photo_path;
        $changePhoto = $newPhoto || ($data['remove_photo'] ?? false);

        try {
            DB::transaction(function () use ($bundle, $data, $newPhoto, $changePhoto) {
                $bundle->fill(array_merge($data, ['days' => array_map('intval', $data['days'])]))->save();
                $changePhoto && $bundle->forceFill(['photo_path' => $newPhoto])->save();
                // Order lines point at the bundle, not at its parts, so the parts are simply rewritten.
                $bundle->items()->delete();
                $bundle->groups()->delete();
                foreach ($data['items'] ?? [] as $i) {
                    $bundle->items()->create($i);
                }
                foreach ($data['groups'] ?? [] as $g => $groupData) {
                    $group = $bundle->groups()->create($groupData + ['sort' => $g]);
                    foreach ($groupData['options'] as $o => $option) {
                        $group->options()->create($option + ['sort' => $o]);
                    }
                }
            });
        } catch (Throwable $e) {
            $newPhoto && Storage::disk('public')->delete($newPhoto);
            throw $e;
        }
        $changePhoto && $oldPhoto && Storage::disk('public')->delete($oldPhoto);

        return $bundle;
    }
}
