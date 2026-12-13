<?php

namespace Database\Seeders;

use App\Models\Bill;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Shift;
use App\Models\Table;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\Seeder;

/** Test-only fixture for the design-fidelity diffs: the demo world (menu, tables, ingredients, suppliers) plus the design's sample user. Not part of DatabaseSeeder. */
class FidelitySeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DemoSeeder::class);

        User::create(['name' => 'Tazrin Nahar', 'username' => 'tazrin.nahar', 'pin' => '123456'])->assignRole('Kasir');
    }

    /** Extra rows one screenshot needs, on top of run(). Later screens add their keys here. */
    public static function state(string $key): void
    {
        match ($key) {
            // The login error is produced by the test submitting a wrong PIN; no extra rows needed.
            'login-desktop-default', 'login-desktop-error', 'login-tablet-default' => null,
            // The shell diff signs in as the design's sample user; the dashboard body is masked.
            'shell-dashboard' => null,
            'dashboard-before-clock-in' => self::dashboard(false),
            'dashboard-shift-active' => self::dashboard(true),
        };
    }

    /** The dashboard sample at 14:32 on Thursday 10 Dec 2026: 4 recent orders, 12 hours of sales (peak 19:00), kitchen 5/8/6, yesterday's figures for the trends. */
    private static function dashboard(bool $shiftOpen): void
    {
        $at = fn (string $time, int $dayOffset = 0) => CarbonImmutable::parse("2026-12-10 $time", 'Asia/Jakarta')->addDays($dayOffset);
        $now = $at('14:32');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        $user = User::firstWhere('username', 'tazrin.nahar');
        $user->givePermissionTo('reports.sales'); // the design's cashier sees revenue and sales by hour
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
}
