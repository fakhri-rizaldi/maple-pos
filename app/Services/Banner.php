<?php

namespace App\Services;

use App\Models\BannerSlide;
use App\Models\Bundle;
use App\Models\MenuCategory;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/** What the dashboard carousel shows, and what the Settings section edits. */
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

    /** @return array{slides: list<array<string, mixed>>, rotate: bool, pause: bool, interval: int} */
    public static function forDashboard(User $user): array
    {
        $today = self::today();
        $slides = BannerSlide::orderBy('sort')->orderBy('id')->get()->filter(fn (BannerSlide $s) => $s->status($today) === 'Active')->values();
        $canPos = $user->can('pos.order');
        $categories = $canPos ? MenuCategory::where('is_active', true)->pluck('id')->all() : [];
        $bundles = $canPos && $slides->contains(fn ($s) => $s->target_type === 'bundles') ? collect(Bundles::sellable('pos'))->where('sold_out', false)->pluck('id')->all() : [];

        return [
            'slides' => $slides->map(fn (BannerSlide $s) => [
                'id' => $s->id,
                'image_url' => self::imageUrl($s),
                'builtin' => (bool) $s->builtin,
                'title' => $s->title,
                'text' => $s->text,
                'button_label' => $s->button_label,
                'href' => $canPos ? self::href($s, $categories, $bundles) : null,
            ])->all(),
            ...self::options(),
        ];
    }

    /**
     * The button's link, built from the stored target. A category that is gone or inactive, or Bundles with nothing sellable, opens the POS plain.
     *
     * @param  list<int>  $categories  active category ids
     * @param  list<int>  $bundles  sellable bundle ids
     */
    private static function href(BannerSlide $s, array $categories, array $bundles): ?string
    {
        $label = filled($s->button_label);

        return match (true) {
            ! $label || $s->target_type === 'none' => null,
            $s->target_type === 'category' && in_array($s->target_id, $categories, true) => "/pos?category={$s->target_id}",
            $s->target_type === 'bundles' && $s->target_id && in_array($s->target_id, $bundles, true) => "/pos?category=0&bundle={$s->target_id}",
            $s->target_type === 'bundles' && ! $s->target_id && $bundles !== [] => '/pos?category=0',
            default => '/pos',
        };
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
            'bundles' => Bundle::where('show_banner', true)->orderBy('name')->get(['id', 'name'])->all(),
            'builtins' => collect(BannerSlide::BUILTIN)->map(fn ($label, $name) => ['name' => $name, 'label' => $label, 'url' => "/images/banners/$name.png"])->values()->all(),
            'limit' => BannerSlide::LIMIT,
            'intervals' => BannerSlide::INTERVALS,
            'default_title' => BannerSlide::DEFAULT_TITLE,
        ];
    }
}
