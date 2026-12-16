<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    /** Field groups by the permission that edits them. */
    private const OUTLET = ['outlet_name', 'outlet_address', 'outlet_phone', 'outlet_instagram', 'tax_rate', 'rounding', 'service_rate', 'business_day_start', 'kitchen_late_minutes', 'opens', 'closes', 'timezone', 'open_days'];

    private const PRINTER = ['paper_width', 'receipt_footer'];

    public function index(Request $request): Response
    {
        $outlet = $request->user()->can('settings.outlet');
        $printer = $request->user()->can('settings.printer');
        $notifications = $request->user()->can('settings.notifications');
        $keys = [...($outlet ? self::OUTLET : []), ...($printer ? self::PRINTER : [])];
        $logo = Setting::get('logo_path');

        return Inertia::render('settings/index', [
            'settings' => collect($keys)->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all()
                + ($outlet ? ['logo_url' => $logo ? Storage::disk('public')->url($logo) : null, 'queue_display_token' => Setting::get('queue_display_token')] : []),
            'can' => ['outlet' => $outlet, 'printer' => $printer, 'notifications' => $notifications],
            'notifications' => $notifications ? NotificationSettingController::props() : null,
            // Outlet identity is on every receipt, so the preview shows it to printer-only users too.
            'outlet' => ['name' => Setting::get('outlet_name'), 'address' => Setting::get('outlet_address'), 'phone' => Setting::get('outlet_phone'), 'instagram' => Setting::get('outlet_instagram'),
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
        abort_if(($request->hasAny(self::OUTLET) || $request->hasFile('logo')) && $user->cannot('settings.outlet'), 403);
        abort_if($request->hasAny(self::PRINTER) && $user->cannot('settings.printer'), 403);

        $data = $request->validate([
            'outlet_name' => ['sometimes', 'required', 'string', 'max:100'],
            'outlet_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'outlet_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'outlet_instagram' => ['sometimes', 'nullable', 'string', 'max:50'],
            'tax_rate' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'rounding' => ['sometimes', 'required', Rule::in([1, 100, 500, 1000])],
            'service_rate' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'business_day_start' => ['sometimes', 'required', 'date_format:H:i'],
            'kitchen_late_minutes' => ['sometimes', 'required', 'integer', 'between:1,240'],
            'opens' => ['sometimes', 'required', 'date_format:H:i'],
            'closes' => ['sometimes', 'required', 'date_format:H:i'],
            'timezone' => ['sometimes', 'required', Rule::in(['Asia/Jakarta'])], // the only zone the app runs in
            'open_days' => ['sometimes', 'required', 'array', 'min:1'],
            'open_days.*' => ['integer', 'between:1,7', 'distinct'],
            'paper_width' => ['sometimes', 'required', Rule::in([58, 80])],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:200'],
            // SVG is rejected on purpose: it can carry scripts and there is no sanitiser installed.
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        foreach (['rounding', 'paper_width', 'kitchen_late_minutes'] as $k) {
            isset($data[$k]) && $data[$k] = (int) $data[$k];
        }
        foreach (['tax_rate', 'service_rate'] as $k) {
            isset($data[$k]) && $data[$k] += 0;
        }
        if (isset($data['open_days'])) {
            $data['open_days'] = collect($data['open_days'])->map(fn ($d) => (int) $d)->sort()->values()->all();
        }
        if ($request->hasFile('logo')) {
            $data['logo_path'] = $request->file('logo')->store('logos', 'public');
            $old = Setting::get('logo_path');
            $old && Storage::disk('public')->delete($old);
        }
        unset($data['logo']);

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

    public function regenerateToken(): RedirectResponse
    {
        Setting::put('queue_display_token', Str::random(32));
        Audit::log('settings.queue_token_regenerated');

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Queue display link renewed']);

        return back();
    }
}
