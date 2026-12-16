<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The notices nobody's request causes, run by `notifications:run <job>` from routes/console.php (Asia/Jakarta).
 *
 * Every job is safe to run twice (each notice has a stable dedupe key per occurrence) and safe after missed runs: each job looks only
 * a short way back, so a scheduler that was down for a day sends at most the notices that are still current, never a flood of old ones.
 */
class ScheduledNotices
{
    private const TZ = 'Asia/Jakarta';

    /** An order that turned late longer ago than this is not announced any more. */
    public const LATE_LOOKBACK_MINUTES = 60;

    /** Supplier payments: announced from this many days before the due date, and up to this many days after it. */
    public const PAYABLE_AHEAD_DAYS = 3;

    public const PAYABLE_BEHIND_DAYS = 3;

    /** The daily summary is only sent while its closing time is at most this many hours ago. */
    public const SUMMARY_LOOKBACK_HOURS = 24;

    public const JOBS = ['order-late', 'staff', 'suppliers', 'summary'];

    public static function run(string $job, ?CarbonInterface $at = null): void
    {
        $now = $at ? CarbonImmutable::instance($at)->setTimezone(self::TZ) : CarbonImmutable::now(self::TZ);
        match ($job) {
            'order-late' => self::orderLate($now),
            'staff' => self::staff($now),
            'suppliers' => self::suppliers($now),
            'summary' => self::summary($now),
        };
    }

    /** The Kitchen Display's own definition: in the kitchen (pending, cooking, ready) longer than the limit, counted from when it reached the kitchen. */
    public static function orderLate(CarbonImmutable $now): void
    {
        $late = (int) Setting::get('kitchen_late_minutes');
        $tz = config('app.timezone');
        $since = DB::raw('coalesce(accepted_at, created_at)');
        $orders = Order::whereIn('status', ['pending', 'cooking', 'ready'])
            ->where($since, '<', $now->subMinutes($late)->setTimezone($tz))->where($since, '>=', $now->subMinutes($late + self::LATE_LOOKBACK_MINUTES)->setTimezone($tz))
            ->with('bill.diningTable')->get();
        foreach ($orders as $o) {
            Notify::safely(function () use ($o, $now) {
                $bill = $o->bill;
                $where = $bill->type === 'dine_in' ? ($bill->diningTable?->name ?? 'Dine in') : 'Takeaway'.($bill->pickup_number ? " {$bill->pickup_number}" : '');
                $mins = (int) (($o->accepted_at ?? $o->created_at)->diffInMinutes($now, true));
                Notify::event('order_late', ['title' => "Order late · {$o->number}", 'detail' => "$where · $mins min in the kitchen", 'subject' => "order:{$o->id}",
                    'action' => ['label' => 'Open kitchen', 'url' => '/kitchen']], "late:{$o->id}");
            });
        }
    }

    /**
     * Scheduled people who are not in after the threshold (today), and people who never came on the business day that just ended (yesterday).
     * One notice per person and day in total, whichever comes first (AttendanceService::announce). Leave, off and unscheduled days never count.
     * Only these two business days are looked at.
     */
    public static function staff(CarbonImmutable $now): void
    {
        $today = BusinessDay::date($now);
        $yesterday = $today->subDay();
        $users = User::where('is_active', true)->get();
        $days = AttendanceService::dayStatuses($users, $yesterday, $today, $now);
        foreach ($users as $u) {
            $t = $days[$u->id][$today->toDateString()];
            $y = $days[$u->id][$yesterday->toDateString()];
            if ($t['status'] === 'late' && $t['in'] === null) {
                Notify::safely(fn () => AttendanceService::announce($u, $today, 'is late', "Not in yet · the {$t['scheduled']['start']} shift started {$t['late_minutes']} min ago"));
            }
            if ($y['status'] === 'absent') {
                Notify::safely(fn () => AttendanceService::announce($u, $yesterday, 'was absent', "Did not clock in for the {$y['scheduled']['start']} shift on {$yesterday->format('D j M')}"));
            }
        }
    }

    /** Delivery days of suppliers (from opening time on that day) and supplier payments about to be due. */
    public static function suppliers(CarbonImmutable $now): void
    {
        $day = BusinessDay::date($now);
        [$h, $m] = array_map('intval', explode(':', Setting::get('opens')));
        if (in_array($day->dayOfWeekIso, Setting::get('open_days')) && $now >= $day->setTime($h, $m)) {
            $key = Supplier::DAYS[$day->dayOfWeekIso - 1];
            foreach (Supplier::where('is_active', true)->whereNotNull('delivery_days')->withCount('ingredients')->get()->filter(fn ($s) => in_array($key, $s->delivery_days ?? [])) as $s) {
                Notify::safely(fn () => Notify::event('delivery_today', ['title' => "Delivery expected today · {$s->name}", 'detail' => "{$s->ingredients_count} ingredients from this supplier",
                    'subject' => "delivery:{$s->id}", 'action' => ['label' => 'Receive goods', 'url' => '/goods-receipts']], "delivery:{$s->id}:{$day->toDateString()}"));
            }
        }

        // due_on is fixed when a receipt is posted; received_on stands in for rows that predate it (as on the Suppliers page).
        $due = DB::raw('coalesce(due_on, received_on)');
        $list = GoodsReceipt::where('status', 'posted')->whereNull('paid_at')
            ->where($due, '<=', $day->addDays(self::PAYABLE_AHEAD_DAYS)->toDateString())->where($due, '>=', $day->subDays(self::PAYABLE_BEHIND_DAYS)->toDateString())
            ->with('supplier:id,name')->get();
        foreach ($list as $gr) {
            Notify::safely(function () use ($gr, $day) {
                $dueOn = ($gr->due_on ?? $gr->received_on)->startOfDay();
                $left = (int) $day->startOfDay()->diffInDays(CarbonImmutable::parse($dueOn->toDateString(), self::TZ), false);
                $when = $left > 0 ? "due in $left day".($left > 1 ? 's' : '') : ($left === 0 ? 'due today' : 'overdue by '.-$left.' day'.($left < -1 ? 's' : ''));
                Notify::event('supplier_payment_due', ['title' => "Payment {$when} · ".($gr->supplier?->name ?? 'Supplier'), 'detail' => "{$gr->number} · Rp ".number_format($gr->total - $gr->discount, 0, ',', '.')." · due {$dueOn->format('j M')}",
                    'subject' => "payable:{$gr->id}", 'action' => ['label' => 'Open suppliers', 'url' => '/suppliers']], "payable:{$gr->id}");
            });
        }
    }

    /**
     * The business day's sales at closing time: orders, net sales and the change against the day before (the Sales Report's own figures).
     * Closing time = the closing hour of the opening hours on that business day; hours that run past midnight close the next calendar day.
     * Round the clock (opens = closes) and hours that close after the business day turns over send when the business day ends. A weekday the
     * outlet is closed sends nothing, unless something sold that day (then at the end of the business day). Only a closing time less than a day ago is sent.
     */
    public static function summary(CarbonImmutable $now): void
    {
        $today = BusinessDay::date($now);
        foreach ([$today->subDay(), $today] as $day) {
            $close = self::closeAt($day);
            if ($now < $close || $now->diffInHours($close, true) >= self::SUMMARY_LOOKBACK_HOURS) {
                continue;
            }
            if (DB::table('notifications')->where('dedupe_key', "daily_summary:daily:{$day->toDateString()}")->exists()) {
                continue; // already sent: no need to add the day up again every five minutes
            }
            $f = SalesFigures::figures(SalesFigures::window($day, $day));
            $isOpenDay = in_array($day->dayOfWeekIso, Setting::get('open_days'));
            if (! $isOpenDay && $f['orders'] === 0) {
                continue;
            }
            $b = SalesFigures::figures(SalesFigures::window($day->subDay(), $day->subDay()));
            $change = $b['net'] === 0 ? 'no sales the day before' : sprintf('%+.1f%% vs the day before', ($f['net'] - $b['net']) / $b['net'] * 100);
            Notify::safely(fn () => Notify::event('daily_summary', ['title' => 'Daily sales summary · '.$day->format('D j M'),
                'detail' => "{$f['orders']} orders · Net Rp ".number_format($f['net'], 0, ',', '.')." · $change",
                'subject' => "daily:{$day->toDateString()}", 'action' => ['label' => 'Open sales report', 'url' => "/reports/sales?range=custom&from={$day->toDateString()}&to={$day->toDateString()}"]], "daily:{$day->toDateString()}"));
        }
    }

    /** When business day $day closes for the summary (see summary()). */
    public static function closeAt(CarbonImmutable $day): CarbonImmutable
    {
        $end = SalesFigures::window($day, $day)[1]; // the business day turns over
        [$o, $c] = array_map(fn ($k) => array_map('intval', explode(':', Setting::get($k))), ['opens', 'closes']);
        if ($o === $c || ! in_array($day->dayOfWeekIso, Setting::get('open_days'))) {
            return $end;
        }
        $close = $day->setTime(...$c);
        $close = $c[0] * 60 + $c[1] > $o[0] * 60 + $o[1] ? $close : $close->addDay();

        return $close->min($end);
    }
}
