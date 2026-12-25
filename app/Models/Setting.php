<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Setting extends Model
{
    public const DEFAULTS = [
        'app_name' => 'Maple POS', // browser tab title and the sign-in text
        'short_name' => 'The Maple', // the sidebar brand, the Kitchen Display and the pickup TV
        'mark_path' => null,
        'outlet_name' => 'The Maple Board Game Cafe',
        'outlet_address' => '',
        'outlet_phone' => '',
        'outlet_whatsapp' => '', // stored as 62812…, shown as 0812 …; the outlet's own number, so guests may see it
        'wifi_name' => '', // printed on the table tents when set; open network = no password
        'wifi_password' => '', // secret: never in shared props, guest props or the audit log
        'outlet_instagram' => '',
        'logo_path' => null,
        'tax_rate' => 10,
        'rounding' => 100,
        'service_rate' => 0,
        'service_on_takeaway_orders' => true, // off: a whole takeaway order carries no service charge
        'service_on_takeaway' => false, // off: takeaway lines of a bill carry no service charge
        'tax_included' => false, // on: menu prices include the tax (PPN), so it is not added to the bill; payments keep the mode they were priced in
        'service_taxed' => true, // off: the service charge carries no tax
        'business_day_start' => '04:00',
        'opens' => '10:00',
        'closes' => '23:00',
        'timezone' => 'Asia/Jakarta',
        'open_days' => [1, 2, 3, 4, 5, 6, 7], // ISO weekdays, Monday = 1
        'queue_display_scope' => 'takeaway', // the pickup TV: takeaway numbers only, or every order (dine-in by table name)
        'paper_width' => 80,
        'kitchen_late_minutes' => 12,
        'attendance_late_minutes' => 5, // Late = more than this many minutes after the scheduled start
        'customer_regular_visits' => 8, // Regular = this many visits...
        'customer_regular_days' => 90, // ...within this many days (no settings screen yet: Setting::put)
        'notify_cash_difference' => 20000, // Rp; a closing shift off by more tells the Owner
        'notify_price_increase' => 10, // %; a purchase this much dearer than the last tells the Owner
        'notify_voids_per_shift' => 3, // more voids by one cashier in one shift tells the Owner
        'banner_rotate' => true, // the dashboard carousel (Settings > Dashboard banner)
        'banner_pause_on_hover' => true,
        'banner_interval' => 6, // seconds
        'insights' => [], // Insights & Forecast parameters that were changed: read and written through App\Services\Insights\Params
        'receipt_footer' => 'Thank you for playing with us! · See you next game.',
        // What the receipt shows (Settings > Printer & receipt); the Wi-Fi password then prints, so it is sent with receipts only while receipt_wifi is on.
        'receipt_logo' => true,
        'receipt_address' => true,
        'receipt_contact' => true,
        'receipt_cashier' => true,
        'receipt_table' => true,
        'receipt_tax' => true,
        'receipt_wifi' => false,
        'receipt_qr' => false,
    ];

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];

    /** Seconds a request's (or worker's) copy of the settings may live: long-running workers see another process's change within this. */
    private const MEMO_SECONDS = 5;

    /**
     * All settings. Memoised on the app instance (a fresh one per request and per test), so with CACHE_STORE=database a request reads
     * the cache once, not once per call. `put` and a queue job's start refresh it; the short life covers workers and other processes.
     */
    private static function loaded(): array
    {
        $memo = app()->make('setting.memo');
        if (! isset($memo['data']) || now()->getTimestamp() - $memo['at'] >= self::MEMO_SECONDS) {
            $memo['data'] = Cache::rememberForever('settings', fn () => static::pluck('value', 'key')->all());
            $memo['at'] = now()->getTimestamp();
        }

        return $memo['data'];
    }

    public static function forgetMemo(): void
    {
        app()->make('setting.memo')->exchangeArray([]);
    }

    private static function flush(): void
    {
        Cache::forget('settings');
        static::forgetMemo();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = static::loaded();

        if ($key === 'queue_display_token' && ! isset($all[$key])) {
            // insertOrIgnore: two first requests racing agree on one token.
            static::insertOrIgnore(['key' => $key, 'value' => json_encode(Str::random(32))]);
            static::flush();
            $all = static::loaded();
        }

        return array_key_exists($key, $all) ? $all[$key] : ($default ?? static::DEFAULTS[$key] ?? null);
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        static::flush();
    }
}
