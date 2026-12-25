<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\BillMath;
use App\Services\BusinessDay;
use App\Services\Csv;
use App\Services\Customers;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only history of orders per business day. The actions in the detail panel call the existing
 * receipt, refund and void endpoints, so their rules (shift, approver PIN) are never repeated here.
 *
 * Status shown: refunded (a payment of the order was refunded) > voided (order voided or rejected) > open (a live
 * line is still unpaid) > completed.
 */
class OrderHistoryController extends Controller
{
    private const PER_PAGE = 8;

    private const PRESETS = ['today', 'yesterday', 'last7'];

    private const STATUSES = ['completed', 'open', 'voided', 'refunded'];

    private const REFUNDED = 'exists (select 1 from order_lines rl join payments rp on rp.id = rl.payment_id where rl.order_id = orders.id and rp.refunded_at is not null)';

    private const OPEN = 'exists (select 1 from order_lines ol where ol.order_id = orders.id and ol.voided_at is null and ol.payment_id is null)';

    /** Filters, range and the query they select (shared by the page and the CSV export). */
    private function resolve(Request $request): array
    {
        $filters = $request->validate([
            'date' => ['nullable', in_array($request->query('date'), self::PRESETS, true) ? Rule::in(self::PRESETS) : 'date_format:Y-m-d'], // a preset or one business day
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', ...self::STATUSES])],
            'method' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'order' => ['nullable', 'integer'], // deep link: show this order's day, find it and open its panel
        ]);
        $linked = isset($filters['order']) ? Order::with('bill:id,business_date')->find($filters['order']) : null;
        $filters = [
            'date' => $filters['date'] ?? $linked?->bill->business_date->toDateString() ?? 'today',
            'q' => trim($filters['q'] ?? $linked?->number ?? ''),
            'status' => $filters['status'] ?? 'all',
            'method' => isset($filters['method']) ? (int) $filters['method'] : null,
        ];

        $today = BusinessDay::date();
        $one = preg_match('/^\d{4}-/', $filters['date']) ? CarbonImmutable::parse($filters['date'], 'Asia/Jakarta') : null;
        [$from, $to] = match (true) {
            $filters['date'] === 'yesterday' => [$today->subDay(), $today->subDay()],
            $filters['date'] === 'last7' => [$today->subDays(6), $today],
            $filters['date'] !== 'today' => [$one, $one],
            default => [$today, $today],
        };
        $bills = Bill::whereBetween('business_date', [$from->toDateString(), $to->toDateString()])->select('id');
        $day = Order::whereIn('bill_id', $bills);

        $status = '(case when '.self::REFUNDED." then 'refunded' when orders.status in ('voided', 'rejected') then 'voided' when ".self::OPEN." then 'open' else 'completed' end)";
        $matching = (clone $day)
            ->when($filters['q'] !== '', function (Builder $q) use ($filters) {
                $like = '%'.addcslashes($filters['q'], '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('orders.number', 'ilike', $like)->orWhereHas('bill', fn (Builder $b) => $b
                    ->where('number', 'ilike', $like)->orWhere('guest_name', 'ilike', $like)->orWhereHas('diningTable', fn (Builder $t) => $t->where('name', 'ilike', $like))));
            })
            ->when($filters['method'], fn (Builder $q, int $m) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('order_lines as ml')->join('payments as mp', 'mp.id', '=', 'ml.payment_id')
                ->whereColumn('ml.order_id', 'orders.id')->where('mp.payment_method_id', $m)));

        return compact('filters', 'linked', 'today', 'from', 'to', 'bills', 'day', 'status', 'matching');
    }

    /** The orders to list: status tab applied, newest first. */
    private function listing(array $r): Builder
    {
        return (clone $r['matching'])->select('orders.*')->selectRaw("{$r['status']} as history_status")
            ->when($r['filters']['status'] !== 'all', fn (Builder $q) => $q->whereRaw("{$r['status']} = ?", [$r['filters']['status']]))
            ->latest('orders.created_at')->latest('orders.id');
    }

    public function __invoke(Request $request): Response
    {
        ['filters' => $filters, 'linked' => $linked, 'today' => $today, 'from' => $from, 'to' => $to, 'bills' => $bills, 'day' => $day, 'status' => $status, 'matching' => $matching] = $r = $this->resolve($request);

        $tabs = (clone $matching)->toBase()->selectRaw('count(*) as total')
            ->selectRaw(implode(', ', array_map(fn ($s) => "count(*) filter (where $status = '$s') as $s", self::STATUSES)))->first();

        $page = $this->listing($r)->paginate(self::PER_PAGE)->withQueryString();

        $context = $this->context($page->getCollection());
        $page->through(fn (Order $o) => $this->row($o, $context, $request->user(), $today));

        return Inertia::render('orders/index', [
            'orders' => $page,
            'filters' => $filters,
            'open_order' => $linked?->id,
            'tabs' => ['all' => (int) $tabs->total] + array_map(fn ($s) => (int) $tabs->$s, array_combine(self::STATUSES, self::STATUSES)),
            'summary' => $this->summary($day, $bills),
            'methods' => DB::table('payment_methods')->where('is_active', true)->orderBy('id')->get(['id', 'name']),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    /** CSV of every order matching the current filters (no customer phone). */
    public function export(Request $request): StreamedResponse
    {
        $r = $this->resolve($request);
        $user = $request->user();

        return Csv::download("order-history-{$r['from']->toDateString()}_{$r['to']->toDateString()}.csv", function (callable $write) use ($r, $user) {
            $write(['Order', 'Bill', 'Business date', 'Time', 'Type', 'Table / pickup', 'Customer', 'Items', 'Status', 'Payment method', 'Total (Rp)']);
            $this->listing($r)->chunkByIdDesc(200, function (Collection $orders) use ($r, $user, $write) {
                $ctx = $this->context($orders);
                foreach ($orders as $o) {
                    $row = $this->row($o, $ctx, $user, $r['today']);
                    $write([$row['number'], $row['bill_number'], $o->bill->business_date->toDateString(), $o->created_at->setTimezone('Asia/Jakarta')->format('H:i'),
                        $o->bill->type === 'dine_in' ? 'Dine in' : 'Takeaway', $o->bill->type === 'dine_in' ? $o->bill->diningTable?->name : $o->bill->pickup_number,
                        $row['customer'], $row['items'], $row['status'], $row['method'], $row['total']]);
                }
            }, 'orders.id', 'id');
        });
    }

    /** The four cards for the whole selected range, whatever the table filters say. */
    private function summary(Builder $day, Builder $bills): array
    {
        $count = (clone $day)->toBase()->join('bills', 'bills.id', '=', 'orders.bill_id')
            ->selectRaw("count(*) as total, count(*) filter (where bills.type = 'dine_in') as dine_in, count(*) filter (where bills.type = 'takeaway') as takeaway")->first();
        $paid = Payment::whereIn('bill_id', $bills)->selectRaw('coalesce(sum(total) filter (where refunded_at is null), 0) as gross, count(*) filter (where refunded_at is not null) as refunds, coalesce(sum(total) filter (where refunded_at is not null), 0) as refunded')->first();
        // Voids: lines voided on orders that were not refunded (a refund shows in its own card). Waste: the void wrote off stock.
        $void = OrderLine::whereIn('order_id', (clone $day)->select('orders.id'))->whereNotNull('voided_at')
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('payments')->whereColumn('payments.id', 'order_lines.payment_id')->whereNotNull('payments.refunded_at'))
            ->selectRaw('count(distinct order_id) as orders, coalesce(sum(qty * unit_price - discount_amount), 0) as amount')
            ->selectRaw("count(distinct order_id) filter (where exists (select 1 from stock_movements sm where sm.type = 'waste_void' and sm.reference_type = ? and sm.reference_id = order_lines.id)) as waste", [(new OrderLine)->getMorphClass()])->first();

        return [
            'orders' => (int) $count->total, 'dine_in' => (int) $count->dine_in, 'takeaway' => (int) $count->takeaway,
            'gross' => (int) $paid->gross,
            'voids' => (int) $void->orders, 'void_amount' => (int) $void->amount, 'void_waste' => (int) $void->waste,
            'refunds' => (int) $paid->refunds, 'refund_amount' => (int) $paid->refunded,
        ];
    }

    /** Everything the rows of this page need, loaded in a fixed number of queries. */
    private function context(Collection $orders): array
    {
        $orders->load('bill.diningTable', 'bill.payments', 'bill.orders.lines');
        $lines = $orders->flatMap(fn (Order $o) => $o->bill->orders->flatMap->lines);
        $payments = Payment::whereIn('id', $lines->pluck('payment_id')->filter()->unique())->get()->keyBy('id');
        $ids = $orders->pluck('created_by')->merge($orders->pluck('accepted_by'))->merge($lines->pluck('voided_by'))->merge($lines->pluck('void_approved_by'))
            ->merge($payments->pluck('user_id'))->merge($payments->pluck('refunded_by'))->filter()->unique();

        return [
            'payments' => $payments,
            'users' => User::whereIn('id', $ids)->pluck('name', 'id'),
            'methods' => DB::table('payment_methods')->pluck('name', 'id'),
            'rates' => ['tax' => (int) Setting::get('tax_rate'), 'service' => (int) Setting::get('service_rate'), 'rounding' => (int) Setting::get('rounding'), 'service_takeaway' => (bool) Setting::get('service_on_takeaway'), 'service_takeaway_orders' => (bool) Setting::get('service_on_takeaway_orders'), 'tax_included' => (bool) Setting::get('tax_included'), 'service_taxed' => (bool) Setting::get('service_taxed')],
        ];
    }

    private function row(Order $row, array $ctx, User $user, CarbonInterface $today): array
    {
        $bill = $row->bill;
        $order = $bill->orders->firstWhere('id', $row->id); // same order, with its lines
        $status = $row->history_status;
        $lines = $order->lines;
        $paymentList = $lines->pluck('payment_id')->filter()->unique()->map(fn ($id) => $ctx['payments'][$id])->values();
        $name = fn (?int $id) => $id ? ($ctx['users'][$id] ?? null) : null;
        $quote = fn (Collection $l, array $r = []) => BillMath::quote($l->map(fn (OrderLine $x) => ['amount' => $x->qty * $x->unit_price, 'discount' => (int) $x->discount_amount, 'takeaway' => (bool) ($x->takeaway ?? false)])->all(), null, 0, ($r += $ctx['rates'])['tax'], $bill->type === 'takeaway' && ! $r['service_takeaway_orders'] ? 0 : $r['service'], $r['rounding'], $r['service_takeaway'], $r['tax_included'], $r['service_taxed']);
        // A paid order is priced as its payments were (tax mode and rate stored on them), not at today's settings, while they all share one; a pre-R16 payment has no rate: today's.
        $modes = $paymentList->map(fn (Payment $p) => ['tax_included' => (bool) $p->tax_included, 'service_taxed' => (bool) $p->service_taxed, 'tax' => $p->tax_rate ?? $ctx['rates']['tax']])->unique(fn ($m) => json_encode($m));
        $paidRates = $status !== 'open' && $modes->count() === 1 ? $modes->first() : [];

        // Own figures: the stored payment when it paid this order alone, else priced from the order's lines.
        $only = $bill->split_mode !== 'equal' && $paymentList->count() === 1 && $bill->orders->flatMap->lines->where('payment_id', $paymentList[0]->id)->every(fn (OrderLine $l) => $l->order_id === $order->id) ? $paymentList[0] : null;
        $basis = in_array($status, ['voided', 'refunded'], true) ? $lines : $lines->whereNull('voided_at');
        $money = $only
            ? ['subtotal' => $only->subtotal, 'discount' => $only->bill_discount_amount, 'service' => $only->service, 'tax' => $only->tax, 'rounding' => $only->rounding, 'total' => $only->total]
            : ($status === 'voided'
                ? ['subtotal' => $sum = $lines->sum(fn ($l) => $l->qty * $l->unit_price - $l->discount_amount), 'discount' => 0, 'service' => 0, 'tax' => 0, 'rounding' => 0, 'total' => $sum]
                : ['discount' => 0] + $quote($basis, $paidRates));
        $priced = $paidRates + $ctx['rates'];
        [$taxRate, $included] = $only ? [$only->tax_rate ?? $ctx['rates']['tax'], $only->tax_included] : [$priced['tax'], $status !== 'voided' && $priced['tax_included']];
        // The list shows what is still due for an open order: its whole bill's unpaid lines.
        $total = match (true) {
            // An equal split keeps its lines unpaid until the last share, so the unpaid lines would show the whole bill: show what the shares left.
            $status === 'open' && $bill->split_mode === 'equal' => $bill->split_total - $bill->payments->whereNull('refunded_at')->sum('total'),
            $status === 'open' => $quote($bill->orders->whereNotIn('status', ['voided', 'rejected'])->flatMap->lines->whereNull('voided_at')->whereNull('payment_id'))['total'],
            default => $money['total'],
        };
        $methods = $paymentList->map(fn (Payment $p) => $ctx['methods'][$p->payment_method_id])->unique()->implode(', ');

        $hm = fn (CarbonInterface $t) => $t->setTimezone('Asia/Jakarta')->format('H:i');
        $day = $bill->business_date->isSameDay($today) ? 'Today' : ($bill->business_date->isSameDay($today->subDay()) ? 'Yesterday' : $bill->business_date->format('j M'));
        $where = $bill->type === 'dine_in' ? 'Dine in · '.$bill->diningTable?->name : trim('Takeaway · '.$bill->pickup_number, ' ·');

        return [
            'id' => $row->id,
            'number' => $row->number,
            'bill_number' => $bill->number,
            'time' => "$day, ".$hm($row->created_at),
            'where' => $where,
            'customer' => $bill->guest_name,
            'phone' => Customers::visiblePhone($bill->guest_phone, request()->user()),
            'items' => (int) $lines->sum('qty'),
            'total' => $total,
            'method' => $methods ?: null,
            'status' => $status,
            'detail' => [
                'timeline' => $this->timeline($order, $bill, $paymentList, $status, $name, $hm, $ctx['methods']),
                'lines' => $lines->map(fn (OrderLine $l) => $l->only('bundle_group', 'bundle_name', 'bundle_units') + [
                    'id' => $l->id, 'qty' => $l->qty, 'name' => $l->name, 'options' => array_column($l->options, 'choice'), 'unit_price' => $l->unit_price,
                    'total' => $l->qty * $l->unit_price - $l->discount_amount, 'voided' => $l->voided_at !== null, 'paid' => $l->payment_id !== null,
                ])->values(),
                // With tax included, service_tax is the PPN on the service: the only tax added to the total (BillMath::addedTax).
                'money' => $money + ['tax_rate' => $taxRate, 'tax_included' => $included, 'service_tax' => $included ? BillMath::addedTax(['bill_discount' => $money['discount']] + $money) : 0],
                'payments' => $paymentList->map(fn (Payment $p) => [
                    'id' => $p->id, 'guest' => $p->guest_name, 'method' => $ctx['methods'][$p->payment_method_id], 'total' => $p->total, 'received' => $p->received, 'change' => $p->change,
                    'at' => $hm($p->created_at), 'by' => $name($p->user_id), 'refunded' => $p->refunded_at !== null,
                ]),
                'actions' => $this->actions($order, $bill, $paymentList, $status, $user),
            ],
        ];
    }

    /** Steps from timestamps that already exist, oldest first, plus a current step while the bill waits for payment. */
    private function timeline(Order $order, Bill $bill, Collection $payments, string $status, callable $name, callable $hm, Collection $methods): array
    {
        $qr = $order->source === 'qr';
        $step = fn (?CarbonInterface $at, string $label, ?string $by = null, ?string $extra = null) => $at ? ['at' => $at, 'label' => $label,
            'meta' => implode(' · ', array_filter([$hm($at), $by, $extra])), 'state' => 'done'] : null;
        $voided = $order->lines->whereNotNull('voided_at')->sortByDesc('voided_at')->first();

        $steps = array_filter([
            $step($order->created_at, $qr ? 'Sent from the table QR' : 'Order placed', $qr ? $bill->guest_name.' (guest)' : $name($order->created_by)),
            $qr || $bill->type === 'takeaway' ? $step($order->accepted_at, $qr ? 'Accepted' : 'Sent to the kitchen', $qr ? 'by '.$name($order->accepted_by) : null) : null,
            $step($order->cooking_at, 'Cooking', 'Kitchen'),
            $step($order->ready_at, 'Ready', 'Kitchen'),
            $step($order->done_at, $bill->type === 'dine_in' ? 'Served' : 'Picked up'),
            ...$payments->map(fn (Payment $p) => $step($p->created_at, 'Paid', 'by '.$name($p->user_id), $methods[$p->payment_method_id]))->all(),
            ...$payments->whereNotNull('refunded_at')->map(fn (Payment $p) => $step($p->refunded_at, 'Refunded', 'by '.$name($p->refunded_by), $p->refund_reason))->all(),
            $order->status === 'rejected' ? $step($order->updated_at, 'Rejected', null, $order->reject_reason) : null,
            $voided && $status !== 'refunded' ? $step($voided->voided_at, str_starts_with((string) $voided->void_reason, OrderService::MISTAKE) ? 'Wasted' : 'Voided', 'by '.$name($voided->voided_by), trim($voided->void_reason.($voided->void_approved_by ? ' · approved by '.$name($voided->void_approved_by) : ''), ' ·')) : null,
        ]);
        usort($steps, fn ($a, $b) => $a['at'] <=> $b['at']);
        $steps = array_map(fn ($s) => ['label' => $s['label'], 'meta' => $s['meta'], 'state' => in_array($s['label'], ['Voided', 'Wasted', 'Rejected', 'Refunded'], true) ? 'voided' : 'done'], $steps);

        if ($status === 'open') {
            $others = $bill->orders->whereNotIn('status', ['voided', 'rejected'])->count();
            $steps[] = ['label' => 'Open bill', 'state' => 'current', 'meta' => 'waiting for payment'.($bill->type === 'dine_in' ? " · $others ".($others === 1 ? 'order' : 'orders')." on {$bill->diningTable?->name}" : '')];
        }

        return $steps;
    }

    /** Only what this user may do to this order now; the endpoints check the same rules again. Void only before the kitchen starts. */
    private function actions(Order $order, Bill $bill, Collection $payments, string $status, User $user): array
    {
        $first = $payments->first();
        $partlyPaid = $order->lines->whereNotNull('payment_id')->pluck('bundle_group')->filter();
        $voidable = $order->lines->whereNull('voided_at')->whereNull('payment_id')->reject(fn (OrderLine $l) => $partlyPaid->contains($l->bundle_group)); // a bundle is voided as a whole or not at all
        $canVoid = $user->can('pos.void_before_kitchen') && in_array($order->status, ['waiting', 'pending'], true) && $voidable->isNotEmpty();
        // Same rule as ReceiptController's can_cancel and PaymentService::cancelTakeaway.
        $canRefund = $user->can('pos.order') && $first && $bill->type === 'takeaway' && $first->refunded_at === null && $bill->status === 'paid'
            && $bill->orders->whereNotIn('status', ['rejected', 'voided'])->every(fn (Order $o) => $o->status === 'pending');

        return [
            'reprint' => $first && $user->can('pos.order') ? route('payments.receipt', $first, absolute: false) : null,
            'refund' => $canRefund ? ['payment_id' => $first->id, 'total' => $first->total, 'pickup_number' => $bill->pickup_number, 'is_cash' => (bool) DB::table('payment_methods')->where('id', $first->payment_method_id)->value('is_cash')] : null,
            'void' => $canVoid ? [
                'status' => ucfirst(str_replace('_', ' ', $order->status)),
                'lines' => $voidable->map(fn (OrderLine $l) => $l->only('bundle_group', 'bundle_name', 'bundle_units') + ['id' => $l->id, 'qty' => $l->qty, 'name' => $l->name, 'amount' => $l->qty * $l->unit_price - $l->discount_amount])->values(),
            ] : null,
            'go_to_bill' => $status === 'open' && $user->can('pos.order') ? '/pos' : null,
        ];
    }
}
