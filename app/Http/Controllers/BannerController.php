<?php

namespace App\Http\Controllers;

use App\Models\BannerSlide;
use App\Models\Bundle;
use App\Models\MenuCategory;
use App\Models\Setting;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

/** Slides of the dashboard banner (Settings > Dashboard banner, permission settings.banner). The page itself is SettingController::index. */
class BannerController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $file = $request->hasFile('image') ? $request->file('image')->store('banners', 'public') : null;

        try {
            $slide = DB::transaction(function () use ($data, $file, $request) {
                // pluck, not count: Postgres refuses FOR UPDATE on an aggregate. Two requests for the sixth slide queue up here.
                $rows = BannerSlide::lockForUpdate()->pluck('sort');
                if ($rows->count() >= BannerSlide::LIMIT) {
                    throw ValidationException::withMessages(['title' => 'A banner has at most '.BannerSlide::LIMIT.' slides. Delete one first.']);
                }

                return BannerSlide::create($data + ['builtin' => $file ? null : $request->input('builtin'), 'image_path' => $file, 'sort' => ($rows->max() ?? -1) + 1]);
            });
        } catch (Throwable $e) {
            $file && Storage::disk('public')->delete($file);
            throw $e;
        }
        Audit::log('banner.saved', $slide, ['title' => $slide->title, 'created' => true]);
        $this->saved('Slide added');

        return back();
    }

    public function update(Request $request, BannerSlide $slide): RedirectResponse
    {
        $data = $this->validated($request, $slide);
        $file = $request->hasFile('image') ? $request->file('image')->store('banners', 'public') : null;
        $old = $slide->image_path;
        // A new file or a built-in graphic replaces what the slide had.
        $change = $file || $request->filled('builtin');

        try {
            $slide->fill($data)->forceFill($change ? ['image_path' => $file, 'builtin' => $file ? null : $request->input('builtin')] : [])->save();
        } catch (Throwable $e) {
            $file && Storage::disk('public')->delete($file);
            throw $e;
        }
        $change && $old && Storage::disk('public')->delete($old);
        Audit::log('banner.saved', $slide, ['title' => $slide->title]);
        $this->saved('Slide saved');

        return back();
    }

    public function destroy(BannerSlide $slide): RedirectResponse
    {
        $slide->delete();
        $slide->image_path && Storage::disk('public')->delete($slide->image_path);
        Audit::log('banner.deleted', $slide, ['title' => $slide->title]);
        $this->saved('Slide deleted');

        return back();
    }

    /** The whole list in its new order: it must name every slide once, so two editors cannot lose a slide between them. */
    public function reorder(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer', 'distinct']])['ids'];
        DB::transaction(function () use ($ids) {
            abort_unless(collect($ids)->sort()->values()->all() === BannerSlide::lockForUpdate()->pluck('id')->sort()->values()->all(), 422, 'The list changed. Reload and try again.');
            foreach ($ids as $i => $id) {
                BannerSlide::whereKey($id)->update(['sort' => $i]);
            }
        });
        Audit::log('banner.reordered', null, ['ids' => $ids]);

        return back();
    }

    /** The switches and the interval of the live preview: saved at once. */
    public function options(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'rotate' => ['sometimes', 'boolean'],
            'pause' => ['sometimes', 'boolean'],
            'interval' => ['sometimes', Rule::in(BannerSlide::INTERVALS)],
        ]);
        $changed = [];
        foreach (['rotate' => 'banner_rotate', 'pause' => 'banner_pause_on_hover', 'interval' => 'banner_interval'] as $field => $key) {
            if (array_key_exists($field, $data)) {
                $value = $field === 'interval' ? (int) $data[$field] : (bool) $data[$field];
                if (Setting::get($key) !== $value) {
                    Setting::put($key, $value);
                    $changed[$key] = $value;
                }
            }
        }
        $changed && Audit::log('banner.options', null, $changed);

        return back();
    }

    private function saved(string $message): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
    }

    private function validated(Request $request, ?BannerSlide $slide): array
    {
        $data = $request->validate([
            'builtin' => ['nullable', ...($slide ? [] : ['required_without:image']), Rule::in(array_keys(BannerSlide::BUILTIN)), 'prohibits:image'],
            // SVG is rejected on purpose, as for logos: it can carry scripts.
            'image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            // The caps keep title, text and button inside the banner's 253 px at 700 px wide (title two lines, text two lines).
            'title' => ['required', 'string', 'max:24'],
            'text' => ['nullable', 'string', 'max:70'],
            'target_type' => ['required', Rule::in(['pos', 'category', 'bundles', 'none'])],
            'target_id' => ['nullable', 'integer'],
            'button_label' => ['nullable', 'string', 'max:16', 'required_unless:target_type,none'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'is_active' => ['required', 'boolean'],
        ]);
        $type = $data['target_type'];
        $id = $data['target_id'] ?? null;
        $valid = match ($type) {
            'category' => $id && MenuCategory::where('is_active', true)->whereKey($id)->exists(),
            'bundles' => $id === null || Bundle::where('show_banner', true)->whereKey($id)->exists(),
            default => $id === null,
        };
        $valid || throw ValidationException::withMessages(['target_id' => 'Choose where the button opens.']);
        $none = $type === 'none';

        // Unsent optional fields are cleared (the form always sends them); the image fields are handled by the caller.
        return ['title' => $data['title'], 'text' => $data['text'] ?? null, 'target_type' => $type, 'target_id' => $id, 'button_label' => $none ? null : $data['button_label'],
            'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null, 'is_active' => $data['is_active']];
    }
}
