<?php

namespace Database\Seeders;

use App\Events\OrderUpdated;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\RecipeLine;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Notify;
use App\Services\OpeningHours;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SalesFigures;
use App\Services\ShiftService;
use App\Services\StockLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Fake trading history for demos, built through the real services so totals, stock and audit rows agree.
 * Everything it creates is tagged: idempotency keys start with TAG, goods receipts with GR_PREFIX. `fresh()` removes only those.
 * Run via `php artisan maple:demo-history`.
 */
class DemoHistorySeeder extends Seeder
{
    public const TAG = 'de00de00-';

    private const GR_PREFIX = 'GRD-';

    /** Hour of day => weight: busy at lunch and in the evening. */
    private const HOURS = [10 => 2, 11 => 5, 12 => 7, 13 => 6, 14 => 3, 15 => 2, 16 => 2, 17 => 3, 18 => 6, 19 => 8, 20 => 7, 21 => 4];

    private int $keys = 0;

    /** Third block of the keys: '4000' for the history, '4001' for today(), so the two never replay each other's orders. */
    private string $series = '4000';

    /** Start of the last block: the date for today(), so one day's demo never reuses the keys of the day before. */
    private string $stamp = '00000000';

    /** @var ?array{int, int} [item a, item b]: most guests who order a add b, for the Opportunity card of Insights */
    public ?array $pair = null;

    /** @param  ?\Closure(int): void  $progress  told the days still to do */
    public function run(int $days = 14, ?\Closure $progress = null): void
    {
        $this->call([PermissionSeeder::class]); // roles for the demo users, idempotent
        $cashiers = collect([['Tazrin Nahar', 'tazrin'], ['Rafi Ahmed', 'rafi'], ['Nadia Islam', 'nadia']])->map(function ($u) {
            $user = User::firstWhere('username', $u[1]) ?? User::create(['name' => $u[0], 'username' => $u[1], 'pin' => '123456']);

            return tap($user)->assignRole('Kasir');
        });
        $owner = User::role('Owner')->first() ?? throw new \RuntimeException('No Owner user: seed the Owner first.');
        $items = $this->items();
        $tables = Table::where('is_active', true)->orderBy('id')->pluck('id'); // ordered: the seed must pick the same rows each run
        if ($items->isEmpty() || $tables->isEmpty()) {
            throw new \RuntimeException('No menu items or tables: run DemoSeeder first.');
        }

        mt_srand(20261215); // fixed seed: same demo every run
        $this->keys = 0;
        $today = BusinessDay::date();
        // The clock is faked per simulated moment; no broadcasts, so the kitchen screens and queue TV stay quiet.
        try {
            // The real services would tell the bell about voids, stock and cash of this fake history.
            Notify::muted(function () use ($days, $progress, $today, $cashiers, $owner, $items, $tables) {
                for ($d = $days; $d >= 1; $d--) {
                    Event::fake([OrderUpdated::class]); // a new one each day: the fake keeps every event, and twelve weeks of them do not fit in memory
                    $progress && $progress($d);
                    $this->day($today->subDays($d)->toDateString(), $d, $cashiers, $owner, $items, $tables);
                }
            });
        } finally {
            Carbon::setTestNow();
            Auth::logout();
            $this->dropAttendance();
        }
    }

    public function exists(): bool
    {
        return Order::whereRaw('idempotency_key::text like ?', [self::TAG.'____-4000-%'])->exists();
    }

    /** Opening a cash shift clocks the cashier in; the fake shifts must leave no attendance behind. */
    private function dropAttendance(): void
    {
        DB::delete('delete from attendances a using shifts s where s.idempotency_key::text like ? and a.user_id = s.opened_by and a.clock_in_at = s.opened_at', [self::TAG.'%']);
    }

    /** What a guest can order now, straight from the menu in this database. */
    public function items()
    {
        return MenuItem::with(['optionGroups.choices' => fn ($q) => $q->where('is_active', true)])->where('is_available', true)->whereNull('archived_at')
            ->whereHas('category', fn ($q) => $q->where('is_active', true))->orderBy('id')->get()
            ->reject(fn (MenuItem $i) => $i->optionGroups->contains(fn ($g) => $g->choices->count() < $g->min_select))->values();
    }

    /** Today's sales as they are now: what today() would delete. Bills count by their business day. */
    public function todaysSales(): array
    {
        $bills = Bill::where('business_date', BusinessDay::date()->toDateString())->pluck('id');
        $orders = Order::whereIn('bill_id', $bills)->pluck('id');
        $payments = Payment::whereIn('bill_id', $bills)->pluck('id');
        $start = SalesFigures::window(BusinessDay::date(), BusinessDay::date());
        // Only shifts of today that no other day's payment or refund points at.
        $shifts = Shift::where('opened_at', '>=', $start[0])->where('opened_at', '<', $start[1])
            ->whereNotExists(fn ($q) => $q->from('payments')->whereNotIn('payments.id', $payments)->where(fn ($q) => $q->whereColumn('payments.shift_id', 'shifts.id')->orWhereColumn('payments.refund_shift_id', 'shifts.id')))->pluck('id');

        return ['bills' => $bills, 'orders' => $orders, 'payments' => $payments, 'shifts' => $shifts, 'total' => (int) Payment::whereKey($payments)->whereNull('refunded_at')->sum('total')];
    }

    /**
     * Replaces today's sales with a believable day up to now, on the menu, tables and cashiers that exist. All or nothing.
     * Stock, menu, customers, attendance, staff and other days stay exactly as they are: the fake sales leave no stock movement,
     * and the stock taken by the deleted orders goes back.
     *
     * @param  ?string  $until  "16:00": fill the day up to then instead of up to now, so a demo in the morning shows a full day
     * @return array{orders: int, total: int}
     */
    public function today(?string $until = null): array
    {
        $date = BusinessDay::date()->toDateString();
        $now = $until === null ? Carbon::now('Asia/Jakarta') : Carbon::parse("{$date} {$until}", 'Asia/Jakarta');
        $minutes = (int) Carbon::parse($date, 'Asia/Jakarta')->diffInMinutes($now);
        $open = collect(OpeningHours::hours([]))->map(fn ($h) => $h < 4 ? $h + 24 : $h);
        $first = (int) $open->min() * 60;
        $last = min($minutes, ((int) $open->max() + 1) * 60) - 30; // the last guest has time to eat and pay
        if ($last - $first < 60) {
            throw new \RuntimeException('Too early: the outlet has been open for less than an hour and a half. Run this again later today.');
        }
        $clock = Carbon::getTestNow();
        mt_srand((int) str_replace('-', '', $date));
        $this->keys = 0;
        $this->series = '4001';
        $this->stamp = str_replace('-', '', $date);
        try {
            return Notify::muted(fn () => DB::transaction(function () use ($date, $first, $last) {
                $this->deleteToday();
                if ($old = ShiftService::current()) {
                    throw new \RuntimeException("Close the shift opened on {$old->opened_at->format('j M, H:i')} first: it belongs to an earlier day.");
                }
                $items = $this->items();
                $tables = Table::where('is_active', true)->whereNotIn('id', Bill::where('status', 'open')->whereNotNull('table_id')->pluck('table_id'))->orderBy('id')->pluck('id');
                $owner = User::role('Owner')->where('is_active', true)->orderBy('id')->first();
                $cashiers = User::role('Kasir')->where('is_active', true)->orderBy('id')->get()->whenEmpty(fn ($c) => $owner ? $c->push($owner) : $c);
                if ($items->isEmpty() || $tables->isEmpty() || ! $owner || $cashiers->isEmpty()) {
                    throw new \RuntimeException('Needs at least one menu item on sale, one free table, an Owner and a cashier.');
                }

                // Plenty of stock while the day is replayed, then every balance goes back to what it was.
                $stock = DB::table('ingredients')->orderBy('id')->lockForUpdate()->pluck('stock_qty', 'id');
                DB::table('ingredients')->update(['stock_qty' => 10_000_000]);
                Event::fakeFor(fn () => $this->replay($date, $first, $last, $cashiers, $owner, $items, $tables), [OrderUpdated::class]);
                $lines = OrderLine::whereIn('order_id', $this->todaysSales()['orders'])->pluck('id');
                StockMovement::where('reference_type', (new OrderLine)->getMorphClass())->whereIn('reference_id', $lines)->delete();
                $stock->each(fn ($qty, $id) => DB::table('ingredients')->where('id', $id)->update(['stock_qty' => $qty]));
                $this->dropAttendance();
                $made = $this->todaysSales();

                return ['orders' => $made['orders']->count(), 'total' => $made['total']];
            }));
        } finally {
            Carbon::setTestNow($clock);
            Auth::logout();
            $this->series = '4000';
            $this->stamp = '00000000';
        }
    }

    private function replay(string $date, int $first, int $last, $cashiers, User $owner, $items, $tables): void
    {
        $hours = collect(range(intdiv($first, 60), intdiv($last, 60)))->mapWithKeys(fn ($h) => [$h => self::HOURS[$h] ?? 2]);
        $slots = collect(range(1, max(6, (int) round($hours->sum() * 0.75))))->map(function () use ($hours, $first, $last) {
            $r = mt_rand(1, $hours->sum());
            $hour = $hours->keys()->first(function ($h) use (&$r, $hours) {
                return ($r -= $hours[$h]) <= 0;
            });

            return max($first, min($last, $hour * 60 + mt_rand(0, 59)));
        })->sort()->values();
        // A morning and an evening cashier once the day is long enough; a short day has one.
        $change = 16 * 60;
        $spans = $first < $change && $last > $change + 60 ? [[$first, $change], [$change, $last + 1]] : [[$first, $last + 1]];
        foreach ($spans as $n => [$from, $to]) {
            $cashier = $cashiers[$n % $cashiers->count()];
            Auth::setUser($cashier);
            $this->at($date, $from);
            ShiftService::open($cashier, 500_000, $this->key(3));
            // Orders near the hand-over are paid before the drawer is counted.
            foreach ($slots->filter(fn ($m) => $m >= $from && $m < $to) as $minute) {
                $this->order($date, $to === $change ? min($minute, $change - 27) : $minute, $cashier, $owner, $items, $tables);
            }
            $this->at($date, $to === $change ? $change : $last + 28);
            $shift = ShiftService::current();
            ShiftService::close($shift, $cashier, ShiftService::expectedCash($shift), null);
        }
    }

    /** Deletes today's bills, orders, payments and shifts, whoever made them, and puts the stock they took back. Nothing else. */
    private function deleteToday(): void
    {
        $t = $this->todaysSales();
        $lines = OrderLine::whereIn('order_id', $t['orders'])->pluck('id');
        $moves = StockMovement::where('reference_type', (new OrderLine)->getMorphClass())->whereIn('reference_id', $lines);
        foreach ((clone $moves)->selectRaw('ingredient_id, sum(qty_change) as net')->groupBy('ingredient_id')->orderBy('ingredient_id')->get() as $m) {
            Ingredient::whereKey($m->ingredient_id)->decrement('stock_qty', $m->net);
        }
        $moves->delete();
        foreach ([Order::class => $t['orders'], Payment::class => $t['payments'], Shift::class => $t['shifts'], Bill::class => $t['bills']] as $class => $ids) {
            AuditLog::where('subject_type', (new $class)->getMorphClass())->whereIn('subject_id', $ids)->delete();
        }
        // Bell items about the deleted orders and shifts would point at nothing.
        DB::table('notifications')->whereIn('subject', [...$t['orders']->map(fn ($id) => "order:$id"), ...$t['payments']->map(fn ($id) => "refund:$id"), ...$t['shifts']->map(fn ($id) => "cash:$id")])->delete();
        $t['shifts']->each(fn ($id) => DB::table('notifications')->where('subject', 'like', "voids:$id:%")->delete());
        OrderLine::whereKey($lines)->update(['payment_id' => null]);
        Payment::whereKey($t['payments'])->delete();
        OrderLine::whereKey($lines)->delete();
        Order::whereKey($t['orders'])->delete();
        Bill::whereKey($t['bills'])->delete();
        Shift::whereKey($t['shifts'])->delete();
    }

    /** Delete only tagged rows, and take their stock movements back out of the ingredient balances. */
    public function fresh(): void
    {
        DB::transaction(function () {
            $like = fn ($q) => $q->whereRaw('idempotency_key::text like ?', [self::TAG.'%']);
            $orderIds = $like(Order::query())->pluck('id');
            $lineIds = OrderLine::whereIn('order_id', $orderIds)->pluck('id');
            $receiptIds = GoodsReceipt::where('number', 'like', self::GR_PREFIX.'%')->pluck('id');
            $paymentIds = $like(Payment::query())->pluck('id');
            $shiftIds = $like(Shift::query())->pluck('id');

            $moves = StockMovement::where(fn ($q) => $q
                ->where(fn ($q) => $q->where('reference_type', (new OrderLine)->getMorphClass())->whereIn('reference_id', $lineIds))
                ->orWhere(fn ($q) => $q->where('reference_type', (new GoodsReceipt)->getMorphClass())->whereIn('reference_id', $receiptIds)));
            foreach ((clone $moves)->selectRaw('ingredient_id, sum(qty_change) as net')->groupBy('ingredient_id')->get() as $m) {
                Ingredient::whereKey($m->ingredient_id)->decrement('stock_qty', $m->net);
            }
            $moves->delete();

            AuditLog::where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', (new Order)->getMorphClass())->whereIn('subject_id', $orderIds))
                ->orWhere(fn ($q) => $q->where('subject_type', (new Payment)->getMorphClass())->whereIn('subject_id', $paymentIds))
                ->orWhere(fn ($q) => $q->where('subject_type', (new Shift)->getMorphClass())->whereIn('subject_id', $shiftIds)))->delete();

            $billIds = Order::whereIn('id', $orderIds)->pluck('bill_id');
            OrderLine::whereIn('order_id', $orderIds)->update(['payment_id' => null]);
            Payment::whereIn('id', $paymentIds)->delete();
            OrderLine::whereIn('order_id', $orderIds)->delete();
            Order::whereIn('id', $orderIds)->delete();
            Bill::whereIn('id', $billIds)->delete();
            Shift::whereIn('id', $shiftIds)->delete();
            GoodsReceipt::whereIn('id', $receiptIds)->delete(); // lines cascade
        });
    }

    private function at(string $date, int $minutes): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'Asia/Jakarta')->addMinutes($minutes));
    }

    private function key(int $kind): string
    {
        return sprintf(self::TAG.'%04x-%s-8000-%s%04x', $kind, $this->series, $this->stamp, ++$this->keys);
    }

    private function day(string $date, int $d, $cashiers, User $owner, $items, $tables): void
    {
        $weekend = Carbon::parse($date)->isWeekend();
        $this->at($date, 9 * 60);
        Auth::setUser($owner);
        $this->topUpStock($date, $owner);

        // Two cashiers a day, rotating: first shift 10:00-16:00, second 16:00-22:00.
        $count = $weekend ? mt_rand(45, 60) : mt_rand(25, 42);
        $shifts = [[$cashiers[$d % 3], 10], [$cashiers[($d + 1) % 3], 16]];
        $slots = collect(range(1, $count))->map(function () {
            $hour = $this->weighted();

            return $hour * 60 + mt_rand(0, in_array($hour, [15, 21]) ? 29 : 59); // leave room before the shift closes
        })->sort()->values();

        foreach ($shifts as [$cashier, $startHour]) {
            Auth::setUser($cashier);
            $this->at($date, $startHour * 60);
            ShiftService::open($cashier, 500_000, $this->key(3));
            foreach ($slots->filter(fn ($m) => intdiv($m, 60) >= $startHour && intdiv($m, 60) < $startHour + 6) as $minute) {
                $this->order($date, $minute, $cashier, $owner, $items, $tables);
            }
            $this->at($date, ($startHour + 6) * 60);
            $shift = ShiftService::current();
            $off = mt_rand(1, 8) === 1 ? mt_rand(-5, 5) * 1000 : 0; // a few days the drawer is a little off
            ShiftService::close($shift, $cashier, ShiftService::expectedCash($shift) + $off, $off ? 'Counting difference' : null);
        }
    }

    private function weighted(): int
    {
        $r = mt_rand(1, array_sum(self::HOURS));
        foreach (self::HOURS as $hour => $w) {
            if (($r -= $w) <= 0) {
                return $hour;
            }
        }
    }

    private function order(string $date, int $minute, User $cashier, User $owner, $items, $tables): void
    {
        Auth::setUser($cashier);
        $roll = mt_rand(1, 100); // 1-3 void, 4-5 refund
        $type = $roll <= 3 ? 'dine_in' : ($roll <= 5 ? 'takeaway' : (mt_rand(1, 100) <= 60 ? 'dine_in' : 'takeaway'));

        $lines = [];
        $picked = $items->sortBy(fn () => mt_rand())->take(mt_rand(1, 4));
        if ($this->pair && $picked->contains('id', $this->pair[0]) && ! $picked->contains('id', $this->pair[1]) && mt_rand(1, 100) <= 70) {
            $picked->push($items->firstWhere('id', $this->pair[1]));
        }
        foreach ($picked as $item) {
            $choices = $item->optionGroups->filter->isRequired()->flatMap(fn ($g) => $g->choices->take(max(1, (int) $g->min_select))->pluck('id'))->values()->all();
            $lines[] = ['menu_item_id' => $item->id, 'qty' => mt_rand(1, 10) <= 7 ? 1 : 2, 'choice_ids' => $choices];
        }
        $this->at($date, $minute);
        $order = OrderService::place([
            'type' => $type, 'table_id' => $type === 'dine_in' ? $tables[mt_rand(0, $tables->count() - 1)] : null,
            'guest_name' => ['Andi', 'Bela', 'Citra', 'Dewi', 'Eko', 'Fajar', 'Gita', 'Hadi', 'Indah', 'Joko'][mt_rand(0, 9)], 'lines' => $lines,
        ], $cashier, $this->key(1));
        $order->load('lines');

        if ($roll <= 3) {
            $this->at($date, $minute + 2);
            OrderService::advance($order, 'cooking', $cashier);
            $this->at($date, $minute + 5);
            OrderService::wasteMistake($order, $order->lines->modelKeys(), 'Wrong item cooked', $cashier);

            return;
        }

        $discount = mt_rand(1, 100) <= 12 && $cashier->can('pos.discount');
        // A line under a menu promo keeps the promo (the payment refuses a manual discount on it): pick one without, else discount the bill.
        $free = $order->lines->whereNull('menu_discount_id')->first();
        $lineDiscounts = $discount && $free && mt_rand(0, 1) ? [$free->id => ['type' => 'percent', 'value' => 10]] : [];
        $billDiscount = $discount && ! $lineDiscounts ? ['type' => 'percent', 'value' => 5] : null;
        $gross = $order->lines->sum(fn ($l) => $l->qty * $l->unit_price);
        $received = (int) (ceil($gross * (1 + ((int) Setting::get('tax_rate') + (int) Setting::get('service_rate')) / 100) * 1.02 / 10000) * 10000); // cash handed over, rounded up; always covers tax, service and rounding
        $pay = fn () => PaymentService::pay($order->bill, $order->lines->modelKeys(), $lineDiscounts, $billDiscount, $received, $this->key(2), $cashier);
        $advance = function (array $steps) use ($order, $date, $minute, $cashier) {
            foreach ($steps as $to => $offset) {
                $this->at($date, $minute + $offset);
                OrderService::advance($order, $to, $cashier);
            }
        };

        if ($type === 'dine_in') {
            $advance(['cooking' => 1, 'ready' => 8, 'served' => 10]);
            $this->at($date, $minute + 25);
            $pay();

            return;
        }
        $this->at($date, $minute + 2);
        $payment = $pay();
        if ($roll <= 5) { // refund while the kitchen has not started
            $this->at($date, $minute + 4);
            PaymentService::cancelTakeaway($payment, 'Customer changed mind', $cashier, $owner, true);

            return;
        }
        $advance(['cooking' => 4, 'ready' => 12, 'picked_up' => 15]);
    }

    /** When recipe ingredients run low, post a goods receipt (tagged) the way staff would. */
    private function topUpStock(string $date, User $owner): void
    {
        $perPortion = RecipeLine::selectRaw('ingredient_id, sum(base_qty) as need')->groupBy('ingredient_id')->pluck('need', 'ingredient_id');
        $lines = [];
        foreach (Ingredient::with('purchaseUnits')->whereKey($perPortion->keys())->get() as $ing) {
            $target = $perPortion[$ing->id] * 150;
            $unit = $ing->purchaseUnits->first();
            if ($ing->stock_qty >= $target / 2 || ! $unit) {
                continue;
            }
            $qty = ceil(($target - $ing->stock_qty) / $unit->contains_qty);
            $price = (int) round($ing->avg_cost * $unit->contains_qty);
            $lines[] = ['ingredient_id' => $ing->id, 'purchase_unit_id' => $unit->id, 'qty' => $qty, 'price' => $price, 'line_total' => (int) round($qty * $price), 'base_qty' => $qty * $unit->contains_qty];
        }
        if ($lines === []) {
            return;
        }
        DB::transaction(function () use ($date, $owner, $lines) {
            $gr = GoodsReceipt::create(['number' => self::GR_PREFIX.str_replace('-', '', $date), 'supplier_id' => Ingredient::find($lines[0]['ingredient_id'])->supplier_id, 'received_on' => $date, 'user_id' => $owner->id]);
            foreach ($lines as $line) {
                $gr->lines()->create($line);
            }
            $gr->forceFill(['total' => $gr->lines()->sum('line_total')])->save();
            StockLedger::receive($gr);
        });
    }
}
