<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use Inertia\Inertia;
use Inertia\Response;

/** Kitchen display: every order the kitchen still has to cook or hand over. Status changes use orders.status. */
class KitchenController extends Controller
{
    public function __invoke(): Response
    {
        $late = (int) Setting::get('kitchen_late_minutes');

        return Inertia::render('kitchen/index', [
            'late_minutes' => $late,
            'now' => now()->toIso8601String(), // the server clock leads: tickets and the clock agree with the outlet, not the tablet
            // A closure: the 10 s poll reloads only 'orders', so the dialog data costs nothing there.
            'waste' => fn () => auth()->user()->can('stock.waste') ? WasteController::dialogProps() : null,
            'shared' => fn () => auth()->user()->can('stock.replace_shared') ? Ingredient::whereNotNull('shared_batch_qty')->orderBy('name')->get(['id', 'name']) : [],
            'orders' => fn () => Order::whereIn('status', ['pending', 'cooking', 'ready'])->orderBy('accepted_at')->orderBy('id')
                ->with('bill.diningTable', 'lines')->get()
                ->map(fn (Order $o) => [
                    ...$o->only('id', 'number', 'status'),
                    'type' => $o->bill->type,
                    'table' => $o->bill->diningTable?->name,
                    'guest_name' => $o->bill->guest_name,
                    'pickup_number' => $o->bill->pickup_number,
                    // The clock starts when the order reached the kitchen (Pending).
                    'since' => ($o->accepted_at ?? $o->created_at)->toIso8601String(),
                    'late' => ($o->accepted_at ?? $o->created_at)->lt(now()->subMinutes($late)),
                    'lines' => $o->lines->whereNull('voided_at')->values()
                        ->map(fn (OrderLine $l) => [...$l->only('id', 'name', 'qty', 'note', 'takeaway', 'bundle_group', 'bundle_name', 'bundle_units'), 'options' => array_column($l->options, 'choice')]),
                ]),
        ]);
    }
}
