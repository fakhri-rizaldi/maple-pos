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
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\OrderService;
use App\Services\PaymentService;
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
    private const TAG = 'de00de00-';

    private const GR_PREFIX = 'GRD-';

    /** Hour of day => weight: busy at lunch and in the evening. */
    private const HOURS = [10 => 2, 11 => 5, 12 => 7, 13 => 6, 14 => 3, 15 => 2, 16 => 2, 17 => 3, 18 => 6, 19 => 8, 20 => 7, 21 => 4];

    private int $keys = 0;

    public function run(int $days = 14): void
    {
        $this->call([PermissionSeeder::class]); // roles for the demo users, idempotent
        $cashiers = collect([['Tazrin Nahar', 'tazrin'], ['Rafi Ahmed', 'rafi'], ['Nadia Islam', 'nadia']])->map(function ($u) {
            $user = User::firstWhere('username', $u[1]) ?? User::create(['name' => $u[0], 'username' => $u[1], 'pin' => '123456']);

            return tap($user)->assignRole('Kasir');
        });
        $owner = User::role('Owner')->first() ?? throw new \RuntimeException('No Owner user: seed the Owner first.');
        $items = MenuItem::with('optionGroups.choices')->where('is_available', true)->orderBy('id')->get();
        $tables = Table::where('is_active', true)->orderBy('id')->pluck('id'); // ordered: the seed must pick the same rows each run
        if ($items->isEmpty() || $tables->isEmpty()) {
            throw new \RuntimeException('No menu items or tables: run DemoSeeder first.');
        }

        mt_srand(20261215); // fixed seed: same demo every run
        $this->keys = 0;
        $today = BusinessDay::date();
        // The clock is faked per simulated moment; no broadcasts, so the kitchen screens and queue TV stay quiet.
        Event::fake([OrderUpdated::class]);
        $keep = DB::table('notifications')->pluck('id'); // the real services tell the bell about voids, stock and cash of this fake history: it must not
        try {
            for ($d = $days; $d >= 1; $d--) {
                $this->day($today->subDays($d)->toDateString(), $d, $cashiers, $owner, $items, $tables);
            }
        } finally {
            Carbon::setTestNow();
            Auth::logout();
            DB::table('notifications')->whereNotIn('id', $keep)->delete();
        }
    }

    public function exists(): bool
    {
        return Order::whereRaw('idempotency_key::text like ?', [self::TAG.'%'])->exists();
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
        return sprintf(self::TAG.'%04x-4000-8000-%012x', $kind, ++$this->keys);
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
        foreach ($items->sortBy(fn () => mt_rand())->take(mt_rand(1, 4)) as $item) {
            $choices = $item->optionGroups->filter->isRequired()->map(fn ($g) => $g->choices->first()->id)->values()->all();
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
            OrderService::voidLines($order, $order->lines->modelKeys(), 'Customer left', $cashier, $owner);

            return;
        }

        $discount = mt_rand(1, 100) <= 12;
        $lineDiscounts = $discount && mt_rand(0, 1) ? [$order->lines->first()->id => ['type' => 'percent', 'value' => 10]] : [];
        $billDiscount = $discount && ! $lineDiscounts ? ['type' => 'percent', 'value' => 5] : null;
        $gross = $order->lines->sum(fn ($l) => $l->qty * $l->unit_price);
        $received = (int) (ceil($gross * 1.1 / 10000) * 10000); // cash handed over, rounded up; always covers tax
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
            PaymentService::cancelTakeaway($payment, 'Customer changed mind', $cashier, $owner);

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
