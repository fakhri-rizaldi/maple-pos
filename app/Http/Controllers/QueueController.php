<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Services\BusinessDay;
use App\Services\OpeningHours;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** Public order TV: today's takeaway pickup numbers (and, when set, dine-in table names) only, never names, phones or items. */
class QueueController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(hash_equals((string) Setting::get('queue_display_token'), (string) $request->query('token')), 404);

        $all = Setting::get('queue_display_scope') === 'all';
        $orders = fn (array $status) => Order::whereIn('status', $status)
            ->whereHas('bill', fn ($q) => $q->whereDate('business_date', BusinessDay::date())
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', 'takeaway')->whereNotNull('pickup_number'))
                    ->when($all, fn ($q) => $q->orWhere(fn ($q) => $q->where('type', 'dine_in')->whereNotNull('table_id')))))
            ->with('bill.diningTable');
        // A takeaway shows its pickup number; a dine-in (scope "all") its table name.
        $label = fn (Order $o) => ['label' => $o->bill->type === 'takeaway' ? $o->bill->pickup_number : $o->bill->diningTable?->name, 'kind' => $o->bill->type === 'takeaway' ? 'takeaway' : 'table'];
        // Dedupe by kind + label, so table "5" and pickup 5 stay apart.
        $entries = fn ($orders) => $orders->map($label)->filter(fn ($e) => $e['label'] !== null)->unique(fn ($e) => $e['kind'].':'.$e['label'])->values();
        $numbers = fn (array $status) => fn () => $entries($orders($status)->orderBy('id')->get());
        // Ready: the newest first, so the number that just turned ready leads and gets the highlight for a minute.
        $ready = fn () => $orders(['ready'])->orderByDesc('ready_at')->orderByDesc('id')->get();
        $logo = Setting::get('logo_path');
        // Outside opening hours only the orders still waiting to be picked up stay on the TV.
        $open = OpeningHours::isOpen();
        // "Today" follows isOpen(), not the business day: after midnight the evening before still counts until closing.
        $today = in_array(OpeningHours::day()->dayOfWeekIso, Setting::get('open_days')) ? Setting::get('opens').' – '.Setting::get('closes') : null;

        return Inertia::render('queue/index', [
            'outlet' => ['name' => Setting::get('outlet_name'), 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
            'open' => ['now' => $open, 'today' => $today, 'next' => OpeningHours::nextOpening()],
            'preparing' => $open ? $numbers(['pending', 'cooking']) : [],
            'ready' => fn () => $entries($ready()),
            'just_ready' => $open ? fn () => (($o = $ready()->first(fn (Order $o) => $o->ready_at?->gt(now()->subMinute()))) ? $label($o) : null) : null,
            'now' => now()->toIso8601String(), // the server clock leads: the TV's date and time follow the outlet, not the screen
        ]);
    }
}
