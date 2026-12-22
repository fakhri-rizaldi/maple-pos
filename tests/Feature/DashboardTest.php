<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_revenue_and_hourly_sales_show_to_owner_and_cashier_and_the_kitchen_gets_order_counts()
    {
        $this->seed(PermissionSeeder::class);
        foreach (['Dapur' => false, 'Kasir' => true, 'Owner' => true] as $role => $sees) {
            $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)))
                ->get(route('dashboard'))
                ->assertInertia(fn ($page) => $page->has('kitchen')
                    ->{$sees ? 'has' : 'missing'}('stats.revenue')
                    ->{$sees ? 'has' : 'missing'}('sales_by_hour')
                    ->{$sees ? 'missing' : 'has'}('orders_by_hour'));
        }
    }

    private function owner(): User
    {
        $this->seed(PermissionSeeder::class);

        return tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    }

    /** A paid-or-not order created at $at (a CarbonInterface), with one line. */
    private function order(string $at, string $status = 'served', int $amount = 10000): Order
    {
        static $n = 0;
        $n++;
        $bill = Bill::forceCreate(['number' => "B-$n", 'type' => 'takeaway', 'guest_name' => "Guest $n", 'pickup_number' => "P$n", 'business_date' => today(), 'opened_at' => $at]);
        $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => "#MK$n", 'source' => 'cashier', 'status' => $status, 'created_at' => $at, 'updated_at' => $at]);
        $item = MenuItem::first() ?? MenuItem::create(['name' => 'Tea', 'menu_category_id' => MenuCategory::first()->id, 'price' => $amount]);
        $order->lines()->forceCreate(['menu_item_id' => $item->id, 'name' => 'Tea', 'qty' => 1, 'unit_price' => $amount, 'options' => [], 'choice_ids' => []]);

        return $order;
    }

    private function pay(string $at, int $total): void
    {
        $shift = Shift::first() ?? Shift::forceCreate(['opened_by' => User::first()->id, 'opened_at' => $at, 'opening_cash' => 0, 'idempotency_key' => (string) Str::uuid()]);
        $bill = Bill::forceCreate(['number' => 'P'.uniqid(), 'type' => 'takeaway', 'guest_name' => 'G', 'business_date' => today(), 'opened_at' => $at]);
        DB::table('payments')->insert(['bill_id' => $bill->id, 'shift_id' => $shift->id, 'payment_method_id' => 1, 'user_id' => User::first()->id, 'idempotency_key' => (string) Str::uuid(), 'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => $at]);
    }

    public function test_recent_orders_are_newest_first_max_six_and_today_only()
    {
        $this->seed(MenuCategorySeeder::class);
        $this->travelTo(now('Asia/Jakarta')->setTime(14, 0));
        $user = $this->owner();
        $this->order(now()->subDay()->toDateTimeString());
        foreach (range(1, 7) as $i) {
            $this->order(now()->subMinutes(80 - $i * 10)->toDateTimeString(), $i === 7 ? 'voided' : 'served', $i * 1000);
        }

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->has('recent_orders', 6)
            ->where('recent_orders.0.total', 7000)
            ->where('recent_orders.0.status', 'voided')
            ->where('recent_orders.0.time', '10 min ago')
            ->where('recent_orders.0.table_or_pickup', 'Pickup P8 · Takeaway')
            ->where('recent_orders.5.total', 2000)
            ->where('recent_orders.5.time', '1 hr ago'));
    }

    public function test_recent_orders_show_to_owner_cashier_and_kitchen()
    {
        $this->seed(PermissionSeeder::class);
        foreach (['Dapur', 'Kasir', 'Owner'] as $role) {
            $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)))->get(route('dashboard'))
                ->assertInertia(fn ($page) => $page->has('recent_orders', 0));
        }
        $this->seed(MenuCategorySeeder::class);
        $this->order(now()->toDateTimeString());
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')))->get(route('dashboard'))->assertInertia(fn ($page) => $page->has('recent_orders', 1));
        $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')))->get(route('dashboard'))->assertInertia(fn ($page) => $page->has('recent_orders', 1));
    }

    public function test_change_pct_compares_with_the_same_window_yesterday()
    {
        $this->seed(MenuCategorySeeder::class);
        $this->travelTo(now('Asia/Jakarta')->setTime(14, 0));
        $user = $this->owner();
        // Yesterday before 14:00: 2 orders, Rp 100.000. After 14:00 yesterday must not count.
        foreach ([now()->subDay()->setTime(10, 0), now()->subDay()->setTime(11, 0), now()->subDay()->setTime(15, 0)] as $at) {
            $this->order($at->toDateTimeString());
            $this->pay($at->toDateTimeString(), $at->hour === 15 ? 900000 : 50000);
        }
        // Today: 3 orders, Rp 130.000.
        foreach ([10, 11, 12] as $h) {
            $this->order(now()->setTime($h, 0)->toDateTimeString());
        }
        $this->pay(now()->setTime(10, 0)->toDateTimeString(), 130000);

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            // 2 orders yesterday is under 5: a plain difference instead of +50%.
            ->where('stats.orders', ['value' => 3, 'change_pct' => null, 'change' => 1])
            ->where('stats.revenue', ['value' => 130000, 'change_pct' => 30]));
    }

    public function test_counts_from_five_yesterday_show_a_percent()
    {
        $this->seed(MenuCategorySeeder::class);
        $this->travelTo(now('Asia/Jakarta')->setTime(14, 0));
        foreach (range(8, 12) as $h) {
            $this->order(now()->subDay()->setTime($h, 0)->toDateTimeString());
            $this->order(now()->setTime($h, 0)->toDateTimeString());
            $this->order(now()->setTime($h, 30)->toDateTimeString());
        }
        $this->actingAs($this->owner())->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('stats.orders', ['value' => 10, 'change_pct' => 100]));
    }

    public function test_change_pct_is_null_when_yesterday_is_zero_and_money_follows_the_permission()
    {
        $this->seed(MenuCategorySeeder::class);
        $user = $this->owner();
        $this->order(now()->toDateTimeString());
        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('stats.orders.change_pct', null)->where('stats.orders.change', 1)->where('stats.revenue.change_pct', null)->missing('stats.revenue.change'));

        // The kitchen: how many orders, in the same chart, without any money or guest name.
        $dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
        $this->actingAs($dapur)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->missing('stats.revenue')->missing('sales_by_hour')->has('stats.orders')
            ->where('orders_by_hour', [['hour' => now()->hour, 'total' => 1]])
            ->has('recent_orders', 1)->where('recent_orders.0.total', null)->where('recent_orders.0.guest', null));

        // The cashier sees today's sales but still cannot open the Sales Report.
        $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
        $this->actingAs($kasir)->get(route('dashboard'))->assertInertia(fn ($page) => $page->has('stats.revenue')->has('sales_by_hour')->where('recent_orders.0.total', 10000));
        $this->get('/reports/sales')->assertForbidden();

        // Someone who may see no orders at all gets no Recent Orders card rather than a false "none yet".
        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('recent_orders', null));
    }
}
