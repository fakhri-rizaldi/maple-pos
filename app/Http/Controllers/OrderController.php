<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Staff order actions; every status and stock change happens in OrderService. */
class OrderController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'guest_phone' => ['nullable', 'string', 'regex:/^(\+62|08)\d{7,13}$/'],
        ]);
        // The service validates the rest and prices every line from the database.
        $order = OrderService::place([...$request->only('type', 'table_id', 'guest_name', 'guest_phone', 'lines', 'bundles'), 'hold' => $request->boolean('hold')], $request->user(), $request->input('idempotency_key'));
        Inertia::flash('bill_id', $order->bill_id); // the cashier's Pay opens the payment for this bill
        $order->status === 'pending' && Inertia::flash('kitchen_orders', [$order->id]); // this device may print its kitchen ticket

        return $this->done($order->status === 'pending' ? "Order {$order->number} sent to the kitchen" : "Order {$order->number} saved, waiting for payment");
    }

    public function accept(Request $request, Order $order): RedirectResponse
    {
        OrderService::accept($this->qr($order), $request->user());
        Inertia::flash('kitchen_orders', [$order->id]);

        return $this->done("Order {$order->number} sent to the kitchen");
    }

    /** What the kitchen ticket prints (lib/escpos.ts): no prices. For the cashier who just sent, accepted or paid the order. */
    public function ticket(Order $order): JsonResponse
    {
        $order->load('bill.diningTable', 'lines');

        return response()->json([
            ...$order->only('number'),
            'type' => $order->bill->type,
            'table' => $order->bill->diningTable?->name,
            'guest_name' => $order->bill->guest_name,
            'pickup_number' => $order->bill->pickup_number,
            'time' => now('Asia/Jakarta')->format('d M Y · H:i'),
            'paper_width' => (int) Setting::get('paper_width'),
            'lines' => $order->lines->whereNull('voided_at')->values()->map(fn ($l) => [...$l->only('name', 'qty', 'note', 'takeaway', 'bundle_group', 'bundle_name', 'bundle_units'), 'options' => array_column($l->options, 'choice')]),
        ]);
    }

    public function reject(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        OrderService::reject($this->qr($order), $request->user(), $data['reason']);

        return $this->done("Order {$order->number} rejected");
    }

    public function status(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', Rule::in(['cooking', 'ready', 'served', 'picked_up'])]]);
        abort_unless($request->user()->can(in_array($data['to'], ['served', 'picked_up'], true) ? 'pos.mark_served' : 'kitchen.update'), 403);
        OrderService::advance($order, $data['to'], $request->user());

        return $this->done("Order {$order->number} marked ".str_replace('_', ' ', $data['to']));
    }

    public function takeaway(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['line_ids' => ['required', 'array', 'min:1', 'max:50'], 'line_ids.*' => ['integer', 'distinct'], 'takeaway' => ['required', 'boolean']]);
        OrderService::setTakeaway($order, $data['line_ids'], $data['takeaway'], $request->user());

        return $this->done($data['takeaway'] ? 'Marked as takeaway' : 'Marked as dine-in');
    }

    public function void(Request $request, Order $order): RedirectResponse
    {
        // before_kitchen: the bill's remove/− on a line the kitchen has not started; no approver, refused if the kitchen got there first.
        $afterKitchen = ! $request->boolean('before_kitchen') && ! in_array($order->status, ['waiting', 'pending'], true);
        $data = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'line_ids.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'max:200'],
            'units' => ['nullable', 'integer', 'min:1'],
            'approver_username' => [Rule::requiredIf($afterKitchen), 'nullable', 'string'],
            'approver_pin' => [Rule::requiredIf($afterKitchen), 'nullable', 'digits:6'],
        ]);

        $approver = null;
        if ($afterKitchen) {
            // PIN first (counted and locked like sign in), then the permission: voidLines trusts the approver it gets.
            $approver = User::attemptPin($data['approver_username'], $data['approver_pin'], 'approver_pin', 'Approver PIN is incorrect', approver: true);
            abort_unless($approver->is_active && $approver->can('pos.approve_void'), 403, 'This user cannot approve voids');
        }
        OrderService::voidLines($order, $data['line_ids'], $data['reason'], $request->user(), $approver, $request->boolean('before_kitchen'), $data['units'] ?? null);

        return $this->done('Void saved');
    }

    /** Only guest QR orders wait for the cashier; a cashier takeaway waits for payment instead. */
    private function qr(Order $order): Order
    {
        if ($order->source !== 'qr') {
            throw ValidationException::withMessages(['order' => 'Only QR orders wait for acceptance']);
        }

        return $order;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
