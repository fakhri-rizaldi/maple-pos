<?php

use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\User;
use App\Services\BusinessDay;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->seed(DemoSeeder::class));

it('refuses unless MAPLE_DEMO_DATA is on', function () {
    config(['maple.demo_data' => false]);

    $this->artisan('maple:demo-history', ['--days' => 1])->assertFailed();
    expect(Order::count())->toBe(0);
});

it('builds history whose sales report equals payments minus refunds', function () {
    config(['maple.demo_data' => true]);

    $this->artisan('maple:demo-history', ['--days' => 2])->assertSuccessful();

    $paid = (int) Payment::sum('total');
    $refunded = (int) Payment::whereNotNull('refunded_at')->sum('total');
    expect(Shift::count())->toBe(4)->and(Shift::whereNull('closed_at')->count())->toBe(0)
        ->and(Order::count())->toBeGreaterThan(40)
        ->and($paid)->toBeGreaterThan(0)
        ->and(Ingredient::where('stock_qty', '<', 0)->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0); // the fake history leaves the bell empty

    $today = BusinessDay::date();
    $this->actingAs(User::role('Owner')->first())
        ->get('/reports/sales?'.http_build_query(['range' => 'custom', 'from' => $today->subDays(2)->toDateString(), 'to' => $today->toDateString()]))
        ->assertInertia(fn (Assert $p) => $p->component('reports/sales')
            ->where('breakdown.total', $paid)->where('breakdown.refunds', $refunded)->where('breakdown.net', $paid - $refunded));
});

it('does not duplicate when run twice, and --fresh removes only demo rows', function () {
    config(['maple.demo_data' => true]);
    $this->artisan('maple:demo-history', ['--days' => 1])->assertSuccessful();
    $orders = Order::count();
    $this->artisan('maple:demo-history', ['--days' => 1])->assertSuccessful();
    expect(Order::count())->toBe($orders);

    // A real order, not tagged as demo.
    $bill = Order::first()->bill->replicate()->forceFill(['number' => 'BREAL']);
    $bill->save();
    Order::first()->replicate()->forceFill(['bill_id' => $bill->id, 'number' => '#REAL', 'idempotency_key' => (string) Illuminate\Support\Str::uuid()])->save();
    $stock = Ingredient::pluck('stock_qty', 'id')->all();

    $this->artisan('maple:demo-history', ['--days' => 1, '--fresh' => true])->assertSuccessful();

    expect(Order::where('number', '#REAL')->count())->toBe(1)->and(Order::count())->toBe($orders + 1);
    // Same seed, same day count: rebuilt history leaves the same stock as the first run did.
    expect(Ingredient::pluck('stock_qty', 'id')->all())->toEqual($stock);
});

it('refuses to seed while a bill or a shift is open', function () {
    config(['maple.demo_data' => true]);
    $cashier = User::factory()->create();

    $shift = \App\Services\ShiftService::open($cashier, 0, (string) \Illuminate\Support\Str::uuid());
    $this->artisan('maple:demo-history', ['--days' => 1])->assertFailed();

    $shift->forceFill(['closed_at' => now()])->save();
    \App\Models\Bill::forceCreate(['number' => 'FB-1', 'type' => 'takeaway', 'guest_name' => 'G', 'status' => 'open', 'business_date' => now()->toDateString(), 'opened_at' => now()]);
    $this->artisan('maple:demo-history', ['--days' => 1])->assertFailed();
    expect(Order::count())->toBe(0);
});
