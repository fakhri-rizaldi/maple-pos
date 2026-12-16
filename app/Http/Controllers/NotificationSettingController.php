<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Audit;
use App\Services\NotifyEvents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class NotificationSettingController extends Controller
{
    /** Settings page props for the Notifications section. */
    public static function props(): array
    {
        return [
            'roles' => NotifyEvents::roles(),
            'matrix' => NotifyEvents::matrix(),
            'events' => collect(NotifyEvents::EVENTS)->map(fn ($e, $key) => ['key' => $key, ...collect($e)->only(['group', 'label', 'hint', 'how'])])->values()->all(),
            'limits' => ['kitchen_late_minutes' => Setting::get('kitchen_late_minutes'), ...collect(NotifyEvents::LIMITS)->map(fn ($l, $k) => Setting::get($k))->all()],
        ];
    }

    /** One request: the whole matrix and the four limits. Order late after is the Kitchen setting itself, not a copy. */
    public function update(Request $request): RedirectResponse
    {
        $roles = NotifyEvents::roles();
        $limits = collect(NotifyEvents::LIMITS)->mapWithKeys(fn ($l, $k) => [$k => ['required', 'integer', "between:{$l[2]},{$l[3]}"]])->all();
        $data = $request->validate([
            'matrix' => ['present', 'array:'.implode(',', array_keys(NotifyEvents::EVENTS))],
            'matrix.*' => ['array'],
            'matrix.*.*' => ['string', Rule::in($roles)],
            'kitchen_late_minutes' => ['required', 'integer', 'between:1,240'],
            ...$limits,
        ]);

        $matrix = collect(NotifyEvents::EVENTS)->map(fn ($e, $key) => array_values(array_unique($data['matrix'][$key] ?? [])))->all();
        $changed = [];
        foreach (['notify_matrix' => $matrix, 'kitchen_late_minutes' => (int) $data['kitchen_late_minutes'], ...collect($limits)->map(fn ($r, $k) => (int) $data[$k])->all()] as $key => $value) {
            if (Setting::get($key) !== $value) {
                Setting::put($key, $value);
                $changed[] = $key;
            }
        }
        $changed && Audit::log('settings.notifications_changed', null, ['keys' => $changed]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Notification settings saved']);

        return back();
    }
}
