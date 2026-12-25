<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\ItemRating;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ParameterValue;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Table;
use App\Services\Availability;
use App\Services\Bundles;
use App\Services\BusinessDay;
use App\Services\Customers;
use App\Services\MenuDiscounts;
use App\Services\ShiftService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** Cashier screen. Live props are closures so Echo-triggered partial reloads only recompute what they ask for. */
class PosController extends Controller
{
    private const ON_BILL = ['pending', 'cooking', 'ready', 'served', 'picked_up'];

    public function index(): Response
    {
        return Inertia::render('pos/index', [
            // This cashier's own hearts. Not live: the page keeps them itself after a toggle.
            'favourite_ids' => fn () => DB::table('menu_favourites')->where('user_id', request()->user()->id)->pluck('menu_item_id'),
            'categories' => fn () => MenuCategory::where('is_active', true)->orderBy('sort')
                ->with(['items' => fn ($q) => $q->whereNull('archived_at')->orderBy('sort')->orderBy('name')->with('optionGroups.choices')])->get()
                ->map(fn (MenuCategory $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'photo_url' => $c->photo_path ? Storage::disk('public')->url($c->photo_path) : null,
                    'items' => $c->items->map(fn (MenuItem $i) => [
                        ...$i->only('id', 'name', 'description', 'price', 'allow_notes'),
                        'photo_url' => $i->photo_path ? Storage::disk('public')->url($i->photo_path) : null,
                        'option_groups' => $i->optionGroups->map(fn ($g) => $g->only('id', 'name', 'min_select', 'max_select') + [
                            'choices' => $g->choices->where('is_active', true)->map(fn ($ch) => $ch->only('id', 'name', 'price_delta'))->values(),
                        ])->values(),
                    ])->values(),
                ])->values(),
            'ratings' => fn () => ItemRating::summary(), // one aggregate for every card
            'bundles' => fn () => Bundles::sellable('pos'),
            'promos' => fn () => MenuDiscounts::forMenu(), // live: a happy hour starts and ends while the page is open
            'qris_url' => fn () => ($q = Setting::get('qris_image_path')) ? Storage::disk('public')->url($q) : null,
            'shift_open' => fn () => ShiftService::current() !== null,
            'reject_reasons' => fn () => ParameterValue::options('reject_reason'),
            'mistake_reasons' => fn () => ParameterValue::options('mistake_reason'),
            'tables' => function () {
                // An open bill wins over one paid early that is still waiting on the kitchen.
                $open = Bill::holdingTable()->get(['table_id', 'status', 'guest_name', 'guest_phone'])->unique('table_id')->keyBy('table_id');

                return Table::where('is_active', true)->orderBy('name')->get(['id', 'name', 'area'])->map(fn (Table $t) => $t->only('id', 'name', 'area') + [
                    'guest' => $open[$t->id]?->guest_name ?? null,
                    'phone' => Customers::visiblePhone($open[$t->id]?->guest_phone ?? null, request()->user()),
                    'paid' => ($open[$t->id]?->status ?? null) === 'paid', // held by a bill paid early: a new order starts a new bill
                ]);
            },
            'sold_out_ids' => fn () => Availability::soldOutItemIds(),
            'disabled_choice_ids' => fn () => Availability::disabledChoiceIds(),
            'incoming' => fn () => Order::where('status', 'waiting')->where('source', 'qr')->oldest()
                ->with(['bill' => fn ($q) => $q->withCount(['orders as orders_on_bill' => fn ($o) => $o->whereIn('status', self::ON_BILL)])], 'bill.diningTable', 'lines.menuDiscount')
                ->get()->pipe(function ($incoming) {
                    // Phones with an accepted order, per bill; cashier orders have no phone, a waiting order is not on the bill yet.
                    $phones = Order::whereIn('bill_id', $incoming->pluck('bill_id'))->whereIn('status', self::ON_BILL)->whereNotNull('device_id')
                        ->get(['bill_id', 'device_id'])->groupBy('bill_id')->map->pluck('device_id');

                    return $incoming->map(fn (Order $o) => $this->card($o) + [
                        'new_table' => $o->bill->orders_on_bill === 0,
                        'bill_orders' => $o->bill->orders_on_bill,
                        'new_phone' => $o->device_id !== null && $phones->has($o->bill_id) && ! $phones[$o->bill_id]->containsStrict($o->device_id),
                    ]);
                }),
            // Dine-in bills with accepted orders, and cashier takeaways waiting for payment.
            'open_bills' => fn () => Bill::where('status', 'open')->oldest('id')
                ->whereHas('orders', $payable = fn ($q) => $q->where(fn ($q) => $q->whereIn('status', self::ON_BILL)->orWhere(fn ($q) => $q->where('status', 'waiting')->where('source', 'cashier'))))
                ->withCount(['orders as waiting_qr' => fn ($q) => $q->where('status', 'waiting')->where('source', 'qr')])
                ->with(['diningTable', 'payments', 'orders' => fn ($q) => $payable($q)->orderBy('id')->with('bill.diningTable', 'lines.menuDiscount')])->get()
                ->map(fn (Bill $b) => [
                    'id' => $b->id,
                    'type' => $b->type,
                    'table' => $b->diningTable?->name,
                    'table_id' => $b->table_id,
                    'guest_name' => $b->guest_name,
                    'opened_at' => $b->opened_at->toIso8601String(),
                    'waiting_qr' => $b->waiting_qr, // QR orders on this bill not accepted yet (they show in Incoming)
                    'orders' => $orders = $b->orders->map($this->card(...)),
                    'total' => $orders->sum('total'),
                    // A split bill the cashier can resume: who has paid so far.
                    'split' => $b->split_mode ? ['mode' => $b->split_mode, 'parts' => $b->split_parts, 'total' => $b->split_total,
                        'paid' => $b->payments->whereNull('refunded_at')->whereNotNull('guest_no')->map(fn (Payment $p) => ['payment_id' => $p->id, 'guest' => $p->guest_no, 'total' => $p->total, 'method' => DB::table('payment_methods')->where('id', $p->payment_method_id)->value('name'), 'name' => $p->guest_name])->values()] : null,
                ]),
            'rates' => fn () => ['tax' => (int) Setting::get('tax_rate'), 'service' => (int) Setting::get('service_rate'), 'rounding' => (int) Setting::get('rounding'), 'service_takeaway' => (bool) Setting::get('service_on_takeaway'), 'service_takeaway_orders' => (bool) Setting::get('service_on_takeaway_orders'), 'tax_included' => (bool) Setting::get('tax_included'), 'service_taxed' => (bool) Setting::get('service_taxed')],
            // Today's paid takeaways still in the kitchen or at the counter; each links to its receipt (cancel lives there).
            'takeaways' => fn () => Payment::whereNull('refunded_at')
                ->whereHas('bill', fn ($q) => $q->where('type', 'takeaway')->whereDate('business_date', BusinessDay::date())
                    ->whereHas('orders', fn ($o) => $o->whereIn('status', ['pending', 'cooking', 'ready'])))
                ->with(['bill.orders' => fn ($q) => $q->whereIn('status', ['pending', 'cooking', 'ready'])])->latest('id')->get()
                ->map(fn (Payment $p) => [
                    'payment_id' => $p->id,
                    'pickup_number' => $p->bill->pickup_number,
                    'guest_name' => $p->bill->guest_name,
                    'total' => $p->total,
                    'status' => $p->bill->orders->first()->status,
                ]),
            'ready' => fn () => Order::where('status', 'ready')->oldest('ready_at')->with('bill.diningTable', 'lines.menuDiscount')->get()->map($this->card(...)),
        ]);
    }

    private function card(Order $o): array
    {
        $lines = $o->lines->whereNull('voided_at')->values();

        return [
            ...$o->only('id', 'number', 'status', 'source'),
            'type' => $o->bill->type,
            'table' => $o->bill->diningTable?->name,
            'guest_name' => $o->bill->guest_name,
            'ordered_by' => $o->ordered_by ?? $o->bill->guest_name, // orders from before ordered_by existed
            'pickup_number' => $o->bill->pickup_number,
            'created_at' => $o->created_at->toIso8601String(),
            'lines' => $lines->map(fn (OrderLine $l) => [...$l->only('id', 'menu_item_id', 'payment_id', 'name', 'qty', 'unit_price', 'note', 'takeaway', 'bundle_group', 'bundle_name', 'bundle_units', 'discount_type', 'discount_value', 'discount_amount'), 'promo' => $l->menuDiscount?->name, 'options' => array_column($l->options, 'choice'), 'paid' => $l->payment_id !== null]),
            'total' => $lines->sum(fn (OrderLine $l) => $l->qty * $l->unit_price - $l->discount_amount),
        ];
    }
}
