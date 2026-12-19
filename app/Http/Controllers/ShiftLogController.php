<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Shift;
use App\Services\BusinessDay;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only log of cash shifts (Start shift / Close Shift stay on ShiftController and the dashboard). The Owner sees every shift,
 * anyone else with pos.shift (route middleware) only the shifts they opened. Expected cash of an open shift is ShiftService's own figure.
 */
class ShiftLogController extends Controller
{
    private const PER_PAGE = 8;

    public function __invoke(Request $request): Response
    {
        $filters = $request->validate(['date' => ['nullable', Rule::in(['today', 'yesterday', 'week', 'month'])]]);
        $filters = ['date' => $filters['date'] ?? 'week'];

        $today = BusinessDay::date();
        [$from, $to] = match ($filters['date']) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'month' => [$today->startOfMonth(), $today],
            default => [$today->startOfWeek(), $today],
        };
        // A business day starts at business_day_start, so a shift belongs to the day its opened_at falls in.
        $start = fn (CarbonImmutable $d) => CarbonImmutable::parse($d->toDateString().' '.Setting::get('business_day_start'), 'Asia/Jakarta');
        $user = $request->user();
        $scope = fn (): Builder => Shift::where('opened_at', '>=', $start($from))->where('opened_at', '<', $start($to->addDay()))
            ->when(! $user->isOwner(), fn (Builder $q) => $q->where('opened_by', $user->id));

        $page = $scope()->with('opener:id,name', 'closer:id,name')->latest('opened_at')->latest('id')->paginate(self::PER_PAGE)->withQueryString();
        $sales = $this->sales($page->getCollection()->pluck('id'));
        $now = now();
        $page->through(fn (Shift $s) => $this->row($s, $sales[$s->id] ?? [], $today, $now));

        return Inertia::render('shifts/index', [
            'shifts' => $page,
            'filters' => $filters,
            'summary' => $this->summary($scope(), $now),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    /** Payments per shift and method: [shift id => [method name => amount]]. */
    private function sales($ids): array
    {
        $by = fn (string $col, int $sign, string $name) => DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')->whereIn("payments.$col", $ids)
            ->groupByRaw("payments.$col, $name")->selectRaw("payments.$col as shift_id, $name as name, $sign * sum(payments.total) as total")->get();
        // Net of refunds, which come out of the shift that paid them (refund_shift_id), in the bucket they were paid back in, like ShiftService:
        // a QRIS payment refunded in cash leaves the Cash bucket. refund_cash null = old row: cash when the method is cash.
        $refundName = 'case when coalesce(payments.refund_cash, payment_methods.is_cash) then (select c.name from payment_methods c where c.is_cash order by c.id limit 1) else payment_methods.name end';
        $out = [];
        foreach ($by('shift_id', 1, 'payment_methods.name')->concat($by('refund_shift_id', -1, $refundName)) as $r) {
            $out[$r->shift_id][$r->name] = ($out[$r->shift_id][$r->name] ?? 0) + (int) $r->total;
        }

        return $out;
    }

    private function row(Shift $s, array $methods, CarbonInterface $today, CarbonInterface $now): array
    {
        $open = $s->closed_at === null;
        $hm = fn (CarbonInterface $t) => $t->setTimezone('Asia/Jakarta')->format('H:i');
        $mins = (int) $s->opened_at->diffInMinutes($s->closed_at ?? $now);
        $date = BusinessDay::date($s->opened_at);

        return [
            'id' => $s->id,
            'cashier' => $s->opener->name,
            'closed_by' => $s->closer?->name,
            'date' => $date->isSameDay($today) ? 'Today' : $date->format('j M Y'),
            'time' => $hm($s->opened_at).' – '.($open ? 'now' : $hm($s->closed_at)),
            'duration' => intdiv($mins, 60).'h '.sprintf('%02d', $mins % 60).'m',
            'opening_cash' => $s->opening_cash,
            'methods' => $methods,
            'sales' => array_sum($methods),
            // The open shift runs on ShiftService's live figure (what Close Shift will compare the count with).
            'expected_cash' => $open ? ShiftService::expectedCash($s) : $s->expected_cash,
            'counted_cash' => $s->counted_cash,
            'difference' => $s->difference,
            'close_note' => $s->close_note,
            'open' => $open,
        ];
    }

    /** The four cards for the whole selected range. */
    private function summary(Builder $shifts, CarbonInterface $now): array
    {
        $ids = (clone $shifts)->select('shifts.id');
        $agg = (clone $shifts)->toBase()->selectRaw('count(*) as total, count(distinct opened_by) as cashiers, coalesce(sum(difference), 0) as diff, count(*) filter (where difference < 0) as short, count(*) filter (where difference > 0) as over')->first();
        $current = (clone $shifts)->whereNull('closed_at')->with('opener:id,name')->first();
        $mins = $current ? (int) $current->opened_at->diffInMinutes($now) : 0;

        return [
            'on_shift' => $current ? ['name' => $current->opener->name, 'since' => $current->opened_at->setTimezone('Asia/Jakarta')->format('H:i'), 'duration' => intdiv($mins, 60).'h '.sprintf('%02d', $mins % 60).'m'] : null,
            'shifts' => (int) $agg->total,
            'cashiers' => (int) $agg->cashiers,
            'difference' => (int) $agg->diff,
            'short' => (int) $agg->short,
            'over' => (int) $agg->over,
            'sales' => (int) DB::table('payments')->whereIn('shift_id', $ids)->sum('total') - (int) DB::table('payments')->whereIn('refund_shift_id', $ids)->sum('total'),
        ];
    }
}
