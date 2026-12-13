<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Services\BusinessDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** Public order TV: today's takeaway pickup numbers only, never names, phones or items. */
class QueueController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(hash_equals((string) Setting::get('queue_display_token'), (string) $request->query('token')), 404);

        $orders = fn (array $status) => Order::whereIn('status', $status)
            ->whereHas('bill', fn ($q) => $q->where('type', 'takeaway')->whereNotNull('pickup_number')->whereDate('business_date', BusinessDay::date()))
            ->with('bill:id,pickup_number');
        $numbers = fn (array $status) => fn () => $orders($status)->orderBy('id')->get()->pluck('bill.pickup_number')->unique()->values();
        // Ready: the newest first, so the number that just turned ready leads and gets the highlight for a minute.
        $ready = fn () => $orders(['ready'])->orderByDesc('ready_at')->orderByDesc('id')->get();
        $logo = Setting::get('logo_path');

        return Inertia::render('queue/index', [
            'outlet' => ['name' => Setting::get('outlet_name'), 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
            'preparing' => $numbers(['pending', 'cooking']),
            'ready' => fn () => $ready()->pluck('bill.pickup_number')->unique()->values(),
            'just_ready' => fn () => $ready()->first(fn (Order $o) => $o->ready_at?->gt(now()->subMinute()))?->bill->pickup_number,
            'now' => now()->toIso8601String(), // the server clock leads: the TV's date and time follow the outlet, not the screen
        ]);
    }
}
