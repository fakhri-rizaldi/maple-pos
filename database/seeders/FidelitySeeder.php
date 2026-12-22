<?php

namespace Database\Seeders;

use App\Models\Attendance;
use App\Models\AttendanceDayChange;
use App\Models\BannerSlide;
use App\Models\Bill;
use App\Models\Bundle;
use App\Models\Customer;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\InsightCard;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Opname;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ParameterValue;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Table;
use App\Models\Unit;
use App\Models\User;
use App\Services\Customers;
use App\Services\Insights\Params;
use App\Services\Numbers;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Test-only fixture for the design-fidelity diffs: the demo world (menu, tables, ingredients, suppliers) plus the design's sample user. Not part of DatabaseSeeder. */
class FidelitySeeder extends Seeder
{
    public function run(): void
    {
        // Creates a known-credential user (tazrin.nahar / 123456): never outside tests.
        abort_unless(app()->environment('testing'), 500, 'FidelitySeeder only runs in the testing environment.');

        $this->call(DemoSeeder::class);

        User::create(['name' => 'Tazrin Nahar', 'username' => 'tazrin.nahar', 'pin' => '123456'])->assignRole('Kasir');
    }

    /** Extra rows one screenshot needs, on top of run(). Later screens add their keys here. */
    public static function state(string $key): void
    {
        match ($key) {
            'login-desktop-default', 'login-tablet-default' => null,
            // The test submits one wrong PIN on top of 2 earlier failures: "Incorrect PIN. 2 attempts left."
            'login-desktop-error' => User::where('username', 'tazrin.nahar')->update(['failed_pin_attempts' => 2]),
            // The shell diff signs in as the design's sample user; the dashboard body is masked.
            'shell-dashboard' => self::admin(),
            'dashboard-before-clock-in' => self::dashboard(false),
            'dashboard-shift-active' => self::dashboard(true),
            'pos-order-at-cashier', 'pos-takeaway-order-at-cashier', 'pos-incoming-orders', 'pos-open-bills', 'pos-ready-panel' => self::pos(),
            // Table 2's order is still cooking; the test marks it Ready while the page is open.
            'pos-ready-toast' => self::pos(cooking: '#MK10264'),
            'pos-payment-cash' => self::pos(pay: 'cash'),
            'pos-split-by-item', 'pos-split-equally', 'pos-split-pay-share', 'pos-split-all-paid' => self::pos(split: true),
            'pos-payment-with-discount' => self::pos(pay: 'takeaway'),
            'pos-takeaway-paid' => tap(self::pos(pay: 'takeaway'), fn () => Numbers::next('pickup', null, 17)), // T-018 as in the design
            'menu-all-items', 'menu-add-item', 'menu-edit-details', 'menu-edit-recipe' => self::menu(),
            'menu-bundles', 'menu-edit-bundle' => self::bundles(),
            'ingredients-all', 'ingredients-edit', 'suppliers-all', 'suppliers-detail' => self::inventory(),
            'opname-list', 'opname-count', 'opname-review' => self::opname(),
            'goods-receipts-all', 'goods-receipts-new' => self::stock(false),
            'stock-history' => self::stock(true),
            'tables-all', 'tables-edit', 'tables-print' => self::tables(),
            'parameters', 'parameters-add-unit' => self::parameters(),
            'users-all', 'users-edit', 'users-reset-pin' => self::staff(true),
            'access-roles', 'access-add-role' => self::staff(false),
            'kitchen-columns' => self::kitchen(true),
            // Six tickets; T-018 arrives while the page is open (state 'kitchen-arrival').
            'kitchen-new-order' => self::kitchen(false),
            'kitchen-arrival' => self::kitchenTicket('#MK10270', 'pending', 'takeaway', null, 'Dimas', 'T-018', '14:34:55', [[2, 'Cheese Burger', 'Burger: no onion, extra cheese'], [2, 'Iced Orange', null], [1, 'Strawberry Cupcake', null]]),
            'settings-general', 'settings-printer-receipt' => self::settings($key),
            'settings-banner', 'settings-banner-edit-slide' => self::banner(),
            // The design's Admin is the Owner here: the matrix has the three role columns of the design and the Owner fixed on Bell rows.
            'settings-notifications' => User::firstWhere('username', 'tazrin.nahar')->syncRoles('Owner'),
            'notifications-owner-bell' => (function () {
                self::dashboard(true);
                self::bell();
            })(),
            // The popups come from real Notify events fired by the test; the design's cashier (Kasir) is ticked for all three.
            'notifications-cashier-popups' => self::pos(),
            'orders-all', 'orders-detail' => self::orders(false),
            // The void dialog of the design opens on #MK10266 while it is still cooking.
            'orders-void' => self::orders(true),
            'shifts-all' => self::shifts(),
            'customers-all', 'customers-detail', 'customers-remove-data' => self::customers(),
            'sales-report', 'sales-custom-range' => self::sales(),
            'attendance-overview', 'attendance-current-week', 'attendance-staff-detail', 'attendance-change-shift' => self::attendance($key),
            'insights' => self::insights(),
            'queue-tv' => self::queue(),
            'queue-ready' => Order::firstWhere('number', '#MK103015')->forceFill(['status' => 'ready', 'ready_at' => CarbonImmutable::parse('2026-12-10 14:31:30', 'Asia/Jakarta')])->save(),
        };
    }

    /**
     * Customers sample at 14:40 on Thursday 10 Dec 2026, signed in as an Admin: the design's rows (Kevin Tan 22 visits ... Melati 1 visit; the design's name-only
     * Melati gets a phone, as a guest without one is not a customer), Arif Hasan's four recent visits and favourites (Cheese Burger x11, Iced Orange x9, French Fries x5).
     * Every visit is a paid bill with one payment; the visits before the specified ones are spread back at three-day steps.
     */
    private static function customers(): void
    {
        $at = fn (string $day, string $time) => CarbonImmutable::parse("$day $time", 'Asia/Jakarta');
        Carbon::setTestNow($at('2026-12-10', '14:40'));
        CarbonImmutable::setTestNow($at('2026-12-10', '14:40'));
        self::admin();
        Table::each(fn (Table $t) => $t->update(['name' => 'Table '.substr($t->name, 1)]));
        $user = User::firstWhere('username', 'tazrin.nahar');
        $shift = Shift::forceCreate(['opened_by' => $user->id, 'opened_at' => $at('2026-09-01', '08:00'), 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid()]);
        $n = 0;
        // One paid visit: the bill, its order and lines (qty, dish), and the payment of $total.
        $visit = function (Customer $c, string $day, string $time, ?string $table, int $total, array $lines) use (&$n, $at, $shift, $user) {
            $when = $at($day, $time);
            $bill = Bill::forceCreate(['number' => 'FB-C'.++$n, 'type' => $table ? 'dine_in' : 'takeaway', 'table_id' => $table ? Table::firstWhere('name', $table)->id : null, 'guest_name' => $c->name, 'guest_phone' => '0'.substr($c->phone, 2),
                'status' => 'paid', 'business_date' => $day, 'opened_at' => $when, 'customer_id' => $c->id]);
            $paymentId = DB::table('payments')->insertGetId(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => $user->id, 'idempotency_key' => (string) Str::uuid(),
                'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => $when->addMinutes(5)]);
            $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => '#CU'.$n, 'source' => 'cashier', 'status' => $table ? 'served' : 'picked_up', 'created_at' => $when, 'updated_at' => $when]);
            foreach ($lines as [$qty, $dish]) {
                $item = MenuItem::firstWhere('name', $dish);
                $order->lines()->forceCreate(['menu_item_id' => $item->id, 'name' => $dish, 'qty' => $qty, 'unit_price' => $item->price, 'options' => [], 'choice_ids' => [], 'payment_id' => $paymentId]);
            }
        };
        // name, phone, first seen, total spent, visits as [day, time, table, total, lines] (the last ones are the older, generic visits), then the filler
        // visits [count, newest day to count back from, step in days, lines of each].
        $arifLines = [[[1, 'Cheese Burger'], [1, 'Iced Orange']], [[1, 'Cheese Burger'], [1, 'Iced Orange'], [1, 'French Fries']], [[1, 'Cheese Burger'], [1, 'Iced Orange']], [[1, 'Cheese Burger'], [1, 'Iced Orange'], [1, 'French Fries']],
            [[1, 'Cheese Burger'], [1, 'Iced Orange'], [1, 'French Fries']], [[1, 'Cheese Burger'], [1, 'French Fries']], [[1, 'Garden Salad']], [[1, 'Garden Salad']], [[1, 'Garden Salad']], [[1, 'Garden Salad']]];
        $people = [
            ['Kevin Tan', '0878 5566 7788', '2026-10-05', 3_410_000, [['2026-12-09', '19:40', 'Table 8']], 'Chicken Biryani', 22],
            ['Arif Hasan', '0812 7788 9900', '2026-09-12', 1_284_000, [['2026-12-10', '12:10', 'Table 3', 49_500, [[1, 'Cheese Burger'], [1, 'Iced Orange']]], ['2026-12-06', '19:00', 'Table 4', 172_700, [[2, 'Cheese Burger'], [2, 'Iced Orange'], [1, 'French Fries']]],
                ['2026-11-29', '13:00', null, 38_500, [[1, 'Cheese Burger']]], ['2026-11-22', '18:30', 'Table 7', 66_000, [[1, 'Cheese Burger'], [1, 'Iced Orange']]]], 'Cheese Burger', 14],
            ['Joko Susilo', '0813 2244 6688', '2026-11-01', 1_962_000, [['2026-12-10', '11:30', 'Table 1']], 'Margherita Pizza', 9],
            ['Dimas Putra', '0857 1122 3344', '2026-11-10', 702_000, [['2026-12-10', '14:36', null]], 'Cheese Burger', 6],
            ['Rina Kartika', '0838 9090 1212', '2026-11-25', 241_000, [['2026-12-10', '10:58', null]], 'Iced Orange', 3],
            ['Putri Ayu', '0819 3030 4040', '2026-12-01', 186_000, [['2026-12-08', '15:00', 'Table 5']], 'Strawberry Cupcake', 2],
            ['Melati', '0821 5500 1313', '2026-12-10', 98_000, [['2026-12-10', '13:20', 'Table 2']], 'French Fries', 1],
        ];
        foreach ($people as [$name, $phone, $since, $spent, $known, $fav, $count]) {
            $c = Customer::forceCreate(['name' => $name, 'phone' => Customers::normalizePhone($phone), 'first_seen_at' => $at($since, '10:00')]);
            $c->forceFill(['note' => $name === 'Arif Hasan' ? 'Likes the window table · burger without onion' : null])->save();
            $rows = [];
            foreach ($known as $k) {
                $rows[] = [$k[0], $k[1], $k[2], $k[3] ?? null, $k[4] ?? [[1, $fav]]];
            }
            // Filler visits: back from just before the oldest known one (Arif: from 19 Nov to his first day, 12 Sep).
            $filler = $count - count($known);
            $oldest = collect($known)->pluck(0)->min();
            for ($i = 0; $i < $filler; $i++) {
                $day = $name === 'Arif Hasan' ? $at('2026-11-19', '12:00')->subDays((int) round($i * 68 / ($filler - 1))) : $at($oldest, '12:00')->subDays(3 * ($i + 1));
                $rows[] = [$day->toDateString(), '12:00', 'Table '.(1 + $i % 7), null, $name === 'Arif Hasan' ? $arifLines[$i] : [[1, $fav]]];
            }
            // The unset totals share what is left of the design's total spent.
            $left = $spent - collect($rows)->sum(fn ($r) => $r[3] ?? 0);
            $open = collect($rows)->filter(fn ($r) => $r[3] === null)->count();
            $given = 0;
            $lastOpen = array_key_last(array_filter($rows, fn ($r) => $r[3] === null));
            foreach ($rows as $j => [$day, $time, $table, $total, $lines]) {
                $isLast = $j === $lastOpen;
                $amount = $total ?? ($isLast ? $left - $given : intdiv($left, $open));
                $total === null && $given += $amount;
                $visit($c, $day, $time, $table, $amount, $lines);
            }
        }
    }

    /**
     * Order History sample at 14:36 on Thursday 10 Dec 2026: 124 orders (96 dine in, 28 takeaway; 117 completed, 4 open, 2 voided, 1 refunded), gross Rp 8.420.000,
     * voids Rp 96.000 (1 written off as waste), 1 refund of Rp 60.000, and the design's 8 newest rows. $cookingVoid keeps #MK10266 cooking so its void dialog can open.
     */
    private static function orders(bool $cookingVoid): void
    {
        $at = fn (string $time) => CarbonImmutable::parse("2026-12-10 $time", 'Asia/Jakarta');
        Carbon::setTestNow($at('14:36'));
        CarbonImmutable::setTestNow($at('14:36'));

        Table::each(fn (Table $t) => $t->update(['name' => 'Table '.substr($t->name, 1)]));
        $user = User::firstWhere('username', 'tazrin.nahar');
        $item = MenuItem::firstWhere('name', 'Chicken Biryani');
        $cash = DB::table('payment_methods')->where('name', 'Cash')->value('id');
        $shift = Shift::forceCreate(['opened_by' => $user->id, 'opened_at' => $at('04:30'), 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid(), 'closed_by' => $user->id, 'closed_at' => $at('14:00'), 'counted_cash' => 0, 'expected_cash' => 0, 'difference' => 0]);
        $n = 0;

        // [qty, name, unit price]; $state: open | paid | refunded | voided. Returns the order.
        $make = function (string $number, string $time, string $type, ?string $table, string $guest, array $lines, string $state, ?int $paid = null, array $extra = [], ?Bill $bill = null) use (&$n, $at, $item, $cash, $shift, $user) {
            $bill ??= Bill::forceCreate(['number' => 'FB-'.++$n, 'type' => $type, 'table_id' => $table ? Table::firstWhere('name', $table)->id : null, 'guest_name' => $guest, 'guest_phone' => $extra['phone'] ?? null,
                'status' => ['open' => 'open', 'paid' => 'paid', 'refunded' => 'cancelled', 'voided' => 'cancelled'][$state], 'business_date' => '2026-12-10', 'pickup_number' => $extra['pickup'] ?? null, 'opened_at' => $at($time)]);
            $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => $number, 'source' => $extra['source'] ?? 'cashier', 'status' => $extra['status'] ?? ($state === 'voided' ? 'voided' : ($state === 'open' ? 'served' : ($type === 'takeaway' ? 'picked_up' : 'served'))),
                'created_by' => $user->id, 'accepted_by' => $user->id, 'accepted_at' => $at($extra['accepted'] ?? $time), 'cooking_at' => isset($extra['cooking']) ? $at($extra['cooking']) : null, 'ready_at' => isset($extra['ready']) ? $at($extra['ready']) : null,
                'done_at' => isset($extra['done']) ? $at($extra['done']) : null, 'created_at' => $at($time), 'updated_at' => $at($time)]);
            $payment = $paid === null ? null : Payment::forceCreate(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => $cash, 'user_id' => $user->id, 'idempotency_key' => (string) Str::uuid(),
                'subtotal' => intdiv($paid * 10, 11), 'tax' => $paid - intdiv($paid * 10, 11), 'total' => $paid, 'received' => $paid, 'change' => 0, 'created_at' => $at($time),
                ...($state === 'refunded' ? ['refunded_at' => $at($time), 'refunded_by' => $user->id, 'refund_approved_by' => $user->id, 'refund_reason' => 'Guest changed their mind', 'refund_shift_id' => $shift->id] : [])]);
            foreach ($lines as [$qty, $name, $price]) {
                $order->lines()->forceCreate(['menu_item_id' => MenuItem::firstWhere('name', $name)?->id ?? $item->id, 'name' => $name, 'qty' => $qty, 'unit_price' => $price, 'options' => [], 'choice_ids' => [],
                    'payment_id' => $payment?->id, ...(in_array($state, ['voided', 'refunded'], true) ? ['voided_at' => $at($time), 'void_reason' => 'Guest cancelled', 'voided_by' => $user->id] : [])]);
            }

            return $order;
        };
        $dish = fn (int $qty, int $total) => [[$qty, 'Chicken Biryani', intdiv($total * 10, 11 * $qty)]];

        $make('#MK10270', '14:36', 'takeaway', null, 'Dimas', [[2, 'Cheese Burger', 35000], [2, 'Iced Orange', 25000], [1, 'Strawberry Cupcake', 28000]], 'paid', 162800, ['pickup' => 'T-018']);
        if ($cookingVoid) {
            $o = $make('#MK10266', '14:20', 'dine_in', 'Table 7', 'Rafi Ahmed', [[2, 'Cheese Burger', 35000], [1, 'French Fries', 22000]], 'open', null, ['source' => 'qr', 'status' => 'cooking', 'cooking' => '14:25']);
        } else {
            $o = $make('#MK10266', '14:20', 'dine_in', 'Table 7', 'Rafi Ahmed', [[1, 'French Fries', 22000], [2, 'Iced Water', 0]], 'voided', null, ['cooking' => '14:25']);
        }
        // Table 4: this order is served and unpaid; a second, older order on the same bill brings what is due to Rp 296.000.
        $t4 = $make('#MK10265', '13:05', 'dine_in', 'Table 4', 'Tazrin Nahar', [[1, 'Margherita Pizza', 55000], [2, 'Iced Orange', 25000], [1, 'Chicken Biryani', 45000]], 'open', null,
            ['source' => 'qr', 'phone' => '0812 3456 7890', 'accepted' => '13:06', 'cooking' => '13:07', 'ready' => '13:19', 'done' => '13:24']);
        $make('#MK10261', '10:30', 'dine_in', null, 'Tazrin Nahar', [[1, 'Creamy Alfredo Pasta', 119100]], 'open', null, [], $t4->bill);
        $make('#MK10262', '12:40', 'dine_in', 'Table 6', 'Nadia Islam', $dish(2, 212000), 'paid', 212000);
        $make('#MK10259', '12:10', 'dine_in', 'Table 3', 'Arif Hasan', $dish(1, 49500), 'paid', 49500);
        $make('#MK10257', '11:52', 'takeaway', null, 'Sari', $dish(2, 60000), 'refunded', 60000, ['pickup' => 'T-014', 'status' => 'voided']);
        $make('#MK10255', '11:30', 'dine_in', 'Table 1', 'Joko', $dish(6, 318000), 'paid', 318000);
        $make('#MK10251', '10:58', 'takeaway', null, 'Rina', $dish(3, 98000), 'paid', 98000, ['pickup' => 'T-012']);

        // 115 older orders: 25 takeaway, 2 open, 1 voided (74.000), the rest paid (112 × 67.000, one of 82.700).
        for ($i = 0; $i < 115; $i++) {
            $time = $at('05:00')->addMinutes($i * 3)->format('H:i');
            $take = $i < 25;
            $number = sprintf('#MK0%04d', $i + 1);
            $name = 'Guest '.($i + 1);
            $table = 'Table '.[5, 2, 3, 5, 6][$i % 5];
            $pickup = ['pickup' => sprintf('T-%03d', $i + 1)];
            if ($i === 100 || $i === 101) {
                $make($number, $time, 'dine_in', 'Table '.($i === 100 ? 8 : 9), $name, $dish(1, 67000), 'open');
            } elseif ($i === 102) {
                $make($number, $time, 'dine_in', 'Table 10', $name, [[1, 'Chicken Biryani', 74000]], 'voided');
            } else {
                $make($number, $time, $take ? 'takeaway' : 'dine_in', $take ? null : $table, $name, $dish(1, 67000), 'paid', $i === 50 ? 82700 : 67000, $take ? $pickup : []);
            }
        }
        // The Waste (void) card: the 14:20 void wrote its stock off.
        $line = OrderLine::where('name', 'French Fries')->first();
        $ingredient = Ingredient::first();
        $cookingVoid || StockMovement::forceCreate(['ingredient_id' => $ingredient->id, 'type' => 'waste_void', 'qty_change' => 0, 'balance_after' => $ingredient->stock_qty, 'unit_cost' => 0,
            'reference_type' => $line->getMorphClass(), 'reference_id' => $line->id, 'note' => 'Waste (void) · 1 × French Fries', 'created_at' => $at('14:25')]);
    }

    /**
     * Shift Logs sample at 14:32 on Thursday 10 Dec 2026: the design's six shifts (the cards of the design count 12 shifts and Rp 52.680.000, which its six rows cannot add up to).
     * The viewer is an Owner so the log shows every cashier.
     */
    private static function shifts(): void
    {
        $at = fn (string $day, string $time) => CarbonImmutable::parse("2026-12-$day $time", 'Asia/Jakarta');
        Carbon::setTestNow($at('10', '14:32'));
        CarbonImmutable::setTestNow($at('10', '14:32'));

        $tazrin = User::firstWhere('username', 'tazrin.nahar');
        $tazrin->syncRoles('Owner');
        $rafi = User::create(['name' => 'Rafi Ahmed', 'username' => 'rafi.ahmed', 'pin' => '123456'])->assignRole('Kasir');
        $nadia = User::create(['name' => 'Nadia Islam', 'username' => 'nadia.islam', 'pin' => '123456'])->assignRole('Kasir');
        $n = 0;
        // [cashier, day, from, to (null = open), cash sales, expected, counted]
        foreach ([[$tazrin, '10', '08:00', null, 8_420_000, 0, null], [$rafi, '09', '16:00', '23:05', 9_115_000, 2_310_000, 2_310_000], [$tazrin, '09', '08:00', '16:02', 7_960_000, 1_740_000, 1_725_000],
            [$nadia, '08', '16:00', '23:10', 8_870_000, 2_105_000, 2_110_000], [$rafi, '08', '12:00', '20:00', 6_540_000, 1_480_000, 1_480_000], [$tazrin, '08', '08:00', '12:00', 3_210_000, 860_000, 860_000]] as [$who, $day, $from, $to, $sales, $expected, $counted]) {
            $shift = Shift::forceCreate(['opened_by' => $who->id, 'opened_at' => $at($day, $from), 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid(),
                ...($to ? ['closed_by' => $who->id, 'closed_at' => $at($day, $to), 'expected_cash' => $expected, 'counted_cash' => $counted, 'difference' => $counted - $expected] : [])]);
            $bill = Bill::forceCreate(['number' => 'FB-'.++$n, 'type' => 'takeaway', 'guest_name' => 'Guest', 'status' => 'paid', 'business_date' => "2026-12-$day", 'opened_at' => $at($day, $from)]);
            DB::table('payments')->insert(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => $who->id, 'idempotency_key' => (string) Str::uuid(), 'subtotal' => $sales, 'total' => $sales, 'received' => $sales, 'created_at' => $at($day, $from)]);
        }
    }

    /**
     * Sales Report sample at 14:32 on Thursday 10 Dec 2026: 1-10 Dec has 1.186 orders (913 dine in), gross Rp 84,6 jt and net Rp 81,9 jt (2 refunds of Rp 60.000 on 3 Dec),
     * 21-30 Nov the baseline for +12% / +11% / +8% / +3%, daily net sales in the design's bar proportions, and the design's five top items.
     */
    private static function sales(): void
    {
        $at = fn (string $d, string $t = '12:00') => CarbonImmutable::parse("$d $t", 'Asia/Jakarta');
        Carbon::setTestNow($at('2026-12-10', '14:32'));
        CarbonImmutable::setTestNow($at('2026-12-10', '14:32'));
        self::admin();
        $user = User::firstWhere('username', 'tazrin.nahar');
        $shift = Shift::forceCreate(['opened_by' => $user->id, 'opened_at' => $at('2026-11-20', '08:00'), 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid()]);

        $cur = [58, 64, 52, 70, 92, 100, 74, 61, 68, 80];
        $prev = array_map(fn ($v) => (int) round($v * (719 / 1.11) / 619), [52, 49, 60, 55, 71, 87, 66, 58, 57, 64]);
        // [dates, percent of the tallest bar, orders, refunds paid on the 3rd day, discount ratio, net sales of the period]
        $periods = [[array_map(fn ($i) => sprintf('2026-12-%02d', $i), range(1, 10)), $cur, 1186, 120_000, 0.0315, 81_900_000], [array_map(fn ($i) => sprintf('2026-11-%02d', $i), range(21, 30)), $prev, 1098, 0, 0.02385, 73_780_000]];
        $n = 0;
        $first = [];
        foreach ($periods as [$days, $pcts, $orders, $refunds, $discount, $net]) {
            $counts = array_map(fn ($p) => intdiv($p * $orders, array_sum($pcts)), $pcts);
            $counts[5] += $orders - array_sum($counts);
            foreach ($days as $i => $date) {
                $total = (int) round($pcts[$i] * $net / array_sum($pcts)) + ($i === 2 ? $refunds : 0);
                $fixed = $refunds && $i === 2 ? 2 : 0;
                $rest = $total - $fixed * 60_000;
                for ($k = 0; $k < $counts[$i]; $k++, $n++) {
                    $refunded = $k < $fixed; // the refunded payments are Rp 60.000 each; the rest of the day shares what is left
                    $paid = $refunded ? 60_000 : intdiv($rest, $counts[$i] - $fixed) + ($k === $fixed ? $rest % ($counts[$i] - $fixed) : 0);
                    $off = (int) round($paid * $discount);
                    $when = $at($date, sprintf('%02d:%02d', 8 + intdiv($k * 12, $counts[$i]), $k % 60));
                    $bill = Bill::forceCreate(['number' => 'FB-'.$n, 'type' => $n < 913 || $date < '2026-12-01' ? 'dine_in' : 'takeaway', 'guest_name' => 'Guest', 'status' => 'paid', 'business_date' => $date, 'opened_at' => $when]);
                    $id = DB::table('payments')->insertGetId(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => $user->id, 'idempotency_key' => (string) Str::uuid(),
                        'subtotal' => $paid + $off, 'bill_discount_type' => $off ? 'amount' : null, 'bill_discount_value' => $off, 'bill_discount_amount' => $off, 'total' => $paid, 'received' => $paid, 'created_at' => $when,
                        ...($refunded ? ['refunded_at' => $when->addHour(), 'refund_shift_id' => $shift->id, 'refunded_by' => $user->id, 'refund_approved_by' => $user->id, 'refund_reason' => 'Changed mind'] : [])]);
                    $first[$date][$k] = [$id, $bill->id];
                }
            }
        }
        // The five top items: one big order each, on a payment of 6 Dec. Net sales are what the design shows (qty, Rp jt).
        foreach ([['Chicken Biryani', 214, 9_600_000, 'food-biryani'], ['Cheese Burger', 198, 6_900_000, 'food-burger'], ['Iced Orange', 176, 4_400_000, 'cat-drinks'], ['Margherita Pizza', 121, 6_700_000, 'food-pizza'], ['French Fries', 117, 2_600_000, 'cat-snacks']] as $i => [$name, $qty, $revenue, $asset]) {
            // The design's thumbnails are its own photos (not the cleaned-up menu cut-outs).
            if (is_file($photo = base_path("../maple-design-system-work/assets/$asset.png"))) {
                Storage::disk('public')->put("menu/sales-$i.png", file_get_contents($photo));
                MenuItem::firstWhere('name', $name)->forceFill(['photo_path' => "menu/sales-$i.png"])->save();
            }
            [$paymentId, $billId] = $first['2026-12-06'][$i + 5];
            $order = Order::forceCreate(['bill_id' => $billId, 'number' => '#SR'.($i + 1), 'source' => 'cashier', 'status' => 'served', 'created_at' => $at('2026-12-06'), 'updated_at' => $at('2026-12-06')]);
            $unit = (int) ceil($revenue / $qty);
            $order->lines()->forceCreate(['menu_item_id' => ($m = MenuItem::firstWhere('name', $name))->id, 'name' => $name, 'qty' => $qty, 'unit_price' => $unit, 'discount_amount' => $qty * $unit - $revenue, 'options' => [], 'choice_ids' => [], 'payment_id' => $paymentId]);
        }
    }

    /**
     * Insights on Thursday 10 Dec 2026: the run of Monday 7 Dec with the design's figures (Rp jt), busy hours and staffing, its texts in English.
     * Sunday's block is one kitchen short instead of "as scheduled": the page lists blocks that are off.
     */
    private static function insights(): void
    {
        $at = fn (string $when) => CarbonImmutable::parse("2026-12-$when", 'Asia/Jakarta');
        Carbon::setTestNow($at('10 22:30'));
        CarbonImmutable::setTestNow($at('10 22:30'));
        self::admin();
        $user = User::firstWhere('username', 'tazrin.nahar');
        $shift = Shift::forceCreate(['opened_by' => $user->id, 'opened_at' => $at('04 08:00'), 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid()]);
        foreach (['04' => 9.1, '05' => 8.4, '06' => 10.2, '07' => 11.4, '08' => 8.4, '09' => 6.9, '10' => 7.7] as $day => $jt) {
            $bill = Bill::forceCreate(['number' => "FI-$day", 'type' => 'dine_in', 'guest_name' => 'Guest', 'status' => 'paid', 'business_date' => "2026-12-$day", 'opened_at' => $at("$day 12:00")]);
            DB::table('payments')->insert(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => $user->id, 'idempotency_key' => (string) Str::uuid(), 'subtotal' => $jt * 1e6, 'total' => $jt * 1e6, 'received' => $jt * 1e6, 'created_at' => $at("$day 12:00")]);
        }

        $run = function (string $day, array $result, array $sales) {
            $id = DB::table('insight_runs')->insertGetId(['kind' => 'weekly', 'status' => 'success', 'business_date' => "2026-$day", 'params' => json_encode((new Params)->all()), 'result' => json_encode($result), 'text_source' => 'gemini',
                'started_at' => CarbonImmutable::parse("2026-$day 05:00", 'Asia/Jakarta'), 'finished_at' => CarbonImmutable::parse("2026-$day 05:00", 'Asia/Jakarta')]);
            foreach ($sales as $date => [$value, $low, $high]) {
                DB::table('insight_forecasts')->insert(['run_id' => $id, 'date' => "2026-12-$date", 'metric' => 'sales', 'value' => $value * 1e6, 'low' => $low * 1e6, 'high' => $high * 1e6]);
            }

            return $id;
        };
        $heat = ['0011112232110', '0011112232210', '0112112332210', '0112122343210', '0112122344321', '1223333444432', '1223333433221'];
        $block = fn (string $day, string $start, string $end, array $needed, array $diff) => ['date' => "2026-12-$day", 'start' => $start, 'end' => $end, 'orders_per_hour' => 20, 'needed' => array_combine(['cashier', 'kitchen'], $needed), 'scheduled' => null, 'diff' => array_combine(['cashier', 'kitchen'], $diff)];
        $run('11-30', [], ['07' => [9.5, 8.5, 10.5]]);
        $id = $run('12-07', [
            'missing' => null, 'history_weeks' => 12, 'accuracy_pct' => 8, 'confidence' => 'high',
            'heatmap' => ['missing' => null, 'weeks' => 8, 'levels' => 5, 'hours' => range(10, 22), 'rows' => array_map(fn ($row, $i) => ['weekday' => $i + 1, 'open' => true, 'cells' => array_map(fn ($l) => ['orders' => $l * 4.5, 'level' => (int) $l], str_split($row))], $heat, array_keys($heat))],
            'staffing' => [$block('11', '18:00', '22:00', [2, 3], [0, 1]), $block('12', '14:00', '22:00', [2, 3], [1, 1]), $block('13', '12:00', '20:00', [2, 2], [0, 1]), $block('14', '10:00', '18:00', [1, 1], [-1, 0])],
        ], ['08' => [8.9, 8, 9.8], '09' => [7.5, 6.6, 8.4], '11' => [9.6, 8.6, 10.6], '12' => [11.8, 10.5, 13.1], '13' => [10.4, 9.2, 11.6], '14' => [7.4, 6.4, 8.4], '15' => [7.9, 6.9, 8.9], '16' => [8.3, 7.2, 9.4], '17' => [9.1, 7.9, 10.3]]);
        foreach ([
            ['opportunity', 'opportunity', 'high', '78% of Burger orders also add an Iced Orange', 'Together they cost Rp 60.000. Offer them as one bundle to sell more drinks with every burger.', ['orders_a' => 412]],
            ['warning', 'warning', 'high', 'Cheddar slice runs out on Sat 12 Dec', 'About 9 pcs a day are expected to be used and 18 pcs are left. Order it on Fri 11 Dec at the latest.', []],
            ['risk', 'risk_cost', 'medium', 'Margin on Cheese Burger fell from 61% to 54%', 'Ground beef costs 12% more than 30 days ago. Look at the price (Rp 35.000) or the patty size.', []],
            ['info', 'busiest', 'medium', 'Saturday looks like the busiest day', 'Net sales of about Rp 11,8 jt are expected, 23% above the average day. Plan one more person in the kitchen.', []],
        ] as $sort => [$type, $template, $confidence, $title, $body, $numbers]) {
            InsightCard::forceCreate(['run_id' => $id, 'sort' => $sort, 'type' => $type, 'score' => 0, 'confidence' => $confidence, 'payload' => ['template' => $template, 'facts' => [], 'money' => [], 'numbers' => $numbers, 'ids' => []], 'title' => $title, 'body' => $body, 'source' => 'gemini']);
        }
    }

    /** The design header reads "Admin": the sample user is an Admin with every permission. */
    /**
     * Attendance at 14:40 on Thursday 10 Dec 2026, the design's five staff signed in as Tazrin (Kasir, who also holds the attendance permissions, so her row is the highlighted one).
     * Week 1 (1-7 Dec) is whole: every worked day is exactly 8h, except Tazrin's in the staff-detail state, which uses the design's log times. Week 2 stops at today.
     * The design's own sums do not add up (208h for five people at 48/48/32/48/48 and a month to date below one week's hours), so these figures are the real ones.
     */
    private static function attendance(string $key): void
    {
        $now = CarbonImmutable::parse('2026-12-10 14:40', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $fixture = User::firstWhere('username', 'tazrin.nahar');
        $fixture->syncRoles([]);
        $fixture->delete();
        User::firstWhere('username', 'tazrin')->update(['username' => 'tazrin.nahar']);
        User::firstWhere('username', 'tazrin.nahar')->givePermissionTo('staff.attendance', 'staff.shifts', 'reports.export', 'master.users');
        User::where('username', 'hendra')->update(['is_active' => false]); // the design lists five staff

        $plan = ['tazrin.nahar' => ['08:00', '16:00'], 'rafi' => ['16:00', '23:00'], 'nadia' => ['12:00', '20:00'], 'budi' => ['08:00', '16:00'], 'sari' => ['14:00', '22:00']];
        $log = ['01' => ['07:57', '16:01'], '02' => ['07:59', '16:04'], '03' => ['08:09', '16:10'], '04' => ['07:56', '16:02'], '06' => ['07:58', '16:40'], '07' => ['07:55', '16:00']]; // the staff sheet's rows
        // user => [day => in time | [in, out] | null for still clocked in | 'off' | 'leave']; a plain time is a full 8h day.
        $days = [
            'tazrin.nahar' => ['01' => '08:00', '02' => '08:00', '03' => '08:09', '04' => '08:00', '05' => 'off', '06' => '08:00', '07' => '08:00', '08' => '08:08', '09' => '08:00', '10' => null],
            'rafi' => ['01' => '16:00', '02' => '16:00', '03' => '16:00', '04' => 'off', '05' => '16:00', '06' => '16:00', '07' => '16:00', '08' => '16:00', '09' => 'off', '10' => ['13:50', '14:30']],
            'nadia' => ['01' => '12:00', '02' => 'off', '03' => '12:00', '04' => '12:00', '05' => '12:00', '06' => 'leave', '07' => 'leave', '08' => '12:00', '09' => '12:00'],
            'budi' => ['01' => '08:00', '02' => '08:00', '03' => '08:00', '04' => '08:00', '05' => 'off', '06' => '08:00', '07' => '08:07', '08' => '08:00', '09' => '08:00', '10' => null],
            'sari' => ['01' => 'off', '02' => '14:00', '03' => '14:00', '04' => '14:00', '05' => '14:00', '06' => '14:00', '07' => '14:00', '08' => 'off', '09' => '14:00', '10' => ['14:12', null]],
        ];
        $at = fn (string $d, string $t) => CarbonImmutable::parse("2026-12-$d $t", 'Asia/Jakarta');
        foreach ($plan as $username => [$start, $end]) {
            $u = User::firstWhere('username', $username);
            $u->schedules()->create(['effective_from' => '2026-01-01', 'start' => $start, 'end' => $end, 'days_off' => []]);
            foreach ($days[$username] as $d => $v) {
                if ($v === 'off' || $v === 'leave') {
                    AttendanceDayChange::create(['user_id' => $u->id, 'date' => "2026-12-$d", 'kind' => $v]);

                    continue;
                }
                $in = is_array($v) ? $v[0] : ($v ?? $start);
                $out = is_array($v) ? $v[1] : ($v === null ? null : $at($d, $in)->addHours(8)->format('Y-m-d H:i'));
                if ($key === 'attendance-staff-detail' && $username === 'tazrin.nahar' && isset($log[$d])) {
                    [$in, $out] = [$log[$d][0], "2026-12-$d {$log[$d][1]}"];
                }
                Attendance::forceCreate(['user_id' => $u->id, 'business_date' => "2026-12-$d", 'clock_in_at' => $at($d, $in), 'clock_out_at' => $out ? CarbonImmutable::parse(str_contains($out, '-') ? $out : "2026-12-$d $out", 'Asia/Jakarta') : null,
                    'scheduled_start' => $start, 'scheduled_end' => $end, 'kind' => 'regular']);
            }
        }
        // The week before (24-26 Nov): three late days of Tazrin, so week 1 shows one late day fewer.
        $t = User::firstWhere('username', 'tazrin.nahar');
        foreach (['24', '25', '26'] as $d) {
            Attendance::forceCreate(['user_id' => $t->id, 'business_date' => "2026-11-$d", 'clock_in_at' => CarbonImmutable::parse("2026-11-$d 08:20", 'Asia/Jakarta'), 'clock_out_at' => CarbonImmutable::parse("2026-11-$d 16:20", 'Asia/Jakarta'),
                'scheduled_start' => '08:00', 'scheduled_end' => '16:00', 'kind' => 'regular']);
        }
    }

    private static function admin(): void
    {
        Role::findOrCreate('Admin', 'web')->syncPermissions(Permission::all());
        User::firstWhere('username', 'tazrin.nahar')->syncRoles('Admin');
    }

    /**
     * Stock Opname samples on the inventory world (48 ingredients, stock Rp 18.640.000) at 22:00 on Saturday 12 Dec 2026: SO-0009..SO-0012 as the design lists them
     * (differences and net values are set per ingredient to land on its figures), and SO-0013, the Drinks count with 3 of 9 counted, whose nine
     * ingredients are the design's (renamed from nine fixture rows; the list and review screens do not show them).
     */
    private static function opname(): void
    {
        self::inventory();
        $now = CarbonImmutable::parse('2026-12-12 22:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $make = fn (string $name) => tap(User::create(['name' => $name, 'username' => Str::slug($name, '.'), 'pin' => '123456']), fn ($u) => $u->assignRole('Dapur'));
        $sari = $make('Sari Wulandari');
        $budi = $make('Budi Santoso');
        foreach (['Dropped, not recorded', 'Spoiled', 'Used, not recorded', 'Miscount last time'] as $reason) {
            ParameterValue::ensure('opname_reason', $reason);
        }

        // The drinks of the Counting screen: [fixture name => [new name, base unit, purchase unit, contains]].
        $units = Unit::pluck('id', 'symbol');
        $bottle = Unit::create(['name' => 'Bottle', 'symbol' => 'bottle', 'type' => 'count', 'factor' => 1, 'is_base' => true]);
        $drinks = [];
        foreach ([['Orange', 'Orange', 'g', 'Kg', 1000], ['Lemon', 'Lemon', 'pcs', 'Bag', 20], ['Syrup', 'Sugar syrup', 'ml', 'Bottle', 1000], ['Milk', 'Fresh milk', 'ml', 'Carton', 1000],
            ['Coffee beans', 'Coffee beans', 'g', 'Pack', 1000], ['Tea leaves', 'Tea bags', 'pcs', 'Box', 50], ['Sparkling water', 'Soda water', 'bottle', 'Crate', 24],
            ['Cocoa powder', 'Mint leaves', 'g', 'Pack', 100], ['Cola syrup', 'Ice cubes', 'kg', 'Bag', 5]] as [$old, $new, $unit, $pack, $contains]) {
            $i = Ingredient::firstWhere('name', $old);
            $i->update(['name' => $new, 'base_unit_id' => $unit === 'bottle' ? $bottle->id : $units[$unit]]);
            $i->purchaseUnits()->orderBy('id')->first()->update(['name' => $pack, 'contains_qty' => $contains]); // receipts point at it: edit in place
            $drinks[] = $i;
        }

        // [number, title, scope, status, who, created, ingredients, differences by ingredient name => qty, reasons by name]. Posted counts freeze expected, difference and cost.
        $all = Ingredient::orderBy('id')->get();
        $dairy = $all->where('category', 'Dairy')->take(6);
        $count = function (string $number, string $title, string $scope, string $status, User $by, string $created, $ingredients, array $diffs = [], array $reasons = [], bool $counted = true) use ($budi) {
            $at = CarbonImmutable::parse($created, 'Asia/Jakarta');
            $o = Opname::forceCreate(['number' => $number, 'title' => $title, 'scope' => $scope, 'status' => $status, 'user_id' => $by->id, 'created_at' => $at, 'updated_at' => $at,
                'submitted_at' => in_array($status, ['submitted', 'posted'], true) ? $at->addMinutes(20) : null, 'posted_at' => $status === 'posted' ? $at->addHours(1) : null, 'approved_by' => $status === 'posted' ? $budi->id : null]);
            foreach ($ingredients as $i) {
                $diff = $diffs[$i->name] ?? 0;
                $posted = $status === 'posted';
                $o->lines()->forceCreate(['ingredient_id' => $i->id, 'snapshot_qty' => $i->stock_qty, 'snapshot_movement_id' => 0, 'counted_qty' => $counted ? $i->stock_qty + $diff : null,
                    'expected_qty' => $posted ? $i->stock_qty : null, 'difference' => $posted ? $diff : null, 'unit_cost' => $posted ? $i->avg_cost : null, 'reason' => $diff != 0 ? ($reasons[$i->name] ?? 'Counting error') : null]);
            }

            return $o;
        };
        $count('SO-0009', 'Weekly kitchen count', 'All ingredients', 'posted', $budi, '2026-11-28 21:35', $all->take(47), ['Tomato' => 25, 'Carrot' => 50, 'Potato' => 40, 'Orange concentrate' => 10]);
        $count('SO-0010', 'Spot check · dairy', 'Dairy', 'posted', $budi, '2026-12-02 15:10', $dairy, ['Mozzarella' => -36.25]);
        $count('SO-0011', 'Weekly kitchen count', 'All ingredients', 'posted', $sari, '2026-12-05 21:40', $all,
            ['Lettuce' => -900, 'Beef patty' => -1, 'Burger bun' => -2, 'Cheddar slice' => -1, 'Carrot' => -100, 'Pickles' => -20, 'Potato' => -20], ['Lettuce' => 'Spoiled']);
        $count('SO-0012', 'Weekly kitchen count', 'All ingredients', 'submitted', $budi, '2026-12-12 21:30', $all,
            ['Beef patty' => -2, 'Ground beef' => -50, 'Cheddar slice' => -2, 'Lettuce' => -300, 'Tomato' => 120],
            ['Beef patty' => 'Dropped, not recorded', 'Ground beef' => 'Spoiled', 'Cheddar slice' => 'Used, not recorded', 'Lettuce' => 'Spoiled', 'Tomato' => 'Miscount last time']);
        $o = $count('SO-0013', 'Bar count', 'Drinks', 'counting', $sari, '2026-12-12 14:05', $drinks, counted: false);
        foreach (['Orange' => 14200, 'Lemon' => 36, 'Sugar syrup' => 2750] as $name => $value) {
            $o->lines()->where('ingredient_id', collect($drinks)->firstWhere('name', $name)->id)->update(['counted_qty' => $value, 'note' => $name === 'Sugar syrup' ? '1 bottle opened' : null]);
        }
    }

    /** The design's outlet details; the General screen shows the full address, the receipt preview the short one. */
    /** The design's six bell items for the signed-in Admin on Thursday 10 Dec: four unread, three needing action, two groups. */
    private static function bell(): void
    {
        $user = User::firstWhere('username', 'tazrin.nahar');
        $user->givePermissionTo('settings.notifications'); // the panel's "Notification settings" link
        $at = fn (string $when) => CarbonImmutable::parse("2026-12-$when", 'Asia/Jakarta');
        // event, tone, icon, title, detail, action label, created, unread, needs action
        $rows = [
            ['cash_difference', 'warning', 'alert', 'Cash short at close shift', 'Tazrin Nahar · −Rp 12.000', 'Open shift', $at('10 14:05'), true, false],
            ['menu_sold_out', 'danger', 'x', 'Mozzarella ran out', 'Margherita Pizza is sold out', 'Goods Receipt', $at('10 12:40'), true, true],
            ['account_locked', 'warning', 'lock', 'Account locked', 'Nadia Islam · 5 wrong PINs', 'Reset PIN', $at('10 11:40'), true, true],
            ['purchase_price_up', 'warning', 'arrow-up', 'Ground beef price +12%', 'GR-0045 · Pasar Induk', 'View', $at('10 10:15'), true, false],
            ['opname_waiting', 'info', 'database', 'Stock opname waiting for approval', 'SO-0012 · counted by Budi', 'Review', $at('09 21:30'), false, true],
            ['weekly_insights', 'info', 'chart-sq', 'Weekly insights are ready', 'Ringkasan minggu ini · 7–13 Des', 'Open', $at('08 05:00'), false, false],
        ];
        foreach ($rows as [$event, $tone, $icon, $title, $detail, $label, $created, $unread, $needs]) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => 'event', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                'data' => json_encode(['title' => $title, 'detail' => $detail, 'tone' => $tone, 'icon' => $icon, 'action' => ['label' => $label, 'url' => '/dashboard'], 'popup_actions' => [], 'sound' => false, 'popup' => false]),
                'read_at' => $unread ? null : $created, 'event' => $event, 'subject' => null, 'dedupe_key' => null, 'in_bell' => true, 'needs_action' => $needs, 'created_at' => $created, 'updated_at' => $created,
            ]);
        }
    }

    /** The design's five slides, on Saturday 12 Dec 2026 (the second is the one being edited); the graphics are the five shipped ones, not the design's photos. */
    private static function banner(): void
    {
        self::settings('settings-banner');
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-12 14:32', 'Asia/Jakarta'));
        CarbonImmutable::setTestNow(Carbon::getTestNow());
        $pizza = MenuCategory::create(['name' => 'Pizza', 'sort' => 90]);
        $dessert = MenuCategory::firstWhere('name', 'Dessert');
        foreach ([
            ['good-food', 'Good Food, Good Mood!', 'Delicious meals, delivered with love.', 'Order now', 'pos', null, null, null],
            ['weekend-marathon', 'Weekend Game Marathon', '2 hours free play with any pizza', 'See menu', 'category', $pizza->id, '2026-12-12', '2026-12-13'],
            ['burger-iced-orange', 'Burger + Iced Orange', 'Bundle Rp 55.000 this week', 'Add bundle', 'bundles', null, '2026-12-07', '2026-12-13'],
            ['takeaway', 'Takeaway is open', 'Order at the cashier, pick up in 15 min', null, 'none', null, null, null],
            ['christmas', 'Christmas Game Night', 'Free hot chocolate for every table', 'See menu', 'category', $dessert->id, '2026-12-24', '2026-12-24'],
        ] as $i => [$builtin, $title, $text, $label, $type, $target, $from, $to]) {
            BannerSlide::create(['builtin' => $builtin, 'title' => $title, 'text' => $text, 'button_label' => $label, 'target_type' => $type, 'target_id' => $target, 'starts_on' => $from, 'ends_on' => $to, 'sort' => $i, 'is_active' => true]);
        }
    }

    private static function settings(string $key): void
    {
        Role::findOrCreate('Admin', 'web')->syncPermissions(Permission::all());
        User::firstWhere('username', 'tazrin.nahar')->syncRoles('Admin');
        foreach (['outlet_name' => 'The Maple Board Game Cafe', 'outlet_phone' => '021 7180 2233', 'outlet_instagram' => '@themaple.bgc',
            'outlet_address' => $key === 'settings-general' ? 'Jl. Taman Kemang No. 12, Mampang Prapatan, Jakarta Selatan 12730' : 'Jl. Taman Kemang No. 12, Jakarta Selatan'] as $k => $v) {
            Setting::put($k, $v);
        }
        $key === 'settings-general' && Setting::put('outlet_whatsapp', '6281271802233');
        Setting::put('open_days', [2, 3, 4, 5, 6, 7]); // the design's pills: Monday off
    }

    /**
     * The Goods Receipt and Stock History samples at 16:30 on Saturday 12 Dec 2026, on top of the inventory fixture: its 12 posted receipts become GR-0034..GR-0045
     * (the design's last five with their suppliers, dates, item counts and totals, still Rp 4.820.000 together), plus the draft GR-0046 and a ledger whose first page
     * is the design's eight movements. The receipt list shows the design's six rows only, so without the ledger the other seven receipts are removed (its cards
     * then read 5 receipts / Rp 3.795.000 / 3 suppliers / 0 price increases, not the design's 12 / Rp 4.820.000 / 5 / 3). Receipt lines are topped up at the price the ingredient was already bought at, so the 3 price increases stay 3.
     */
    private static function stock(bool $ledger): void
    {
        self::inventory();
        $now = CarbonImmutable::parse('2026-12-12 16:30', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $at = fn (string $time) => CarbonImmutable::parse("2026-12-$time", 'Asia/Jakarta');
        $by = fn (string $username) => User::firstWhere('username', $username)->id;
        $supplier = fn (string $name) => Supplier::firstWhere('name', 'like', "$name%")->id;
        $ingredient = fn (string $name) => Ingredient::firstWhere('name', $name);
        $receipt = fn (int $id) => GoodsReceipt::find($id); // by id: the numbers change below

        // Old id => [new number, supplier, posted at, total, items the receipt must end up with, ingredients to top it up with].
        $veg = ['Pickles', 'Onion', 'Cucumber', 'Carrot', 'Cabbage', 'Potato'];
        $plan = [
            4 => [45, 'Pasar Induk', '12 10:15', 1_240_000, 6, array_slice($veg, 0, 4)], 12 => [44, 'Toko Roti', '10 09:00', 210_000, 2, ['Croissant']],
            8 => [43, 'CV Segar', '09 09:00', 642_000, 3, ['Butter', 'Cream']], 3 => [42, 'Pasar Induk', '08 09:00', 1_385_000, 7, $veg],
            7 => [41, 'CV Segar', '05 09:00', 318_000, 2, ['Yogurt']],
        ];
        $others = [1 => 34, 2 => 35, 5 => 36, 6 => 37, 9 => 38, 10 => 39, 11 => 40];
        foreach ($others as $old => $new) {
            $ledger
                ? $receipt($old)->forceFill(['number' => sprintf('GR-%04d', $new), 'total' => $old === 11 ? 125_000 : 150_000])->save()
                : $receipt($old)->delete();
        }
        foreach ($plan as $old => [$new, $name, $when, $total, $items, $extra]) {
            $gr = $receipt($old);
            $gr->forceFill(['number' => sprintf('GR-%04d', $new), 'supplier_id' => $supplier($name), 'received_on' => '2026-12-'.substr($when, 0, 2),
                'posted_at' => $at($when), 'total' => $total])->save();
            foreach (array_slice($extra, 0, $items - $gr->lines()->count()) as $topUp) {
                $i = $ingredient($topUp);
                $unit = $i->purchaseUnits()->first();
                $price = (int) ($i->avg_cost * $unit->contains_qty);
                $gr->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $unit->id, 'qty' => 1, 'price' => $price, 'line_total' => $price, 'base_qty' => $unit->contains_qty]);
            }
        }

        // The draft: Rp 867.000, Ground beef bought 12% above its last price. Average cost before is Rp 130 / g.
        $beef = $ingredient('Ground beef');
        $beef->forceFill(['avg_cost' => 130])->save();
        $beef->purchaseUnits()->first()->forceFill(['last_price' => 129_500])->save();
        $draft = GoodsReceipt::forceCreate(['number' => 'GR-0046', 'supplier_id' => $supplier('Pasar Induk'), 'received_on' => '2026-12-12', 'supplier_note_no' => 'PD-1212-07',
            'user_id' => $by('hendra'), 'total' => 867_000, 'created_at' => $at('12 16:20')]);
        foreach ([['Mozzarella', 1, 300_000], ['Cheddar slice', 5, 20_000], ['Lettuce', 2, 16_000], ['Ground beef', 3, 145_000]] as [$name, $qty, $price]) {
            $i = $ingredient($name);
            $unit = $i->purchaseUnits()->first();
            $draft->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $unit->id, 'qty' => $qty, 'price' => $price, 'line_total' => $qty * $price, 'base_qty' => $qty * $unit->contains_qty]);
        }

        if (! $ledger) {
            // Suggested to buy: 14 days of consumption (daily usage x 14 in one sale) gives the card its five rows; Mozzarella is out of stock.
            foreach ([['Mozzarella', 100, 7], ['Cheddar slice', 9, 7], ['Ground beef', 700, 2], ['Burger bun', 45, 7], ['Orange', 750, 4]] as [$name, $daily, $every]) {
                $i = $ingredient($name);
                $i->update(['buy_every_days' => $every]);
                StockMovement::forceCreate(['ingredient_id' => $i->id, 'type' => 'sale', 'qty_change' => -$daily * 14, 'balance_after' => $i->stock_qty, 'unit_cost' => $i->avg_cost, 'created_at' => $at('08 10:00')]);
            }

            return;
        }

        // The ledger, oldest first (the page lists newest id first). Value = qty change x unit cost.
        Ingredient::create(['name' => 'French fries', 'category' => 'Vegetables', 'base_unit_id' => Unit::where('symbol', 'g')->value('id'), 'min_stock' => 1000])->forceFill(['stock_qty' => 4850, 'avg_cost' => 20])->save();
        $move = fn (string $name, string $type, float $qty, float $balance, float $cost, string $when, ?string $who, ?string $note = null, $ref = null) => StockMovement::forceCreate([
            'ingredient_id' => $ingredient($name)->id, 'type' => $type, 'qty_change' => $qty, 'balance_after' => $balance, 'unit_cost' => $cost, 'user_id' => $who ? $by($who) : null,
            'reference_type' => $ref?->getMorphClass(), 'reference_id' => $ref?->getKey(), 'note' => $note, 'created_at' => $at($when),
        ]);
        // Rest of the month: 11 more receipts (Rp 4.385.000), the other sales, void waste and the rest of opname SO-0011.
        foreach (array_merge(array_keys($others), [8, 3, 7, 12]) as $n => $old) {
            $last = $n === 10;
            $move('Coffee beans', 'goods_receipt', $last ? 1925 : 2000, 5000, 200, '0'.min($n + 2, 9).' 09:30', 'hendra', null, $receipt($old));
        }
        $move('Potato', 'sale', -38_916, 9000, 100, '11 20:00', null, 'Sales Dec 1-11');
        $move('Orange', 'waste_void', -886, 6000, 100, '11 21:00', 'rafi', 'Waste (void) · Dec 1-11');
        $move('Onion', 'adjustment', -2760, 300, 10, '05 21:45', 'hendra', 'SO-0011');
        $move('Cheddar slice', 'adjustment', -3, 27, 2000, '05 21:45', 'hendra', 'SO-0011');
        $move('Tomato', 'adjustment', 120, 4620, 20, '05 21:45', 'hendra', 'SO-0011');
        $move('Lettuce', 'waste_void', -300, 2600, 16, '12 09:40', 'budi', 'Morning check');
        $move('Ground beef', 'goods_receipt', 3000, 5050, 145, '12 10:15', 'hendra', null, $receipt(4));
        $move('Mozzarella', 'sale', -120, 0, 120, '12 12:40', 'nadia', '#MK10262 · Table 6');
        $move('Beef patty', 'return_void', 1, 238, 7500, '12 13:40', 'tazrin.nahar', '#MK10268 · Table 8');
        $move('French fries', 'waste_void', -150, 4850, 20, '12 14:20', 'rafi', '#MK10266 · Table 7');
        $move('Cheddar slice', 'sale', -2, 16, 2000, '12 14:36', 'tazrin.nahar', '#MK10270 · T-018');
    }

    /** The Parameters sample, signed in as an Admin: 6 units (Ounce inactive), 7 ingredient categories and 5 menu categories (Seasonal inactive); the other lists keep their defaults. */
    private static function parameters(): void
    {
        Role::findOrCreate('Admin', 'web')->syncPermissions(Permission::all());
        User::firstWhere('username', 'tazrin.nahar')->syncRoles('Admin');
        Unit::create(['name' => 'Ounce', 'symbol' => 'oz', 'type' => 'weight', 'factor' => 28.35, 'is_base' => false, 'is_active' => false]);
        MenuCategory::create(['name' => 'Seasonal', 'sort' => 4, 'is_active' => false]);
        ParameterValue::where('group', 'ingredient_category')->delete();
        foreach (['Vegetables', 'Meat', 'Dairy', 'Bakery', 'Dry goods', 'Beverages', 'Condiments'] as $name) {
            ParameterValue::ensure('ingredient_category', $name);
        }
    }

    /**
     * The Tables sample at 15:00 on Thursday 10 Dec 2026, signed in as an Admin: T1-T12 (T12 inactive), open bills on T2 / T4 / T6 (Rp 184.000 / 296.000 /
     * 212.000) and 58 dine-in orders today, 37 of them from a table QR.
     */
    private static function tables(): void
    {
        $now = CarbonImmutable::parse('2026-12-10 15:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        Role::findOrCreate('Admin', 'web')->syncPermissions(Permission::all());
        User::firstWhere('username', 'tazrin.nahar')->syncRoles('Admin');

        $item = MenuItem::first();
        $order = function (Bill $bill, string $number, string $source, int $price = 0) use ($item, $now) {
            $o = Order::forceCreate(['bill_id' => $bill->id, 'number' => $number, 'source' => $source, 'status' => 'served', 'created_at' => $now, 'updated_at' => $now]);
            $price && $o->lines()->forceCreate(['menu_item_id' => $item->id, 'name' => $item->name, 'qty' => 1, 'unit_price' => $price, 'options' => [], 'choice_ids' => []]);
        };
        foreach (['T2' => 184000, 'T4' => 296000, 'T6' => 212000] as $table => $price) {
            $bill = Bill::forceCreate(['number' => "FB-$table", 'type' => 'dine_in', 'table_id' => Table::firstWhere('name', $table)->id, 'guest_name' => 'Guest', 'status' => 'open', 'business_date' => '2026-12-10', 'opened_at' => $now]);
            $order($bill, "#OPEN-$table", 'qr', $price);
        }
        $paid = Bill::forceCreate(['number' => 'FB-PAID', 'type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T1')->id, 'guest_name' => 'Guest', 'status' => 'paid', 'business_date' => '2026-12-10', 'opened_at' => $now]);
        foreach (range(1, 55) as $i) {
            $order($paid, "#DONE-$i", $i <= 34 ? 'qr' : 'cashier');
        }
    }

    /**
     * The Master Ingredients and Suppliers sample at 15:00 on Thursday 10 Dec 2026, signed in as an Admin (the design header's role): the demo stock is
     * replaced by the design's 48 ingredients (5 low, 1 out, 7 categories, Rp 18.640.000 at average cost) and 5 suppliers with 12 posted receipts this month.
     */
    private static function inventory(): void
    {
        $now = CarbonImmutable::parse('2026-12-10 15:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        Role::findOrCreate('Admin', 'web')->syncPermissions(Permission::all());
        $user = User::firstWhere('username', 'tazrin.nahar');
        $user->syncRoles('Admin');

        DB::statement('TRUNCATE ingredients, suppliers RESTART IDENTITY CASCADE'); // the receipts, stock ledger and recipes of the demo stock go with them
        $all = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        $suppliers = [];
        foreach ([
            ['Pasar Induk · Pak Darto', 'Darto', '0812 9988 7766', 'Cash', 1, ['mon', 'thu'], '2026-03-14', 'Order by 17:00 the day before · bring own crates'],
            ['Sumber Daging Jaya', 'Bu Lina', '0817 6655 4433', 'Transfer · 7 days', 2, ['wed'], '2026-04-02', null],
            ['CV Segar Dairy', 'Rina (sales)', '0813 4455 6677', 'Transfer · 14 days', 2, ['tue', 'fri'], '2026-04-20', null],
            ['Kopi Nusantara Roastery', 'Yoga', '0821 1100 2200', 'Transfer', 3, [], '2026-05-11', null],
            ['Toko Roti Sinar', 'Pak Ahmad', '0815 2233 1100', 'Cash', 1, $all, '2026-06-01', null],
        ] as [$name, $contact, $phone, $terms, $lead, $days, $since, $note]) {
            $suppliers[$name] = Supplier::create(['name' => $name, 'contact_name' => $contact, 'phone' => $phone, 'payment_terms' => $terms, 'lead_time_days' => $lead, 'delivery_days' => $days, 'note' => $note]);
            $suppliers[$name]->forceFill(['created_at' => $since])->save();
        }
        [$pasar, $sumber, $segar, $kopi, $roti] = array_keys($suppliers);

        // name, category, base unit, stock, min stock, average cost, yield %, supplier, purchase unit, base units in it, lead time override. The first eight are the design's rows.
        $rows = [
            ['Beef patty', 'Meat', 'pcs', 240, 60, 7500, 100, $sumber, 'Box', 50, 2], ['Ground beef', 'Meat', 'g', 2100, 3000, 145, 100, $pasar, 'Kg', 1000, 1],
            ['Burger bun', 'Bakery', 'pcs', 180, 60, 2500, 100, $roti, 'Pack', 12, 1], ['Cheddar slice', 'Dairy', 'pcs', 18, 40, 2000, 100, $segar, 'Pack', 10, 2],
            ['Lettuce', 'Vegetables', 'g', 3200, 1000, 16, 80, $pasar, 'Kg', 1000, 1], ['Tomato', 'Vegetables', 'g', 4500, 1500, 16, 80, $pasar, 'Kg', 1000, 1],
            ['Burger sauce', 'Sauces', 'ml', 2400, 1000, 40, 100, null, 'Bottle', 1000, 3], ['Mozzarella', 'Dairy', 'g', 0, 1000, 120, 100, $segar, 'Block', 2500, 2],
            ['Pickles', 'Vegetables', 'g', 2000, 500, 30, 100, $pasar, 'Kg', 1000], ['Onion', 'Vegetables', 'g', 300, 800, 18, 100, $pasar, 'Kg', 1000], ['Cucumber', 'Vegetables', 'g', 2500, 500, 12, 100, $pasar, 'Kg', 1000],
            ['Carrot', 'Vegetables', 'g', 3000, 500, 14, 100, $pasar, 'Kg', 1000], ['Cabbage', 'Vegetables', 'g', 3500, 1000, 10, 100, $pasar, 'Kg', 1000], ['Potato', 'Vegetables', 'g', 9000, 2000, 15, 100, $pasar, 'Kg', 1000],
            ['Chicken breast', 'Meat', 'g', 4000, 1000, 45, 100, $pasar, 'Kg', 1000], ['Bacon', 'Meat', 'g', 1500, 500, 110, 100, $pasar, 'Pack', 500], ['Sausage', 'Meat', 'pcs', 80, 30, 6000, 100, $pasar, 'Pack', 10],
            ['Orange', 'Fruit', 'g', 6000, 2000, 22, 100, $pasar, 'Kg', 1000], ['Lemon', 'Fruit', 'g', 1500, 500, 25, 100, $pasar, 'Kg', 1000], ['Chicken patty', 'Meat', 'pcs', 120, 40, 6500, 100, $sumber, 'Box', 40],
            ['Milk', 'Dairy', 'ml', 800, 2000, 18, 100, $segar, 'Carton', 1000], ['Butter', 'Dairy', 'g', 2000, 500, 110, 100, $segar, 'Block', 250], ['Cream', 'Dairy', 'ml', 3000, 1000, 60, 100, $segar, 'Carton', 1000],
            ['Yogurt', 'Dairy', 'ml', 2500, 1000, 25, 100, $segar, 'Tub', 1000], ['Coffee beans', 'Beverages', 'g', 5000, 1000, 250, 100, $kopi, 'Bag', 1000], ['Tea leaves', 'Beverages', 'g', 1200, 300, 180, 100, $kopi, 'Bag', 500],
            ['Cocoa powder', 'Beverages', 'g', 2000, 500, 120, 100, $kopi, 'Bag', 1000], ['Syrup', 'Beverages', 'ml', 3000, 1000, 35, 100, $kopi, 'Bottle', 750], ['Bread loaf', 'Bakery', 'pcs', 40, 10, 14000, 100, $roti, 'Loaf', 1],
            ['Croissant', 'Bakery', 'pcs', 60, 20, 6000, 100, $roti, 'Tray', 12], ['Mayonnaise', 'Sauces', 'ml', 3000, 1000, 30, 100, null, 'Jar', 1000], ['Ketchup', 'Sauces', 'ml', 3500, 1000, 20, 100, null, 'Bottle', 1000],
            ['Mustard', 'Sauces', 'ml', 100, 500, 28, 100, null, 'Bottle', 500], ['Chili sauce', 'Sauces', 'ml', 2000, 500, 22, 100, null, 'Bottle', 1000], ['Soy sauce', 'Sauces', 'ml', 2500, 500, 18, 100, null, 'Bottle', 1000],
            ['BBQ sauce', 'Sauces', 'ml', 1800, 500, 32, 100, null, 'Bottle', 1000], ['Mushroom sauce', 'Sauces', 'ml', 1200, 500, 45, 100, null, 'Pouch', 1000], ['Cheese sauce', 'Sauces', 'ml', 1500, 500, 50, 100, null, 'Pouch', 1000],
            ['Tortilla', 'Bakery', 'pcs', 100, 30, 3000, 100, null, 'Pack', 10], ['Pizza dough', 'Bakery', 'pcs', 50, 20, 9000, 100, null, 'Tray', 10], ['Whipped cream', 'Dairy', 'ml', 1500, 500, 65, 100, null, 'Can', 500],
            ['Parmesan', 'Dairy', 'g', 1000, 300, 280, 100, null, 'Block', 500], ['Salmon', 'Meat', 'g', 2000, 500, 190, 100, null, 'Kg', 1000], ['Shrimp', 'Meat', 'g', 1800, 500, 130, 100, null, 'Kg', 1000],
            ['Sparkling water', 'Beverages', 'ml', 12000, 3000, 8, 100, null, 'Crate', 12000], ['Orange concentrate', 'Beverages', 'ml', 5000, 1000, 40, 100, null, 'Bottle', 1000], ['Cola syrup', 'Beverages', 'ml', 4000, 1000, 30, 100, null, 'Bottle', 1000],
            ['Strawberry', 'Fruit', 'g', 1000, 300, 90, 100, null, 'Punnet', 500],
        ];
        // The last row absorbs the rest, so the stock value comes out at exactly Rp 18.640.000.
        $rest = 18_640_000 - collect($rows)->slice(0, -1)->sum(fn ($r) => $r[3] * $r[5]);
        $rows[count($rows) - 1] = ['Strawberry', 'Fruit', 'g', $rest / 90, 300, 90, 100, null, 'Punnet', 500, null];

        $units = Unit::pluck('id', 'symbol');
        $ids = [];
        foreach ($rows as $row) {
            [$name, $category, $unit, $stock, $min, $avg, $yield, $supplier, $buy, $contains, $lead] = $row + [10 => null];
            $i = Ingredient::create(['name' => $name, 'category' => $category, 'base_unit_id' => $units[$unit], 'min_stock' => $min, 'yield_pct' => $yield,
                'supplier_id' => $supplier ? $suppliers[$supplier]->id : null, 'lead_time_days' => $lead]);
            $i->forceFill(['stock_qty' => $stock, 'avg_cost' => $avg])->save();
            $ids[$name] = [$i, $i->purchaseUnits()->create(['name' => $buy, 'contains_qty' => $contains])];
        }
        $ids['Lettuce'][0]->update(['buy_every_days' => 3]);
        // Lettuce is bought by the kilo or the 5 kg bag; the panel lists both with their last prices.
        $ids['Lettuce'][1]->forceFill(['last_price' => 16000])->save();
        $ids['Lettuce'][0]->purchaseUnits()->create(['name' => 'Bag 5 kg', 'contains_qty' => 5000])->forceFill(['last_price' => 75000])->save();
        MenuItem::orderBy('id')->limit(6)->get()->each(fn (MenuItem $m) => $m->recipeLines()->create(['ingredient_id' => $ids['Lettuce'][0]->id, 'qty' => 15, 'unit_id' => $units['g'], 'base_qty' => 15]));

        // Posted receipts of December: [supplier, day, receipt total, lines of [ingredient, price per purchase unit]]. 12 receipts, Rp 4.820.000.
        $n = 0;
        $receipt = function (string $supplier, string $day, int $total, array $lines) use (&$n, $suppliers, $ids, $user) {
            // Everything is paid except the dairy receipt of the 9th, which falls due on 23 Dec (the design's Payment due card).
            $paid = ! ($supplier === 'CV Segar Dairy' && $day === '09');
            $at = CarbonImmutable::parse("2026-12-$day 09:00", 'Asia/Jakarta');
            $gr = GoodsReceipt::forceCreate(['number' => sprintf('GR-%04d', ++$n), 'supplier_id' => $suppliers[$supplier]->id, 'received_on' => "2026-12-$day", 'user_id' => $user->id,
                'status' => 'posted', 'total' => $total, 'posted_at' => $at, 'due_on' => $at->addDays(ParameterValue::termDays($suppliers[$supplier]->payment_terms))->toDateString(), 'paid_at' => $paid ? $at->subDays(8) : null]);
            foreach ($lines as [$name, $price]) {
                [$ingredient, $unit] = $ids[$name];
                $gr->lines()->create(['ingredient_id' => $ingredient->id, 'purchase_unit_id' => $unit->id, 'qty' => 1, 'price' => $price, 'line_total' => $price, 'base_qty' => $unit->contains_qty]);
            }
        };
        $older = collect($rows)->filter(fn ($r) => $r[7] === $pasar && ! in_array($r[0], ['Ground beef', 'Lettuce', 'Tomato', 'Orange']))->map(fn ($r) => [$r[0], $r[5] * $r[9]])->all();
        $receipt($pasar, '03', 525_000, [['Ground beef', 129_500], ['Tomato', 20_000], ...$older]);
        $receipt($pasar, '05', 800_000, [['Orange', 22_000]]);
        $receipt($pasar, '08', 600_000, [['Tomato', 18_000]]);
        $receipt($pasar, '10', 700_000, [['Ground beef', 145_000], ['Lettuce', 16_000]]);
        $receipt($sumber, '07', 750_000, [['Beef patty', 375_000]]);
        $receipt($segar, '02', 300_000, [['Cheddar slice', 19_000]]);
        $receipt($segar, '06', 260_000, [['Milk', 18_000]]);
        $receipt($segar, '09', 400_000, [['Cheddar slice', 20_000]]);
        $receipt($kopi, '04', 125_000, [['Coffee beans', 240_000]]);
        $receipt($kopi, '09', 150_000, [['Coffee beans', 250_000]]);
        $receipt($roti, '04', 100_000, [['Burger bun', 30_000]]);
        $receipt($roti, '09', 110_000, [['Burger bun', 30_000]]);
    }

    /** The dashboard sample at 14:32 on Thursday 10 Dec 2026: 4 recent orders, 12 hours of sales (peak 19:00), kitchen 5/8/6, yesterday's figures for the trends. */
    private static function dashboard(bool $shiftOpen): void
    {
        $at = fn (string $time, int $dayOffset = 0) => CarbonImmutable::parse("2026-12-10 $time", 'Asia/Jakarta')->addDays($dayOffset);
        $now = $at('14:32');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        Setting::put('closes', '22:00'); // the design's chart runs 10:00 to 21:00
        $user = User::firstWhere('username', 'tazrin.nahar');
        $user->givePermissionTo('reports.sales'); // the design's cashier sees revenue and sales by hour
        // New Customers: 986 first seen today, 896 yesterday up to this time (the design's 986, +10%).
        foreach ([['2026-12-10 10:00', 986, 'a'], ['2026-12-09 10:00', 896, 'b']] as [$seen, $count, $tag]) {
            foreach (array_chunk(range(1, $count), 500) as $chunk) {
                DB::table('customers')->insert(array_map(fn ($i) => ['name' => "Guest $tag$i", 'phone' => '62'.($tag === 'a' ? '81' : '82').str_pad((string) $i, 8, '0', STR_PAD_LEFT), 'first_seen_at' => $seen, 'created_at' => $seen, 'updated_at' => $seen], $chunk));
                // Their first paid visit, one bill each.
                $ids = DB::table('customers')->whereIn('phone', array_map(fn ($i) => '62'.($tag === 'a' ? '81' : '82').str_pad((string) $i, 8, '0', STR_PAD_LEFT), $chunk))->pluck('id', 'phone');
                DB::table('bills')->insert($ids->map(fn ($id, $phone) => ['number' => "FB-N$phone", 'type' => 'takeaway', 'guest_name' => 'Guest', 'status' => 'paid', 'business_date' => substr($seen, 0, 10), 'opened_at' => $seen, 'customer_id' => $id, 'created_at' => $seen, 'updated_at' => $seen])->values()->all());
            }
        }
        $shift = Shift::forceCreate(['opened_by' => $user->id, 'opened_at' => $at('08:00'), 'opening_cash' => 500000, 'idempotency_key' => (string) Str::uuid(), ...($shiftOpen ? [] : ['closed_by' => $user->id, 'closed_at' => $at('09:00'), 'counted_cash' => 500000, 'expected_cash' => 500000, 'difference' => 0])]);

        $n = 0;
        $bill = function (CarbonImmutable $when, ?string $table = null) use (&$n) {
            $n++;

            return Bill::forceCreate(['number' => "FB-$n", 'type' => $table ? 'dine_in' : 'takeaway', 'table_id' => $table ? Table::firstWhere('name', $table)->id : null, 'guest_name' => "Guest $n", 'status' => 'paid', 'business_date' => $when->toDateString(), 'opened_at' => $when]);
        };
        $order = function (string $number, CarbonImmutable $when, string $status, int $price, ?string $table = null, string $item = 'Chicken Biryani') use ($bill) {
            $o = Order::forceCreate(['bill_id' => $bill($when, $table)->id, 'number' => $number, 'source' => 'cashier', 'status' => $status, 'created_at' => $when, 'updated_at' => $when]);
            $o->lines()->forceCreate(['menu_item_id' => ($m = MenuItem::firstWhere('name', $item))->id, 'name' => $m->name, 'qty' => 1, 'unit_price' => $price, 'options' => [], 'choice_ids' => []]);
        };

        // The recent orders show the design's four sample photos, so each one orders its own sample dish.
        $category = MenuCategory::firstWhere('name', 'Food')->id;
        foreach ([['#MK10248', '14:19:30', 'served', 125000, 'T4'], ['#MK10247', '14:03:30', 'voided', 89000, 'T7'],
            ['#MK10246', '13:01:30', 'served', 156000, 'T2'], ['#MK10245', '12:01:30', 'served', 98000, 'T1']] as $i => [$number, $time, $status, $price, $table]) {
            $photo = base_path('../maple-design-system-work/assets/order-'.($i + 1).'.png');
            MenuItem::create(['name' => "Sample dish $i", 'menu_category_id' => $category, 'price' => $price])
                ->forceFill(['photo_path' => is_file($photo) ? tap("menu/order-$i.png", fn ($path) => Storage::disk('public')->put($path, file_get_contents($photo))) : null])->save();
            $order($number, $at($time), $status, $price, $table, "Sample dish $i");
        }
        // Yesterday before 14:32 (the trend baseline) and the kitchen board: orders older than today's business day.
        foreach ([1, 2] as $i) {
            $order("#MK1020$i", $at('11:00', -1), 'served', 50000, 'T3');
        }
        foreach (['pending' => 5, 'cooking' => 8, 'ready' => 6] as $status => $count) {
            foreach (range(1, $count) as $i) {
                $order("#MK2$status$i", $at('20:00', -1), $status, 30000, 'T5');
            }
        }

        // Sales by hour: 12 payments, the peak at 19:00 (92% of the 2 jt axis); yesterday's same-window revenue gives +18%.
        $sale = function (CarbonImmutable $when, int $total) use ($shift, $user, $bill) {
            DB::table('payments')->insert(['bill_id' => $bill($when)->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => $user->id, 'idempotency_key' => (string) Str::uuid(), 'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => $when]);
        };
        $values = [22, 38, 72, 85, 60, 34, 30, 46, 70, 92, 78, 40];
        foreach ($values as $i => $v) {
            $sale($at(sprintf('%02d:15', 10 + $i)), $v * 20000);
        }
        $sale($at('10:00', -1), (int) round(array_sum($values) * 20000 / 1.18));
    }

    /**
     * The POS sample at 14:36 on Thursday 10 Dec 2026: the six design dishes (no options), tables named "Table N", 3 ready orders, 2 waiting QR orders and
     * the 4 open bills of the Open bills panel. $pay puts the bill the payment dialog opens first in the list: dine-in "Table 4" (cashier without discount
     * permission) or takeaway T-018.
     */
    private static function pos(?string $pay = null, ?string $cooking = null, bool $split = false): void
    {
        $at = fn (string $time) => CarbonImmutable::parse("2026-12-10 $time", 'Asia/Jakarta');
        Carbon::setTestNow($at('14:36'));
        CarbonImmutable::setTestNow($at('14:36'));

        // Orders and payments need an open shift.
        Shift::forceCreate(['opened_by' => User::firstWhere('username', 'tazrin.nahar')->id, 'opened_at' => $at('08:30'), 'opening_cash' => 500000, 'idempotency_key' => (string) Str::uuid()]);
        Table::each(fn (Table $t) => $t->update(['name' => 'Table '.substr($t->name, 1)]));
        // The design menu has no French Fries / Garden Salad card and no option groups; order lines keep their own names, so those rows are free to go.
        $stand = MenuItem::firstWhere('name', 'Chicken Biryani')->id;
        MenuItem::whereIn('name', ['French Fries', 'Garden Salad'])->each(fn (MenuItem $i) => $i->delete()); // Snacks stays as an empty tile
        MenuItem::whereIn('name', ['Cheese Burger', 'Iced Orange'])->each(fn (MenuItem $i) => $i->optionGroups->each(fn ($g) => $g->choices()->delete() && $g->delete()));
        // The design cards use the plain food photos, not the "-clean" crops the demo menu ships with.
        foreach (['Chicken Biryani' => 'food-biryani', 'Cheese Burger' => 'food-burger', 'Creamy Alfredo Pasta' => 'food-pasta', 'Margherita Pizza' => 'food-pizza'] as $name => $photo) {
            $source = base_path("../maple-design-system-work/assets/$photo.png");
            is_file($source) && Storage::disk('public')->put("menu/$photo.png", file_get_contents($source)) && MenuItem::firstWhere('name', $name)->forceFill(['photo_path' => "menu/$photo.png"])->save();
        }
        // The category tiles show the design's four category photos.
        foreach (['Food' => 'burger', 'Drinks' => 'drinks', 'Snacks' => 'snacks', 'Dessert' => 'dessert'] as $name => $photo) {
            $source = base_path("../maple-design-system-work/assets/cat-$photo.png");
            is_file($source) && Storage::disk('public')->put("categories/cat-$photo.png", file_get_contents($source)) && MenuCategory::firstWhere('name', $name)->forceFill(['photo_path' => "categories/cat-$photo.png"])->save();
        }
        if ($pay === 'cash') {
            Role::findByName('Kasir')->revokePermissionTo('pos.discount'); // this cashier cannot give discounts
        }

        $n = 0;
        $bill = function (string $type, ?string $table, string $guest, string $opened, string $status = 'open', ?string $pickup = null) use (&$n, $at) {
            return Bill::forceCreate(['number' => 'FB-'.++$n, 'type' => $type, 'table_id' => $table ? Table::firstWhere('name', $table)->id : null, 'guest_name' => $guest, 'status' => $status,
                'business_date' => '2026-12-10', 'pickup_number' => $pickup, 'opened_at' => $at($opened)]);
        };
        $order = function (Bill $bill, string $number, string $status, string $source, string $time, array $lines) use ($at, $stand) {
            $o = Order::forceCreate(['bill_id' => $bill->id, 'number' => $number, 'source' => $source, 'status' => $status, 'created_at' => $at($time), 'updated_at' => $at($time),
                'ready_at' => $status === 'ready' ? $at($time) : null]);
            foreach ($lines as [$qty, $name, $price, $note]) {
                $o->lines()->forceCreate(['menu_item_id' => MenuItem::firstWhere('name', $name)?->id ?? $stand, 'name' => $name, 'qty' => $qty, 'unit_price' => $price, 'options' => [], 'choice_ids' => [], 'note' => $note]);
            }
        };
        $sample = [[2, 'Cheese Burger', 35000, 'No onion'], [2, 'Iced Orange', 25000, null], [1, 'Strawberry Cupcake', 28000, null]];

        // Open bills, oldest first as the panel lists them (Rp 296.000 / 212.000 / 318.000 / 146.000).
        if ($pay === 'takeaway') {
            $order($bill('takeaway', null, 'Dimas', '14:30'), '#MK10270', 'waiting', 'cashier', '14:30', $sample);
        }
        $t4 = $bill('dine_in', 'Table 4', 'Tazrin Nahar', '13:05');
        if ($pay === 'cash') {
            $order($t4, '#MK10260', 'pending', 'qr', '13:05', [[2, 'Cheese Burger', 35000, null], [2, 'Iced Orange', 25000, null]]);
            $order($t4, '#MK10261', 'pending', 'qr', '13:30', [[1, 'Strawberry Cupcake', 28000, null]]);
        } elseif ($split) {
            $order($t4, '#MK10260', 'served', 'qr', '13:05', [[2, 'Cheese Burger', 35000, null], [2, 'Iced Orange', 25000, null], [1, 'Strawberry Cupcake', 28000, null]]);
        } else {
            $order($t4, '#MK10260', 'served', 'qr', '13:05', $sample);
            $order($t4, '#MK10261', 'pending', 'qr', '13:30', [[1, 'Margherita Pizza', 55000, null], [1, 'Chicken Biryani', 45000, null], [1, 'Creamy Alfredo Pasta', 48000, null]]);
        }
        $order($bill('dine_in', 'Table 6', 'Nadia Islam', '13:40'), '#MK10262', 'ready', 'qr', '14:30', [[1, 'Creamy Alfredo Pasta', 187000, null], [1, 'Iced Orange', 25000, null]]);
        $t8 = $bill('dine_in', 'Table 8', 'Arif Hasan', '12:20');
        foreach ([['#MK10255', 106000], ['#MK10256', 106000], ['#MK10257', 106000]] as [$number, $price]) {
            $order($t8, $number, 'served', 'qr', '12:20', [[1, 'Chicken Biryani', $price, null]]);
        }
        $order($bill('dine_in', 'Table 2', 'Walk-in', '14:10'), '#MK10264', $cooking === '#MK10264' ? 'cooking' : 'ready', 'cashier', '14:35', [[2, 'French Fries', 22000, null], [1, 'Garden Salad', 102000, null]]);
        // Paid takeaway waiting at the counter, and the two QR orders the Incoming panel lists (Table 7 has no bill yet; Table 4 already has two orders).
        $order($bill('takeaway', null, 'Rina', '14:20', 'paid', 'T-017'), '#MK10263', 'ready', 'cashier', '14:32', [[1, 'Cheese Burger', 35000, null]]);
        $order($bill('dine_in', 'Table 7', 'Rafi Ahmed', '14:34'), '#MK10266', 'waiting', 'qr', '14:34', $sample);
        if ($pay !== 'cash') {
            // A split bill closes once its accepted lines are paid, so the second incoming order of the design waits on another table there.
            $order($split ? $bill('dine_in', 'Table 1', 'Walk-in', '14:35') : $t4, '#MK10267', 'waiting', 'qr', '14:35', $sample);
        }
    }

    /**
     * The Menu List sample at 15:00 on Thursday 10 Dec 2026: 24 items (Food 10, Drinks 6, Snacks 4, Dessert 4), the first eight as in the design with their
     * "Updated" times, Margherita Pizza and Strawberry Cupcake sold out. The Cheese Burger's option group stays: the design has no Options tab, the diff masks it.
     */
    private static function menu(): void
    {
        $now = CarbonImmutable::parse('2026-12-10 15:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        self::admin(); // the design header says Admin

        foreach (['Chicken Biryani' => 'food-biryani', 'Creamy Alfredo Pasta' => 'food-pasta', 'Margherita Pizza' => 'food-pizza'] as $name => $photo) {
            $source = base_path("../maple-design-system-work/assets/$photo.png");
            is_file($source) && Storage::disk('public')->put("menu/$photo.png", file_get_contents($source)) && MenuItem::firstWhere('name', $name)->forceFill(['photo_path' => "menu/$photo.png"])->save();
        }
        $category = MenuCategory::pluck('id', 'name');
        // Filler rows past the first page: 5 Food, 5 Drinks, 3 Snacks, 3 Dessert.
        foreach (['Food' => 5, 'Drinks' => 5, 'Snacks' => 3, 'Dessert' => 3] as $name => $count) {
            foreach (range(1, $count) as $i) {
                MenuItem::create(['name' => "$name sample $i", 'menu_category_id' => $category[$name], 'price' => 30000])->forceFill(['sort' => 100 + $i])->save();
            }
        }
        $updated = ['Chicken Biryani' => '2026-12-10 09:12', 'Cheese Burger' => '2026-12-10 09:12', 'Creamy Alfredo Pasta' => '2026-12-09 18:40', 'Margherita Pizza' => '2026-12-10 13:05',
            'Iced Orange' => '2026-12-08 10:00', 'French Fries' => '2026-12-08 10:00', 'Garden Salad' => '2026-12-07 10:00', 'Strawberry Cupcake' => '2026-12-10 14:10'];
        foreach ($updated as $name => $at) {
            MenuItem::where('name', $name)->update(['updated_at' => CarbonImmutable::parse($at, 'Asia/Jakarta'), 'is_available' => ! in_array($name, ['Margherita Pizza', 'Strawberry Cupcake'])]);
        }
    }

    /**
     * The Bundles tab on the same menu: the design's four bundles. Each item costs one made-up ingredient (Rp 1 a piece) so the margins come out at 64, 63, 65
     * and 68%, and Game Night at the design's Rp 36.400. All are in order history, so the panel offers Deactivate only, as in the design.
     */
    private static function bundles(): void
    {
        self::menu();
        foreach (['Lemon Tea' => 25000, 'Mineral Water' => 25000, 'Iced Coffee' => 30000, 'Milkshake' => 25000] as $name => $price) {
            MenuItem::where('name', 'like', 'Drinks sample%')->orderBy('id')->first()->update(['name' => $name, 'price' => $price]);
        }
        MenuItem::where('name', 'like', 'Drinks sample%')->update(['menu_category_id' => MenuCategory::firstWhere('name', 'Food')->id]); // the design offers five drinks
        MenuItem::query()->update(['is_available' => true]);
        $rupiah = Ingredient::create(['name' => 'Rupiah', 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'yield_pct' => 100]);
        $rupiah->forceFill(['stock_qty' => 1_000_000, 'avg_cost' => 1])->save();
        $cost = ['Cheese Burger' => 13800, 'Margherita Pizza' => 16000, 'French Fries' => 8400, 'Strawberry Cupcake' => 9750, 'Chicken Biryani' => 15200, 'Iced Orange' => 6000, 'Lemon Tea' => 6000, 'Mineral Water' => 6000, 'Iced Coffee' => 6000];
        foreach ($cost as $name => $qty) {
            $item = MenuItem::firstWhere('name', $name);
            $item->recipeLines()->delete();
            $item->recipeLines()->create(['ingredient_id' => $rupiah->id, 'qty' => $qty, 'unit_id' => $rupiah->base_unit_id, 'base_qty' => $qty]);
        }
        $id = fn (string $name) => MenuItem::firstWhere('name', $name)->id;
        $drinks = [['Iced Orange', 0], ['Lemon Tea', 0], ['Mineral Water', 0], ['Iced Coffee', 5000]];
        $make = function (string $name, int $price, string $photo, array $items, ?array $group = null, array $over = []) use ($id, $drinks) {
            $b = Bundle::create($over + ['name' => $name, 'price' => $price, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
            $source = base_path("../maple-design-system-work/assets/$photo.png");
            is_file($source) && Storage::disk('public')->put("bundles/$photo.png", file_get_contents($source)) && $b->forceFill(['photo_path' => "bundles/$photo.png"])->save();
            foreach ($items as [$qty, $dish]) {
                $b->items()->create(['menu_item_id' => $id($dish), 'qty' => $qty]);
            }
            if ($group) {
                $g = $b->groups()->create(['name' => $group[0], 'pick' => $group[1], 'sort' => 0]);
                foreach ($drinks as $i => [$drink, $upcharge]) {
                    $g->options()->create(['menu_item_id' => $id($drink), 'upcharge' => $upcharge, 'sort' => $i]);
                }
            }

            return $b;
        };
        $bundles = [
            $make('Burger + Iced Orange', 55000, 'food-burger', [[1, 'Cheese Burger'], [1, 'Iced Orange']]),
            $make('Game Night for 2', 99000, 'food-pizza', [[1, 'Margherita Pizza'], [1, 'French Fries']], ['Drinks', 2], ['days' => [6, 7], 'show_banner' => true]),
            $make('Sweet Break', 45000, 'cat-dessert', [[1, 'Strawberry Cupcake']], ['Drink', 1], ['starts_at' => '14:00', 'ends_at' => '17:00']),
            $make('Family Feast', 220000, 'food-biryani', [[2, 'Chicken Biryani'], [1, 'Margherita Pizza']], ['Drinks', 4], ['starts_on' => '2026-12-24', 'ends_on' => '2026-12-26']),
        ];
        $bill = Bill::forceCreate(['number' => 'FB-B1', 'type' => 'takeaway', 'guest_name' => 'Dimas', 'status' => 'paid', 'business_date' => '2026-12-09', 'opened_at' => now()->subDay()]);
        $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => '#MK1', 'source' => 'cashier', 'status' => 'picked_up']);
        foreach ($bundles as $b) {
            $order->lines()->forceCreate(['menu_item_id' => $id('Iced Orange'), 'name' => 'Iced Orange', 'qty' => 1, 'unit_price' => $b->price, 'options' => [], 'choice_ids' => [],
                'bundle_id' => $b->id, 'bundle_name' => $b->name, 'bundle_group' => (string) Str::uuid(), 'bundle_units' => 1]);
        }
    }

    /**
     * The Kitchen Display sample at 14:36 on Thursday 10 Dec 2026, signed in as Dapur: Pending 3 (T-018 only when $withArrival), Cooking 2 (one late), Ready 2.
     * Pending tickets share one accepted_at (their order is then the id order, as in the design); the minute counters are masked.
     */
    private static function kitchen(bool $withArrival): void
    {
        $now = CarbonImmutable::parse('2026-12-10 14:36', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        User::create(['name' => 'Dapur', 'username' => 'dapur', 'pin' => '123456'])->assignRole('Dapur');
        Table::each(fn (Table $t) => $t->update(['name' => 'Table '.substr($t->name, 1)]));

        if ($withArrival) {
            self::state('kitchen-arrival');
        }
        self::kitchenTicket('#MK10269', 'pending', 'dine_in', 'Table 6', 'Guest', null, '14:34:56', [[1, 'Margherita Pizza', null], [1, 'Garden Salad', null]]);
        self::kitchenTicket('#MK10268', 'pending', 'dine_in', 'Table 8', 'Guest', null, '14:34:56', [[2, 'Chicken Biryani', null], [1, 'French Fries', null]]);
        self::kitchenTicket('#MK10265', 'cooking', 'dine_in', 'Table 4', 'Guest', null, '14:21:58', [[1, 'Margherita Pizza', null], [2, 'Iced Orange', null], [1, 'Chicken Biryani', null]]);
        self::kitchenTicket('#MK10266', 'cooking', 'dine_in', 'Table 7', 'Guest', null, '14:27:36', [[2, 'Cheese Burger', null], [1, 'French Fries', 'Fries: extra salt']]);
        self::kitchenTicket('#MK10262', 'ready', 'dine_in', 'Table 6', 'Guest', null, '14:17:30', [[1, 'Creamy Alfredo Pasta', null], [1, 'Iced Orange', null]]);
        self::kitchenTicket('#MK10267', 'ready', 'takeaway', null, 'Rina', 'T-017', '14:23:50', [[1, 'Cheese Burger', null]]);
    }

    /** One order on the kitchen board, accepted at $accepted today; lines are [qty, dish, note]. */
    private static function kitchenTicket(string $number, string $status, string $type, ?string $table, string $guest, ?string $pickup, string $accepted, array $lines): void
    {
        $at = CarbonImmutable::parse("2026-12-10 $accepted", 'Asia/Jakarta');
        // A table has one open bill: a second order at Table 6 joins it.
        $tableId = $table ? Table::firstWhere('name', $table)->id : null;
        $bill = ($tableId ? Bill::where('table_id', $tableId)->where('status', 'open')->first() : null)
            ?? Bill::forceCreate(['number' => 'FB-'.$number, 'type' => $type, 'table_id' => $tableId, 'guest_name' => $guest,
                'status' => 'open', 'business_date' => '2026-12-10', 'pickup_number' => $pickup, 'opened_at' => $at]);
        $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => $number, 'source' => 'cashier', 'status' => $status, 'created_at' => $at, 'updated_at' => $at, 'accepted_at' => $at, 'ready_at' => $status === 'ready' ? $at : null]);
        foreach ($lines as [$qty, $dish, $note]) {
            $item = MenuItem::firstWhere('name', $dish);
            $order->lines()->forceCreate(['menu_item_id' => $item->id, 'name' => $dish, 'qty' => $qty, 'unit_price' => $item->price, 'options' => [], 'choice_ids' => [], 'note' => $note]);
        }
    }

    /**
     * The TV board at 14:32: today's takeaway pickup numbers, 8 preparing and 5 ready; T-015 is still cooking (state 'queue-ready' marks it ready
     * half a minute before 14:32, so the board shows it as "Just ready"). The design's dine-in rows and guest names have no counterpart on the public
     * board (pickup numbers only, a privacy rule); the fixture only borrows their numbers as pickup numbers so the tiles line up. Captions read "Takeaway".
     */
    private static function queue(): void
    {
        $now = CarbonImmutable::parse('2026-12-10 14:32', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $ticket = fn (string $pickup, string $status, string $at) => self::kitchenTicket('#MK1030'.substr($pickup, -2), $status, 'takeaway', null, 'Guest', $pickup, $at, [[1, 'Cheese Burger', null]]);
        foreach (['T-018', '#MK10265', '#MK10266', 'T-019', '#MK10267', '#MK10268', 'T-020', '#MK10269'] as $i => $pickup) {
            $ticket($pickup, 'cooking', '14:'.(10 + $i));
        }
        $ticket('T-015', 'cooking', '14:09');
        foreach (['#MK10262' => '14:25', 'T-016' => '14:24', '#MK10261' => '14:23', 'T-017' => '14:22', '#MK10260' => '14:21'] as $pickup => $at) {
            $ticket($pickup, 'ready', $at);
        }
    }

    /**
     * The Users / User Access sample: the six demo staff in the design's order (Nadia locked after 5 wrong PINs), plus Yoga (inactive) for the Users screens only.
     * The design's header says Admin while its table says Tazrin is a Kasir; one account cannot be both, so Tazrin keeps the Kasir role and is let in
     * through two direct permissions (the roles, the matrix and the counts stay exactly as the design). The matrix itself is the real seeded
     * permissions; Kasir's "Approve void" is switched on by the test, which is the design's one unsaved change.
     */
    private static function staff(bool $withInactive): void
    {
        $fixture = User::firstWhere('username', 'tazrin.nahar');
        $fixture->syncRoles([]);
        $fixture->delete();
        $tazrin = User::firstWhere('username', 'tazrin');
        $tazrin->update(['username' => 'tazrin.nahar']);
        $tazrin->givePermissionTo('master.users', 'settings.access', 'staff.shifts');
        $tazrin->forceFill(['created_at' => '2026-03-03 09:00:00'])->save();
        // Monday 14 Dec 2026, noon: "Today" in the design's last sign-in column and the Effective from date of the edit panel.
        $now = CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Jakarta');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        // A second lock in a row (an hour), so it still holds at noon.
        User::firstWhere('username', 'nadia')->forceFill(['failed_pin_attempts' => 5, 'pin_locks' => 2, 'locked_at' => $now->setTime(11, 40)])->save();
        if ($withInactive) {
            User::create(['name' => 'Yoga Pratama', 'username' => 'yoga', 'pin' => '123456', 'is_active' => false])->assignRole('Kasir');
        }
        // username => [phone, shift, days off (ISO), last sign-in]
        $sample = [
            'hendra' => ['0811 2233 4455', null, [], '2026-12-14 07:52'],
            'tazrin.nahar' => ['0812 3456 7890', '08:00–16:00', [1], '2026-12-14 07:58'],
            'rafi' => ['0813 1111 2222', '16:00–23:00', [], '2026-12-13 15:55'],
            'nadia' => ['0815 9876 5432', '12:00–20:00', [], '2026-12-14 11:40'],
            'budi' => ['0817 2468 1357', '08:00–16:00', [], '2026-12-14 07:45'],
            'sari' => ['0819 1357 2468', '14:00–22:00', [], '2026-12-13 13:50'],
            'yoga' => ['0821 5555 6666', null, [], '2026-11-01 10:00'],
        ];
        foreach ($sample as $username => [$phone, $shift, $off, $lastSignIn]) {
            if (! $user = User::firstWhere('username', $username)) {
                continue;
            }
            $user->forceFill(['phone' => Customers::normalizePhone($phone), 'last_login_at' => CarbonImmutable::parse($lastSignIn, 'Asia/Jakarta')])->save();
            if ($shift) {
                [$start, $end] = ParameterValue::shiftTimes($shift);
                $user->schedules()->create(['effective_from' => '2026-01-01', 'start' => $start, 'end' => $end, 'days_off' => $off]);
            }
        }
        User::firstWhere('username', 'tazrin.nahar')->forceFill(['pin_changed_at' => CarbonImmutable::parse('2026-11-02 09:00', 'Asia/Jakarta')])->save();
        User::firstWhere('username', 'yoga')?->forceFill(['deactivated_at' => CarbonImmutable::parse('2026-11-02 09:00', 'Asia/Jakarta')])->save();
    }
}
