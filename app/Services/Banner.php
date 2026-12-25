<?php

namespace App\Services;

use App\Models\BannerSlide;
use App\Models\Bundle;
use App\Models\MenuCategory;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/** What the guest menu carousel shows, and what the Settings section edits. */
class Banner
{
    /** Slide days are whole days of the outlet's calendar, not business days. */
    public static function today(): string
    {
        return CarbonImmutable::now('Asia/Jakarta')->toDateString();
    }

    public static function imageUrl(BannerSlide $s): string
    {
        return $s->builtin ? "/images/banners/{$s->builtin}.png" : Storage::disk('public')->url($s->image_path);
    }

    /**
     * What the guest QR menu carousel shows: active slides, each with its button only while its target is on the menu.
     * A slide's `target` is the menu tab to open: a category id, 0 for Bundles, null for no button.
     *
     * @param  array<int, list<int>>  $categories  QR-visible item ids by category id
     * @param  list<int>  $bundles  sellable (not sold out) bundle ids
     */
    public static function forGuest(array $categories, array $bundles): array
    {
        $today = self::today();
        $slides = BannerSlide::orderBy('sort')->orderBy('id')->get()->filter(fn (BannerSlide $s) => $s->status($today) === 'Active')->map(fn (BannerSlide $s) => [
            'id' => $s->id,
            'image_url' => self::imageUrl($s),
            'builtin' => (bool) $s->builtin,
            'title' => $s->title,
            'text' => $s->text,
            'button_label' => $s->button_label,
            'href' => null,
            'target' => ! filled($s->button_label) ? null : match (true) {
                $s->target_type === 'category' && isset($categories[$s->target_id]) => $s->target_id,
                $s->target_type === 'bundles' && $bundles !== [] && (! $s->target_id || in_array($s->target_id, $bundles, true)) => 0,
                default => null,
            },
        ]);

        return ['slides' => $slides->values()->all(), ...self::options()];
    }

    /** @return array{rotate: bool, pause: bool, interval: int} */
    public static function options(): array
    {
        return ['rotate' => (bool) Setting::get('banner_rotate'), 'pause' => (bool) Setting::get('banner_pause_on_hover'), 'interval' => (int) Setting::get('banner_interval')];
    }

    /** Props of the Settings section. */
    public static function forSettings(): array
    {
        $today = self::today();

        return [
            'slides' => BannerSlide::orderBy('sort')->orderBy('id')->get()->map(fn (BannerSlide $s) => [
                ...$s->only('id', 'builtin', 'title', 'text', 'button_label', 'target_type', 'target_id', 'is_active'),
                'starts_on' => $s->starts_on?->toDateString(),
                'ends_on' => $s->ends_on?->toDateString(),
                'image_url' => self::imageUrl($s),
                'status' => $s->status($today),
            ])->all(),
            'options' => self::options(),
            'categories' => MenuCategory::where('is_active', true)->orderBy('sort')->get(['id', 'name'])->all(),
            'bundles' => Bundle::orderBy('name')->get(['id', 'name'])->all(),
            'builtins' => collect(BannerSlide::BUILTIN)->map(fn ($label, $name) => ['name' => $name, 'label' => $label, 'url' => "/images/banners/$name.png"])->values()->all(),
            'limit' => BannerSlide::LIMIT,
            'intervals' => BannerSlide::INTERVALS,
            'default_title' => BannerSlide::DEFAULT_TITLE,
        ];
    }
}
