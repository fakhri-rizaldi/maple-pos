<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Audit;
use App\Services\Banner;
use App\Services\Customers;
use App\Services\Insights\Params;
use App\Services\ReceiptOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    /** Field groups by the permission that edits them. */
    private const OUTLET = ['app_name', 'short_name', 'outlet_whatsapp', 'outlet_name', 'outlet_address', 'outlet_phone', 'outlet_instagram', 'tax_rate', 'rounding', 'service_rate', 'service_on_takeaway', 'service_on_takeaway_orders', 'tax_included', 'service_taxed', 'business_day_start', 'kitchen_late_minutes', 'opens', 'closes', 'timezone', 'open_days', 'queue_display_scope'];

    /** Wi-Fi of the table tents (settings.outlet too), edited on Tables; never sent to the Settings page or any shared prop. The one exception is the receipt's Wi-Fi check: with it on, the name and password go with receipts and the printer preview (see ReceiptOptions), to nobody else. */
    private const WIFI = ['wifi_name', 'wifi_password'];

    private const PRINTER = ['paper_width', 'receipt_footer', 'receipt_logo', 'receipt_address', 'receipt_contact', 'receipt_cashier', 'receipt_table', 'receipt_tax', 'receipt_wifi', 'receipt_qr'];

    public function index(Request $request): Response
    {
        $outlet = $request->user()->can('settings.outlet');
        $printer = $request->user()->can('settings.printer');
        $notifications = $request->user()->can('settings.notifications');
        $banner = $request->user()->can('settings.banner');
        $keys = [...($outlet ? self::OUTLET : []), ...($printer ? self::PRINTER : [])];
        $logo = Setting::get('logo_path');
        $mark = Setting::get('mark_path');

        return Inertia::render('settings/index', [
            'settings' => [...collect($keys)->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all(), ...($outlet ? ['outlet_whatsapp' => Customers::format(Setting::get('outlet_whatsapp')) ?? '', 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null, 'mark_url' => $mark ? Storage::disk('public')->url($mark) : null, 'qris_url' => ($q = Setting::get('qris_image_path')) ? Storage::disk('public')->url($q) : null,
                'queue_display_token' => Setting::get('queue_display_token')] : [])],
            'can' => ['outlet' => $outlet, 'printer' => $printer, 'notifications' => $notifications, 'banner' => $banner],
            'banner' => $banner ? Banner::forSettings() : null,
            'insights' => $outlet ? ['values' => Params::current()->all(), 'fields' => Params::fields(), 'gemini_key' => filled(config('services.gemini.key'))] : null, // whether there is a key, never the key
            // For the preview and the test print, only while the check is saved on: the preview shows a sample name until then.
            'wifi' => $printer ? ReceiptOptions::wifi() : null,
            'notifications' => $notifications ? NotificationSettingController::props() : null,
            // Outlet identity is on every receipt, so the preview shows it to printer-only users too.
            'outlet' => ['name' => Setting::get('outlet_name'), 'address' => Setting::get('outlet_address'), 'phone' => Setting::get('outlet_phone'), 'instagram' => Setting::get('outlet_instagram'), 'whatsapp' => Customers::format(Setting::get('outlet_whatsapp')) ?? '',
                'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
        ]);
    }

    public function appearance(Request $request): RedirectResponse
    {
        $mode = $request->validate(['appearance' => ['required', Rule::in(['light', 'dark'])]])['appearance'];

        // Not HTTP-only so JS can read it.
        return back()->withCookie(cookie('appearance', $mode, 60 * 24 * 365, httpOnly: false, sameSite: 'lax'));
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if(($request->hasAny([...self::OUTLET, ...self::WIFI]) || $request->hasFile('logo') || $request->hasFile('mark_logo') || $request->hasFile('qris_image') || $request->boolean('remove_qris')) && $user->cannot('settings.outlet'), 403);
        abort_if($request->hasAny(self::PRINTER) && $user->cannot('settings.printer'), 403);

        $data = $request->validate([
            'app_name' => ['sometimes', 'required', 'string', 'max:40'],
            'short_name' => ['sometimes', 'required', 'string', 'max:30'],
            'outlet_whatsapp' => ['sometimes', 'nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || $v === '' || preg_match(Customers::PHONE_RULE, preg_replace('/[\s\-]+/', '', $v)) || $fail('Enter a valid phone number.')],
            // 32 and 63 are the longest a Wi-Fi name and a WPA password can be. A password needs its network.
            'wifi_name' => ['nullable', 'string', 'max:32', 'required_with:wifi_password'],
            'wifi_password' => ['nullable', 'string', 'max:63'],
            'outlet_name' => ['sometimes', 'required', 'string', 'max:100'],
            'outlet_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'outlet_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'outlet_instagram' => ['sometimes', 'nullable', 'string', 'max:50'],
            'tax_rate' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'rounding' => ['sometimes', 'required', Rule::in([1, 100, 500, 1000])],
            'service_rate' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'service_on_takeaway' => ['sometimes', 'boolean'],
            'service_on_takeaway_orders' => ['sometimes', 'boolean'],
            'tax_included' => ['sometimes', 'boolean'],
            'service_taxed' => ['sometimes', 'boolean'],
            'business_day_start' => ['sometimes', 'required', 'date_format:H:i'],
            'kitchen_late_minutes' => ['sometimes', 'required', 'integer', 'between:1,240'],
            'opens' => ['sometimes', 'required', 'date_format:H:i'],
            'closes' => ['sometimes', 'required', 'date_format:H:i'],
            'timezone' => ['sometimes', 'required', Rule::in(['Asia/Jakarta'])], // the only zone the app runs in
            'open_days' => ['sometimes', 'required', 'array', 'min:1'],
            'open_days.*' => ['integer', 'between:1,7', 'distinct'],
            'queue_display_scope' => ['sometimes', 'required', Rule::in(['takeaway', 'all'])],
            'paper_width' => ['sometimes', 'required', Rule::in([58, 80])],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:200'],
            ...collect(ReceiptOptions::CHECKS)->mapWithKeys(fn ($c) => ["receipt_$c" => ['sometimes', 'boolean']])->all(),
            // SVG is rejected on purpose: it can carry scripts and there is no sanitiser installed.
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'],
            'mark_logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'],
            'qris_image' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'],
            'remove_qris' => ['sometimes', 'boolean'],
        ]);
        isset($data['outlet_whatsapp']) && $data['outlet_whatsapp'] = Customers::normalizePhone($data['outlet_whatsapp']) ?? '';
        // No network name, no password (the tent prints neither).
        array_key_exists('wifi_name', $data) && blank($data['wifi_name']) && $data['wifi_password'] = '';

        foreach (ReceiptOptions::CHECKS as $c) {
            isset($data["receipt_$c"]) && $data["receipt_$c"] = $request->boolean("receipt_$c"); // multipart carries 1/0
        }
        isset($data['service_on_takeaway']) && $data['service_on_takeaway'] = $request->boolean('service_on_takeaway'); // multipart carries 1/0
        isset($data['service_on_takeaway_orders']) && $data['service_on_takeaway_orders'] = $request->boolean('service_on_takeaway_orders');
        foreach (['tax_included', 'service_taxed'] as $k) {
            isset($data[$k]) && $data[$k] = $request->boolean($k);
        }
        foreach (['rounding', 'paper_width', 'kitchen_late_minutes'] as $k) {
            isset($data[$k]) && $data[$k] = (int) $data[$k];
        }
        foreach (['tax_rate', 'service_rate'] as $k) {
            isset($data[$k]) && $data[$k] += 0;
        }
        if (isset($data['open_days'])) {
            $data['open_days'] = collect($data['open_days'])->map(fn ($d) => (int) $d)->sort()->values()->all();
        }
        foreach (['logo' => 'logo_path', 'mark_logo' => 'mark_path', 'qris_image' => 'qris_image_path'] as $field => $key) {
            if ($request->hasFile($field)) {
                $data[$key] = $request->file($field)->store($field === 'qris_image' ? 'qris' : 'logos', 'public');
                $old = Setting::get($key);
                $old && Storage::disk('public')->delete($old);
            }
            unset($data[$field]);
        }
        // The QRIS method is on exactly while the shop's image is saved.
        if ($request->boolean('remove_qris') && ! $request->hasFile('qris_image')) {
            $old = Setting::get('qris_image_path');
            $old && Storage::disk('public')->delete($old);
            $data['qris_image_path'] = '';
        }
        unset($data['remove_qris']);
        if (isset($data['qris_image_path'])) {
            DB::table('payment_methods')->where('name', 'QRIS')->update(['is_active' => $data['qris_image_path'] !== '']);
        }

        $changed = [];
        foreach ($data as $key => $value) {
            $value ??= '';
            if (Setting::get($key) !== $value) {
                Setting::put($key, $value);
                $changed[] = $key;
            }
        }
        $changed && Audit::log('settings.changed', null, ['keys' => $changed]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Settings saved']);

        return back();
    }

    /** The Insights parameters, posted as group => [key => value]. Params checks every value, stores it and writes the audit row. */
    public function insights(Request $request): RedirectResponse
    {
        Params::save($request->except('_method', '_token'));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Insights settings saved. They count from the next run.']);

        return back();
    }

    public function regenerateToken(): RedirectResponse
    {
        Setting::put('queue_display_token', Str::random(32));
        Audit::log('settings.queue_token_regenerated');

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Queue display link renewed']);

        return back();
    }
}
