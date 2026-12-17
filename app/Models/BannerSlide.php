<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BannerSlide extends Model
{
    public const LIMIT = 6;

    /** Graphics that ship with the app (public/images/banners/<name>.png), by the name a slide stores. */
    public const BUILTIN = ['good-food' => 'Good food', 'weekend-marathon' => 'Weekend marathon', 'burger-iced-orange' => 'Burger + iced orange', 'takeaway' => 'Takeaway', 'christmas' => 'Christmas'];

    /** Seconds between slides. */
    public const INTERVALS = [4, 6, 8, 10];

    /** The title today's banner colours its last word in. */
    public const DEFAULT_TITLE = 'Good Food, Good Mood!';

    protected $fillable = ['builtin', 'image_path', 'title', 'text', 'button_label', 'target_type', 'target_id', 'starts_on', 'ends_on', 'sort', 'is_active'];

    protected $casts = ['target_id' => 'int', 'sort' => 'int', 'is_active' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];

    /** Active, Scheduled, Ended or Off on the given Jakarta day (Y-m-d); both ends of the dates count. */
    public function status(string $today): string
    {
        return match (true) {
            ! $this->is_active => 'Off',
            $this->starts_on && $this->starts_on->toDateString() > $today => 'Scheduled',
            $this->ends_on && $this->ends_on->toDateString() < $today => 'Ended',
            default => 'Active',
        };
    }
}
