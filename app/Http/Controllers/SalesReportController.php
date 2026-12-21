<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\BusinessDay;
use App\Services\Csv;
use App\Services\OpeningHours;
use App\Services\SalesFigures;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sales figures straight from the stored payment rows (never from menu prices), for a business-day range and the previous range of equal length.
 * Route middleware: can:reports.sales. Each payment row counts once, so split bills add up without double counting.
 */
class SalesReportController extends Controller
{
    /** The validated range and the business days it covers (shared by the page and the CSV export). */
    private function span(Request $request): array
    {
        $q = $request->validate([
            'range' => ['nullable', Rule::in(['today', 'week', 'month', 'custom'])],
            'from' => ['required_if:range,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:range,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $range = $q['range'] ?? 'month';
        $today = BusinessDay::date();
        [$from, $to] = match ($range) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(), $today],
            'custom' => [CarbonImmutable::parse($q['from'], 'Asia/Jakarta'), CarbonImmutable::parse($q['to'], 'Asia/Jakarta')],
            default => [$today->startOfMonth(), $today],
        };
        $days = (int) $from->diffInDays($to) + 1;
        if ($days > 366) {
            throw ValidationException::withMessages(['to' => 'A range is at most 1 year']);
        }

        return [$range, $today, $from, $to, $days];
    }

    public function __invoke(Request $request): Response
    {
        [$range, $today, $from, $to, $days] = $this->span($request);
        $pTo = $from->subDay();
        $pFrom = $pTo->subDays($days - 1);

        $cur = SalesFigures::window($from, $to);
        $prev = SalesFigures::window($pFrom, $pTo);
        $a = SalesFigures::figures($cur);
        $b = SalesFigures::figures($prev);
        $pct = fn (int $c, int $p) => $p === 0 ? null : round(($c - $p) / $p * 100, 1);
        $avg = fn (array $f) => $f['orders'] ? intdiv($f['net'], $f['orders']) : 0;
        $kpi = fn (string $k) => ['value' => $a[$k], 'change_pct' => $pct($a[$k], $b[$k])];
        $portions = $this->portions($cur);

        return Inertia::render('reports/sales', [
            'today' => $today->toDateString(),
            'filters' => ['range' => $range, 'from' => $from->toDateString(), 'to' => $to->toDateString()],
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
            'previous' => ['from' => $pFrom->toDateString(), 'to' => $pTo->toDateString()],
            'kpis' => [
                'gross' => $kpi('gross'),
                'net' => $kpi('net'),
                'orders' => $kpi('orders'),
                'portions' => ['value' => $portions, 'change_pct' => $pct($portions, $this->portions($prev))],
                'average' => ['value' => $avg($a), 'change_pct' => $pct($avg($a), $avg($b))],
                'refunds' => ['value' => $a['refunds'], 'count' => $a['refund_count']],
                'dine_in' => $a['dine_in'],
                'takeaway' => $a['takeaway'],
            ],
            'breakdown' => array_intersect_key($a, array_flip(['gross', 'discounts', 'promo_discounts', 'service', 'tax', 'rounding', 'total', 'refunds', 'net'])),
            'methods' => $this->methods($cur),
            'chart' => $this->chart($from, $to, $pFrom, $days === 1),
            'bundles' => $this->bundles($cur),
            'promos' => $this->promos($cur),
            'top_items' => ['qty' => $this->topItems($cur, 'qty'), 'revenue' => $this->topItems($cur, 'revenue')],
        ]);
    }

    /** CSV with sections (summary, by day, by hour, top items, bundles) for the current range. */
    public function export(Request $request): StreamedResponse
    {
        [, , $from, $to, $days] = $this->span($request);
        $pFrom = $from->subDays($days);
        $cur = SalesFigures::window($from, $to);
        $f = SalesFigures::figures($cur);
        $summary = ['Gross sales' => $f['gross'], 'Discounts' => $f['discounts'], ...($f['promo_discounts'] ? ['Promo discounts' => $f['promo_discounts']] : []), 'Service' => $f['service'], 'Tax' => $f['tax'], 'Rounding' => $f['rounding'], 'Total' => $f['total'],
            'Refunds' => $f['refunds'], 'Net sales' => $f['net'], 'Orders' => $f['orders'], 'Portions sold' => $this->portions($cur), 'Dine in orders' => $f['dine_in'], 'Takeaway orders' => $f['takeaway']];

        return Csv::download("sales-report-{$from->toDateString()}_{$to->toDateString()}.csv", function (callable $write) use ($from, $to, $pFrom, $cur, $summary, $days) {
            $write(['Summary', "{$from->toDateString()} to {$to->toDateString()}"]);
            $write(['Metric', 'Value (Rp or count)']);
            foreach ($summary as $k => $v) {
                $write([$k, $v]);
            }
            $write([]);
            $write(['By day']);
            $write(['Date', 'Net sales (Rp)']);
            foreach ($this->chart($from, $to, $pFrom, false) as $d) {
                $write([$d['date'], $d['net']]);
            }
            $write([]);
            $write([$days > 1 ? 'By hour (all days combined)' : 'By hour']);
            $write(['Hour', 'Net sales (Rp)']);
            foreach ($this->chart($from, $to, $pFrom, true) as $h) {
                $write([$h['label'], $h['net']]);
            }
            foreach (['qty' => 'Top items by quantity', 'revenue' => 'Top items by revenue'] as $by => $title) {
                $write([]);
                $write([$title]);
                $write(['Item', 'Quantity', 'Revenue (Rp)']);
                foreach ($this->topItems($cur, $by) as $i) {
                    $write([$i['name'], $i['qty'], $i['revenue']]);
                }
            }
            $write([]);
            $write(['Bundles']);
            $write(['Bundle', 'Quantity', 'Revenue (Rp)']);
            foreach ($this->bundles($cur) as $b) {
                $write([$b['name'], $b['qty'], $b['revenue']]);
            }
            if ($promos = $this->promos($cur)) {
                $write([]);
                $write(['Promos']);
                $write(['Promo', 'Items', 'Discount (Rp)']);
                foreach ($promos as $p) {
                    $write([$p['name'], $p['qty'], $p['discount']]);
                }
            }
        });
    }

    /** Payments by method (generic: whatever methods exist), biggest first. */
    private function methods(array $w): array
    {
        $rows = DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->where('payments.created_at', '>=', $w[0])->where('payments.created_at', '<', $w[1])
            ->groupBy('payment_methods.name')->orderByRaw('sum(payments.total) desc')->selectRaw('payment_methods.name, sum(payments.total) as total')->get();
        $sum = max(1, (int) $rows->sum('total'));

        return $rows->map(fn ($m) => ['name' => $m->name, 'total' => (int) $m->total, 'share' => (int) round($m->total / $sum * 100)])->all();
    }

    /** Net sales per business hour (one day) or per business day, with the previous range aligned bucket by bucket. Aggregated in SQL. */
    private function chart(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $pFrom, bool $hourly): array
    {
        [$h, $m] = array_map('intval', explode(':', Setting::get('business_day_start')));
        $shift = sprintf('%d minutes', $h * 60 + $m);
        // Hours are the shop clock; they are listed in trading order (04, 05 ... 23, 00 ... 03).
        $key = $hourly ? '(extract(hour from %s)::int)' : "((%s - interval '$shift')::date)";
        $series = function (CarbonImmutable $f, CarbonImmutable $t) use ($key): array {
            $w = SalesFigures::window($f, $t);
            $bucket = fn (string $col) => sprintf($key, $col);
            $sales = DB::table('payments')->where('created_at', '>=', $w[0])->where('created_at', '<', $w[1])->groupByRaw($bucket('created_at'))->selectRaw($bucket('created_at').' as b, sum(total) as t')->pluck('t', 'b');
            $refunds = DB::table('payments')->where('refunded_at', '>=', $w[0])->where('refunded_at', '<', $w[1])->groupByRaw($bucket('refunded_at'))->selectRaw($bucket('refunded_at').' as b, sum(total) as t')->pluck('t', 'b');

            return $sales->keys()->merge($refunds->keys())->unique()->mapWithKeys(fn ($b) => [(string) $b => (int) ($sales[$b] ?? 0) - (int) ($refunds[$b] ?? 0)])->all();
        };
        $cur = $series($from, $to);
        $prev = $series($pFrom, $pFrom->addDays((int) $from->diffInDays($to)));

        if ($hourly) {
            $hours = collect(OpeningHours::hours(array_map('intval', array_keys($cur + $prev)))); // every opening hour, sales or not

            return $hours->map(fn ($x) => ['label' => sprintf('%02d:00', $x), 'net' => $cur[$x] ?? 0, 'prev' => $prev[$x] ?? 0,
                'date' => $from->format('j M Y').sprintf(' %02d:00', $x), 'prev_date' => $pFrom->format('j M Y').sprintf(' %02d:00', $x)])->all();
        }

        return collect(range(0, (int) $from->diffInDays($to)))->map(fn ($i) => [
            'label' => $from->addDays($i)->format('j M'), 'date' => $from->addDays($i)->format('j M Y'), 'prev_date' => $pFrom->addDays($i)->format('j M Y'),
            'net' => $cur[$from->addDays($i)->toDateString()] ?? 0, 'prev' => $prev[$pFrom->addDays($i)->toDateString()] ?? 0,
        ])->all();
    }

    /** Lines that count as sales in the window: voided lines/orders and refunded payments are not sales. */
    private function soldLines(array $w): Builder
    {
        return DB::table('order_lines')->join('payments', 'payments.id', '=', 'order_lines.payment_id')->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereNull('order_lines.voided_at')->whereNull('payments.refunded_at')->where('orders.status', '!=', 'voided')
            ->where('payments.created_at', '>=', $w[0])->where('payments.created_at', '<', $w[1]);
    }

    /** Every bundle sold, biggest revenue first. Its items count in the item table as well. Paid units ÷ units per bundle, so a split bill counts a bundle once. */
    private function bundles(array $w): array
    {
        $revenue = 'sum(order_lines.qty * order_lines.unit_price - order_lines.discount_amount)';

        return $this->soldLines($w)->join('bundles', 'bundles.id', '=', 'order_lines.bundle_id')
            ->groupBy('bundles.id', 'bundles.name', 'bundles.photo_path')->orderByRaw("$revenue desc, bundles.id")
            ->selectRaw("bundles.id, bundles.name, bundles.photo_path, round(sum(order_lines.qty::numeric / order_lines.bundle_units)) as qty, $revenue as revenue")->get()
            ->map($this->ranked(...))->all();
    }

    /** Promo discounts per promo, same lines as the "Promo discounts" row (payments created in the window, refunded ones included: the refund shows once in Refunds). Biggest first. */
    private function promos(array $w): array
    {
        return DB::table('order_lines')->join('payments', 'payments.id', '=', 'order_lines.payment_id')->join('menu_discounts', 'menu_discounts.id', '=', 'order_lines.menu_discount_id')
            ->where('payments.created_at', '>=', $w[0])->where('payments.created_at', '<', $w[1])
            ->groupBy('menu_discounts.id', 'menu_discounts.name')->orderByRaw('sum(order_lines.discount_amount) desc, menu_discounts.id')
            ->selectRaw('menu_discounts.id, menu_discounts.name, sum(order_lines.qty) as qty, sum(order_lines.discount_amount) as discount')->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'qty' => (int) $p->qty, 'discount' => (int) $p->discount])->all();
    }

    /** Portions sold: the same lines as the Items ranking (paid, not voided, not refunded; bundle components count per item). */
    private function portions(array $w): int
    {
        return (int) $this->soldLines($w)->join('menu_items', 'menu_items.id', '=', 'order_lines.menu_item_id')->sum('order_lines.qty');
    }

    /** Top 5 menu items from the order lines of paid orders. */
    private function topItems(array $w, string $by): array
    {
        $revenue = 'sum(order_lines.qty * order_lines.unit_price - order_lines.discount_amount)';

        return $this->soldLines($w)->join('menu_items', 'menu_items.id', '=', 'order_lines.menu_item_id')
            ->groupBy('menu_items.id', 'menu_items.name', 'menu_items.photo_path')->orderByRaw($by === 'qty' ? 'sum(order_lines.qty) desc, menu_items.id' : "$revenue desc, menu_items.id")->limit(5)
            ->selectRaw("menu_items.id, menu_items.name, menu_items.photo_path, sum(order_lines.qty) as qty, $revenue as revenue")->get()
            ->map($this->ranked(...))->all();
    }

    private function ranked(object $i): array
    {
        return ['id' => $i->id, 'name' => $i->name, 'qty' => (int) $i->qty, 'revenue' => (int) $i->revenue, 'photo_url' => $i->photo_path ? Storage::disk('public')->url($i->photo_path) : null];
    }
}
