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
use App\Services\Bundles;
use App\Services\BusinessDay;
use App\Services\OpeningHours;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Anonymous guests: identity is the table token only; nothing here returns a phone number. */
class GuestOrderController extends Controller
{
    public function menu(string $token): Response
    {
        $table = $this->table($token);
        $soldOut = Availability::soldOutItemIds();
        $disabled = Availability::disabledChoiceIds();
        $categories = MenuCategory::where('is_active', true)->orderBy('sort')
            ->with(['items' => fn ($q) => $q->whereNull('archived_at')->where('show_in_qr', true)->orderBy('sort')->orderBy('name')->with('optionGroups.choices')])->get();

        return Inertia::render('guest/menu', [
            ...$this->outlet($table),
            'closed' => OpeningHours::isOpen() ? null : OpeningHours::closedMessage(),
            'bundles' => Bundles::sellable('qr'),
            'categories' => $categories->map(fn (MenuCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'items' => $c->items->map(fn (MenuItem $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'description' => $i->description,
                    'price' => $i->price,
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
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'guest_name' => ['required', 'string', 'max:40'],
            'guest_phone' => ['nullable', 'string', 'regex:/^(\+62|08)\d{7,13}$/'], // 9–15 digits
            'lines' => ['required_without:bundles', 'array', 'max:30'],
            'lines.*.menu_item_id' => ['required', 'integer', Rule::exists('menu_items', 'id')->where('show_in_qr', true)],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'lines.*.choice_ids' => ['array', 'max:20'],
            'lines.*.choice_ids.*' => ['integer', 'distinct'],
            'lines.*.note' => ['nullable', 'string', 'max:140'],
            'bundles' => ['required_without:lines', 'array', 'max:10'],
            'bundles.*.bundle_id' => ['required', 'integer', Rule::exists('bundles', 'id')->where('show_qr', true)],
            'bundles.*.qty' => ['required', 'integer', 'min:1', 'max:20'],
            'bundles.*.picks' => ['array'],
            'bundles.*.note' => ['nullable', 'string', 'max:140'],
        ]);

        // Only validated fields reach the service; prices and totals are computed there from the database.
        $order = OrderService::place([
            'type' => 'dine_in',
            'table_id' => $table->id,
            'guest_name' => $data['guest_name'],
            'guest_phone' => $data['guest_phone'] ?? null,
            'lines' => $data['lines'] ?? [],
            'bundles' => $data['bundles'] ?? [],
        ], null, $data['idempotency_key']);

        return to_route('guest.order', [$token, $order->id]);
    }

    public function show(string $token, Order $order): Response
    {
        $table = $this->table($token);
        abort_unless($order->bill->table_id === $table->id, 404);

        return Inertia::render('guest/status', [
            ...$this->outlet($table),
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status,
                'reject_reason' => $order->reject_reason,
                // The link to rate the food, once the bill is paid (a refund makes it 'cancelled'). Today's bills only: order ids can be guessed by anyone with the table's QR.
                'feedback_url' => $order->bill->status === 'paid' && $order->bill->business_date->toDateString() === BusinessDay::date()->toDateString() ? BillFeedback::forBill($order->bill)->url() : null,
                'lines' => $order->lines->whereNull('voided_at')->map(fn (OrderLine $l) => $l->only('name', 'qty', 'unit_price', 'options', 'note', 'bundle_group', 'bundle_name', 'bundle_units'))->values(),
            ],
        ]);
    }

    public function bill(string $token): JsonResponse
    {
        $table = $this->table($token);
        $bill = Bill::where('table_id', $table->id)->where('status', 'open')->first();
        $lines = $bill
            ? OrderLine::whereHas('order', fn ($q) => $q->where('bill_id', $bill->id)->whereNotIn('status', ['rejected', 'voided']))
                ->whereNull('voided_at')->orderBy('id')->get()
            : collect();

        return response()->json([
            'lines' => $lines->map(fn (OrderLine $l) => $l->only('name', 'qty', 'unit_price', 'options', 'note', 'bundle_group', 'bundle_name', 'bundle_units'))->values(),
            'total' => $lines->sum(fn (OrderLine $l) => $l->qty * $l->unit_price),
        ]);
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
