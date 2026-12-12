<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Setting;
use App\Services\BusinessDay;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // "Today" is the business day: it starts at business_day_start, not at midnight.
        $start = BusinessDay::date()->setTimeFromTimeString(Setting::get('business_day_start'));
        $end = $start->addDay();
        // Refunded payments are not revenue.
        $user = $request->user();
        $canSales = $user->can('reports.sales');
        $sales = DB::table('payments')->whereNull('refunded_at')->where('created_at', '>=', $start)->where('created_at', '<', $end)->get(['created_at', 'total']);
        $shift = $user->can('pos.shift') ? ShiftService::current() : null;

        return Inertia::render('dashboard', [
            'stats' => [
                'orders' => Order::whereNotIn('status', ['waiting', 'rejected', 'voided'])->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
                ...($canSales ? ['revenue' => (int) $sales->sum('total')] : []),
            ],
            'kitchen' => collect(['pending', 'cooking', 'ready'])->mapWithKeys(fn ($s) => [$s => Order::where('status', $s)->count()]),
            // App timezone is Asia/Jakarta, so created_at hours are shop clock hours; trading order puts 00:00 after 23:00.
            ...($canSales ? ['sales_by_hour' => $sales->groupBy(fn ($p) => CarbonImmutable::parse($p->created_at)->startOfHour()->timestamp)->sortKeys()
                ->map(fn ($g, $ts) => ['hour' => CarbonImmutable::createFromTimestamp($ts, 'Asia/Jakarta')->hour, 'total' => (int) $g->sum('total')])->values()] : []),
            'shift' => $shift ? [
                ...$shift->only('id', 'opening_cash'),
                'opened_by' => $shift->opener->name,
                'opened_at' => $shift->opened_at->toIso8601String(),
                ...array_combine(['cash_sales', 'cash_refunds'], array_values(ShiftService::cashTotals($shift))),
                'expected_cash' => ShiftService::expectedCash($shift),
            ] : null,
        ]);
    }
}
