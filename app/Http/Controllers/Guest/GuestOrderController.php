<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\BillFeedback;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\Table;
use App\Services\Availability;
use App\Services\Banner;
use App\Services\Bundles;
use App\Services\Customers;
use App\Services\BusinessDay;
use App\Services\MenuDiscounts;
use App\Services\OpeningHours;
use App\Services\OrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Anonymous guests: identity is the table token only; nothing here returns a phone number. */
class GuestOrderController extends Controller
{
    /** Long-lived, encrypted cookie naming this phone, so "My orders" lists only what was ordered from it. */
    private const DEVICE = 'maple_guest_device';

    public function menu(Request $request, string $token): Response
    {
        $table = $this->table($token);
        $soldOut = Availability::soldOutItemIds();
        $disabled = Availability::disabledChoiceIds();
        $categories = MenuCategory::where('is_active', true)->orderBy('sort')
            ->with(['items' => fn ($q) => $q->whereNull('archived_at')->where('show_in_qr', true)->orderBy('sort')->orderBy('name')->with('optionGroups.choices')])->get();

        $promos = MenuDiscounts::forMenu();
        $bundles = Bundles::sellable('qr');

        $device = $this->device($request);
        $bill = $this->openBill($table);
        $mine = $bill?->orders()->where('device_id', $device)->exists();

        return Inertia::render('guest/menu', [
            ...$this->outlet($table),
            'closed' => OpeningHours::isOpen() ? null : OpeningHours::closedMessage(),
            'my_orders' => $this->myOrders($table, $device),
            'prices_include_tax' => (bool) Setting::get('tax_included'), // the My orders note: menu prices hold the tax or not
            // Locked to the bill's guest only on the phone that already ordered on it (phone masked); another phone just sees whose bill it joins.
            'seated' => $bill && $mine ? ['name' => $bill->guest_name, 'phone_masked' => Customers::mask($bill->guest_phone)] : null,
            'joining' => $bill && ! $mine ? ['name' => $bill->guest_name] : null,
            'bundles' => $bundles,
            'banner' => Banner::forGuest($categories->filter(fn ($c) => $c->items->isNotEmpty())->mapWithKeys(fn ($c) => [$c->id => $c->items->pluck('id')->all()])->all(), collect($bundles)->where('sold_out', false)->pluck('id')->all()),
            'categories' => $categories->map(fn (MenuCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $c->items->map(fn (MenuItem $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'description' => $i->description,
                    'price' => $i->price,
                    'promos' => $promos[$i->id] ?? [],
                    'photo_url' => $i->photo_path ? Storage::disk('public')->url($i->photo_path) : null,
                    'allow_notes' => $i->allow_notes,
                    'sold_out' => in_array($i->id, $soldOut, true),
                    'option_groups' => $i->optionGroups->map(fn ($g) => $g->only('id', 'name', 'min_select', 'max_select') + [
                        'choices' => $g->choices->map(fn ($ch) => $ch->only('id', 'name', 'price_delta') + ['disabled' => in_array($ch->id, $disabled, true)])->values(),
                    ])->values(),
                ])->values(),
            ])->filter(fn ($c) => $c['items']->isNotEmpty())->values(),
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $table = $this->table($token);
        OpeningHours::isOpen() || throw ValidationException::withMessages(['closed' => OpeningHours::closedMessage()]);
        // Sizes first: the per-element rules below query the database, so an oversized list must be refused before they run.
        $request->validate(['lines' => ['array', 'max:30'], 'bundles' => ['array', 'max:10']]);
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'guest_name' => ['required', 'string', 'max:40'],
            'guest_phone' => ['nullable', 'string', 'regex:/^(\+62|08)\d{7,13}$/'], // 9–15 digits
            'lines' => ['required_without:bundles', 'array', 'max:30'],
            'lines.*.menu_item_id' => ['required', 'integer', Rule::exists('menu_items', 'id')->where('show_in_qr', true)],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            // Per line: Laravel's `distinct` on lines.*.choice_ids.* compares across ALL lines, so two lines with the same option were refused.
            'lines.*.choice_ids' => ['array', 'max:20', fn (string $a, mixed $v, \Closure $fail) => ! is_array($v) || count($v) === count(array_unique($v)) || $fail('An option was picked twice for one item.')],
            'lines.*.choice_ids.*' => ['integer'],
            'lines.*.note' => ['nullable', 'string', 'max:140'],
            'bundles' => ['required_without:lines', 'array', 'max:10'],
            'bundles.*.bundle_id' => ['required', 'integer', Rule::exists('bundles', 'id')->where('show_qr', true)],
            'bundles.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'bundles.*.picks' => ['array', 'max:20'],
            'bundles.*.note' => ['nullable', 'string', 'max:140'],
            'lines.*.takeaway' => ['boolean'],
            'bundles.*.takeaway' => ['boolean'],
        ]);

        // A phone whose own visit at this table is over (its bill paid or closed today) cannot add to the next guest's open bill.
        // shortcut: the phone is known by its cookie; a cleared cookie looks like a new guest, and the cashier's accept is then the guard.
        $device = $this->device($request);
        $open = Bill::where('table_id', $table->id)->where('status', 'open')->first();
        $left = fn () => Order::where('device_id', $device)->whereHas('bill', fn ($q) => $q->where('table_id', $table->id)->where('status', '!=', 'open')->whereDate('business_date', BusinessDay::date()))->exists();
        if ($open && ! $open->orders()->where('device_id', $device)->exists() && $left()) {
            throw ValidationException::withMessages(['table' => 'This table has new guests. Please ask the cashier.']);
        }

        // Only validated fields reach the service; prices and totals are computed there from the database.
        $order = OrderService::place([
            'type' => 'dine_in',
            'table_id' => $table->id,
            'guest_name' => $data['guest_name'],
            'guest_phone' => $data['guest_phone'] ?? null,
            'device_id' => $device,
            'lines' => $data['lines'] ?? [],
            'bundles' => $data['bundles'] ?? [],
        ], null, $data['idempotency_key']);

        return to_route('guest.order', [$token, $order->id]);
    }

    public function show(Request $request, string $token, Order $order): Response
    {
        $table = $this->table($token);
        // Only the phone that placed it, and only today: anyone with the table's QR can guess order ids.
        abort_unless($order->bill->table_id === $table->id && $order->device_id !== null && hash_equals($order->device_id, $this->device($request))
            && $order->bill->business_date->toDateString() === BusinessDay::date()->toDateString(), 404);

        return Inertia::render('guest/status', [
            ...$this->outlet($table),
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status,
                'reject_reason' => $order->reject_reason,
                // The link to rate the food, once the bill is paid (a refund makes it 'cancelled'); this page is the ordering phone's only.
                'feedback_url' => $order->bill->status === 'paid' ? BillFeedback::forBill($order->bill)->url() : null,
                // Paid or cancelled: this guest's visit is over, so the page stops offering "Order more".
                'bill_closed' => $order->bill->status !== 'open',
                'lines' => $order->lines->whereNull('voided_at')->map(fn (OrderLine $l) => $l->only('name', 'qty', 'unit_price', 'discount_amount', 'options', 'note', 'bundle_group', 'bundle_name', 'bundle_units'))->values(),
            ],
            'my_orders' => $this->myOrders($table, $this->device($request)),
            'prices_include_tax' => (bool) Setting::get('tax_included'),
        ]);
    }

    /** This phone's orders at this table today. Never the table's bill: anyone with the table's QR can order on it. */
    private function myOrders(Table $table, string $device): array
    {
        return Order::where('device_id', $device)->whereNotIn('status', ['rejected', 'voided'])
            ->whereHas('bill', fn ($q) => $q->where('table_id', $table->id)->whereDate('business_date', BusinessDay::date()))
            ->with(['lines' => fn ($q) => $q->whereNull('voided_at')->orderBy('id')])->orderBy('id')->get()
            ->map(fn (Order $o) => [
                ...$o->only('id', 'number', 'status'),
                'created_at' => $o->created_at->toIso8601String(),
                'lines' => $o->lines->map(fn (OrderLine $l) => $l->only('name', 'qty', 'unit_price', 'discount_amount', 'options', 'note', 'takeaway', 'bundle_group', 'bundle_name', 'bundle_units'))->values(),
                'total' => $o->lines->sum(fn (OrderLine $l) => $l->qty * $l->unit_price - $l->discount_amount),
            ])->all();
    }

    private function openBill(Table $table): ?Bill
    {
        return Bill::where('table_id', $table->id)->where('status', 'open')->first();
    }

    private function device(Request $request): string
    {
        $id = $request->cookie(self::DEVICE);
        if (! is_string($id) || $id === '') {
            $id = Str::uuid()->toString();
            Cookie::queue(self::DEVICE, $id, 60 * 24 * 365);
        }

        return $id;
    }

    private function table(string $token): Table
    {
        return Table::where('qr_token', $token)->where('is_active', true)->firstOrFail();
    }

    private function outlet(Table $table): array
    {
        $logo = Setting::get('logo_path');

        return [
            'table' => ['name' => $table->name],
            'outlet' => ['name' => Setting::get('outlet_name'), 'logo_url' => $logo ? Storage::disk('public')->url($logo) : null],
        ];
    }
}
