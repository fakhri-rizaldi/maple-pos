<?php

use App\Models\InsightRun;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\DemoHistorySeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The full twelve weeks take minutes, so they are not run here; see DemoInsightsSeeder.
it('changes nothing without the site name or while real sales are open', function () {
    $this->seed(DemoSeeder::class);
    $cashier = User::firstWhere('username', 'tazrin');
    $host = parse_url(config('app.url'), PHP_URL_HOST);

    $this->artisan('maple:demo-insights', ['--until' => 'late'])->assertFailed();
    $this->artisan('maple:demo-insights', ['--site' => 'other.site'])->expectsOutputToContain('Cancelled')->assertFailed();
    $this->artisan('maple:demo-insights')->expectsQuestion("Type {$host} to continue", '')->assertFailed();

    openShift($cashier);
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::first()->id, 'guest_name' => 'Real', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]], $cashier, (string) Str::uuid());
    $this->artisan('maple:demo-insights', ['--site' => $host])->expectsOutputToContain('Close all open bills')->assertFailed();
    expect(Order::count())->toBe(1)->and(InsightRun::count())->toBe(0);
});

it('lets the demo history favour a pair of items', function () {
    $this->seed(DemoSeeder::class);
    $a = MenuItem::firstWhere('name', 'Cheese Burger')->id;
    $b = MenuItem::firstWhere('name', 'French Fries')->id;
    $seeder = app(DemoHistorySeeder::class);
    $seeder->pair = [$a, $b];
    $seeder->run(3);

    $with = fn (int $id) => DB::table('order_lines')->where('menu_item_id', $id)->distinct()->pluck('order_id');
    expect($with($a)->intersect($with($b))->count() / $with($a)->count())->toBeGreaterThan(0.5);
});

// Staging had a running promo: a demo cashier's 10% line discount landed on a promo line and the payment refused it.
it('seeds sales while a menu promo runs on every item', function () {
    $this->seed(DemoSeeder::class);
    \App\Models\MenuDiscount::create(['name' => 'All week', 'type' => 'percent', 'value' => 5, 'days' => [1, 2, 3, 4, 5, 6, 7], 'is_active' => true])
        ->items()->attach(MenuItem::pluck('id'));
    mt_srand(7);
    app(DemoHistorySeeder::class)->run(3);

    expect(Order::count())->toBeGreaterThan(0)
        ->and(DB::table('order_lines')->whereNotNull('menu_discount_id')->whereNotNull('discount_type')->where('discount_type', '!=', DB::raw("'percent'"))->exists())->toBeFalse();
});
