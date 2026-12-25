<?php

namespace App\Http\Controllers;

use App\Models\Bill;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\Bundles;
use App\Services\BusinessDay;
use App\Services\CostBreakdown;
use App\Services\MenuDiscounts;
use App\Services\OpeningHours;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // "Today" is the business day: it starts at business_day_start, not at midnight.
        $start = BusinessDay::date()->setTimeFromTimeString(Setting::get('business_day_start'));
        $end = $start->addDay();
        // The same window yesterday: the previous business day up to this time of day.
        $now = CarbonImmutable::now();
        $yStart = $start->subDay();
        $yEnd = $now->subDay();
        // A count that was tiny yesterday (1 order, then 40 = +3900%) says more as a plain difference; money keeps its %.
        $stat = fn (int $today, int $yesterday, bool $count = true) => $count && $yesterday < 5
            ? ['value' => $today, 'change_pct' => null, 'change' => $today - $yesterday]
            : ['value' => $today, 'change_pct' => $yesterday === 0 ? null : round(($today - $yesterday) / $yesterday * 100, 1)];
        $orderCount = fn ($from, $to) => Order::whereNotIn('status', ['waiting', 'rejected', 'voided'])->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        // A new customer is one whose first paid visit falls in the window (an unpaid or rejected first order does not count), as the Customers list counts visits.
        $newCustomers = fn ($from, $to) => DB::query()->fromSub(DB::table('bills')->where('status', 'paid')->whereNotNull('customer_id')->groupBy('customer_id')->havingRaw('min(opened_at) >= ? and min(opened_at) < ?', [$from, $to])->select('customer_id'), 'f')->count();
        $revenue = fn ($from, $to) => (int) DB::table('payments')->whereNull('refunded_at')->where('created_at', '>=', $from)->where('created_at', '<', $to)->sum('total');
        // Refunded payments are not revenue.
        $user = $request->user();
        $canSales = $user->can('reports.dashboard') || $user->can('reports.sales');
        $sales = DB::table('payments')->whereNull('refunded_at')->where('created_at', '>=', $start)->where('created_at', '<', $end)->get(['created_at', 'total']);
        $shift = $user->can('pos.shift') ? ShiftService::current() : null;

        // The kitchen sees which orders came in, never their money or guest.
        $canOrders = $user->can('reports.orders') || $user->can('pos.order');
        $recent = $canOrders || $user->can('kitchen.view')
            ? Order::with(['bill.diningTable', 'lines.menuItem'])->where('created_at', '>=', $start)->where('created_at', '<', $end)->orderByDesc('created_at')->orderByDesc('id')->limit(6)->get()
                ->map(fn ($o) => [
                    'number' => $o->number,
                    'table_or_pickup' => $o->bill->type === 'dine_in' ? "Table {$o->bill->diningTable?->name} · Dine in" : 'Pickup '.($o->bill->pickup_number ?? '').' · Takeaway',
                    'guest' => $canOrders ? $o->bill->guest_name : null,
                    'items' => (int) $o->lines->whereNull('voided_at')->sum('qty'),
                    'total' => ! $canOrders ? null : (int) $o->lines->whereNull('voided_at')->sum(fn ($l) => $l->qty * $l->unit_price - $l->discount_amount),
                    'status' => $o->status,
                    'photo_url' => ($path = $o->lines->first()?->menuItem?->photo_path) ? Storage::disk('public')->url($path) : null,
                    'time' => self::ago($o->created_at, $now),
                ])->values()
            : null;
        // App timezone is Asia/Jakarta, so created_at hours are shop clock hours; trading order puts 00:00 after 23:00.
        $perHour = fn ($rows, \Closure $total) => $rows->groupBy(fn ($r) => CarbonImmutable::parse($r->created_at)->startOfHour()->timestamp)->sortKeys()
            ->map(fn ($g, $ts) => ['hour' => CarbonImmutable::createFromTimestamp($ts, 'Asia/Jakarta')->hour, 'total' => $total($g)])->values();
        $byHour = $canSales
            ? $perHour($sales, fn ($g) => (int) $g->sum('total'))
            : $perHour(DB::table('orders')->whereNotIn('status', ['waiting', 'rejected', 'voided'])->where('created_at', '>=', $start)->where('created_at', '<', $end)->get(['created_at']), fn ($g) => $g->count());

        return Inertia::render('dashboard', [
            'now' => $now->toIso8601String(),
            'stats' => [
                'orders' => $stat($orderCount($start, $end), $orderCount($yStart, $yEnd)),
                'customers' => $stat($newCustomers($start, $end), $newCustomers($yStart, $yEnd)),
                ...($canSales ? ['revenue' => $stat((int) $sales->sum('total'), $revenue($yStart, $yEnd), false)] : []),
            ],
            'cards' => self::cards($user, $now),
            'recent_orders' => $recent,
            'kitchen' => collect(['pending', 'cooking', 'ready'])->mapWithKeys(fn ($s) => [$s => Order::where('status', $s)->count()]),
            // Money for those who may see it; everyone else gets the number of orders in the same charts.
            $canSales ? 'sales_by_hour' : 'orders_by_hour' => $byHour,
            // The chart columns: opening hours, plus any hour that sold outside them.
            'hours' => OpeningHours::hours($byHour->pluck('hour')->all()),
            'shift' => $shift ? [
                ...$shift->only('id', 'opening_cash'),
                'opened_by' => $shift->opener->name,
                'opened_at' => $shift->opened_at->toIso8601String(),
                ...array_combine(['cash_sales', 'cash_refunds'], array_values(ShiftService::cashTotals($shift))),
                'expected_cash' => ShiftService::expectedCash($shift),
                'qris_sales' => ShiftService::qrisSales($shift),
            ] : null,
        ]);
    }

    /** The cards that replace the banner; each block is null when the user has no use for it. */
    private static function cards(User $user, CarbonImmutable $now): array
    {
        $today = BusinessDay::date();
        $act = $user->can('pos.order');
        $stock = $user->can('master.ingredients');
        // Gross (net sales minus HPP) and net (also minus today's share of operating costs, always) of the business day, the portions still
        // needed to cover that share, and the month's break-even in portions (as the Insights page counts them).
        $profit = $user->can('costs.manage') ? (function () use ($today) {
            $day = CostBreakdown::forPeriod($today, $today);
            $month = CostBreakdown::forPeriod($today->startOfMonth(), $today);
            $recent = CostBreakdown::forPeriod($today->subDays(29), $today);
            $gross = $day['net_sales'] - $day['hpp'];
            $perPortion = $recent['portions'] > 0 ? intdiv($recent['net_sales'] - $recent['hpp'], $recent['portions']) : null;
            $short = $day['operating'] - $gross;

            return ['gross' => $day['portions'] > 0 ? $gross : null, 'net' => $day['portions'] > 0 ? $day['net_profit'] : null,
                'operating_today' => $day['operating'],
                // No estimate without sales, or when portions sell at no margin: more of them would cover nothing.
                'need_portions' => $perPortion === null ? null : ($short <= 0 ? 0 : ($perPortion > 0 ? intdiv($short + $perPortion - 1, $perPortion) : null)),
                'per_portion' => $perPortion, 'sold' => $month['portions'], 'break_even' => $month['break_even_portions']];
        })() : null;

        return [
            'promos' => collect(MenuDiscounts::active())->map(fn ($d) => [
                'name' => $d->name, 'type' => $d->type, 'value' => $d->value, 'until' => $d->ends_at ? substr($d->ends_at, 0, 5) : null,
            ])->values()->take(4)->all(),
            'bundles' => collect(Bundles::sellable('pos'))->where('sold_out', false)->map(fn ($b) => ['name' => $b['name'], 'price' => $b['price']])->values()->take(4)->all(),
            'attention' => $act || $stock ? [
                'incoming' => $act ? Order::where('status', 'waiting')->where('source', 'qr')->count() : null,
                'long_open' => $act ? Bill::where('status', 'open')->where('opened_at', '<', $now->subHours(2))->count() : null,
                'low_stock' => $stock ? Ingredient::whereNull('archived_at')->where('is_active', true)->whereColumn('stock_qty', '<', 'min_stock')->count() : null,
            ] : null,
            'profit' => $profit,
        ];
    }

    private static function ago(CarbonInterface $at, CarbonInterface $now): string
    {
        $min = max(0, (int) $at->diffInMinutes($now));

        return $min < 60 ? "$min min ago" : intdiv($min, 60).' hr ago';
    }
}
