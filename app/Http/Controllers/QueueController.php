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

        $numbers = fn (array $status) => fn () => Order::whereIn('status', $status)
            ->whereHas('bill', fn ($q) => $q->where('type', 'takeaway')->whereNotNull('pickup_number')->whereDate('business_date', BusinessDay::date()))
            ->with('bill:id,pickup_number')->orderBy('id')->get()->pluck('bill.pickup_number')->unique()->values();
        $logo = Setting::get('logo_path');

        return Inertia::render('queue/index', [
            'outlet' => ['name' => Setting::get('outlet_name'), 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
            'preparing' => $numbers(['pending', 'cooking']),
            'ready' => $numbers(['ready']),
        ]);
    }
}
