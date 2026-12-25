<?php

use App\Models\Bundle;
use App\Models\MenuDiscount;
use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

it('shows the cards in the banner slot without sideways scroll, with touch-sized links on small screens', function (int $w, int $h) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    $page = visit('/dashboard')->resize($w, $h)
        ->assertSee('Active promos & bundles')->assertSee('Needs attention')->assertSee('Gross profit today')->assertSee('Net profit today')
        ->assertNoJavaScriptErrors();
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $page->assertScript('[...document.querySelectorAll("[data-test^=card-]")].every((c) => { const r = c.getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; })');
    $page->assertScript('document.querySelector("[data-slot=banner]") === null');
    $w < 1280 && $page->assertScript('[...document.querySelectorAll("[data-test=card-attention] a")].every((a) => a.getBoundingClientRect().height >= 40)');
})->with([[375, 812], [800, 1280], [1024, 768], [1440, 900]]);

// 100.000 of operating costs a day, a Burger at 20.000 gross.
it('words today\'s target and the month\'s break-even on the Net profit card', function (int $history, string $on, int $today, string $target, ?string $month, ?int $unitCost = null) {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3_100_000, 'active_from' => '2026-01-01']);
    $burger = tap(dish('Burger', [stocked('Bun', 10)->id => 1]))->update(['price' => 20000]);
    $history && soldOrder("$on 12:00:00", [$burger->id => $history]);
    $today && soldOrder(now()->toDateTimeString(), [$burger->id => $today]);
    $unitCost && DB::table('order_lines')->update(['unit_cost' => $unitCost]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));

    $page = visit('/dashboard');
    foreach ([[375, 812], [1024, 768], [1440, 900]] as [$w, $h]) {
        $page->resize($w, $h)->assertSeeIn('[data-test=card-gross]', 'Gross profit today')
            ->assertSeeIn('[data-test=card-net]', 'Net profit today')->assertSeeIn('[data-test=card-net]', $target);
        $month && $page->assertSeeIn('[data-test=card-net]', $month);
        $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
            ->assertScript('[...document.querySelectorAll("[data-test^=card-]")].every((c) => c.scrollWidth <= c.clientWidth)');
    }
    $page->assertNoJavaScriptErrors();
})->with([
    'short of the share' => [300, '2026-11-20', 1, "Need 4 more portions to cover today's operating costs", 'This month: 1 of 155 portions to break even'],
    'selling at a loss' => [300, '2026-11-20', 1, 'Not enough sales yet to estimate portions', null, 30000],
    'one portion short' => [300, '2026-11-20', 4, "Need 1 more portion to cover today's operating costs", 'This month: 4 of 155 portions to break even'],
    'covered' => [200, '2026-12-05', 6, "Today's operating costs are covered", 'This month: break-even reached'],
    'no sales yet' => [0, '2026-11-20', 0, 'Not enough sales yet to estimate portions', null],
]);

it('keeps long promo values and bundle names inside their cards', function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    $this->seed(DemoSeeder::class);
    $fries = MenuItem::firstWhere('name', 'French Fries');
    MenuDiscount::create(['name' => 'Weekday Lunch Special', 'type' => 'amount', 'value' => 5000, 'days' => [1, 2, 3, 4, 5, 6, 7], 'ends_at' => '14:00', 'starts_at' => '10:00', 'is_active' => true])->items()->attach($fries);
    Bundle::create(['name' => 'Board Night Combo', 'price' => 125000, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->create(['menu_item_id' => $fries->id, 'qty' => 2]);
    actingAsDemo('hendra');

    $page = visit('/dashboard')->assertSeeIn('[data-test=card-promos]', 'until 14:00')->assertSeeIn('[data-test=card-promos]', 'Board Night Combo');
    foreach ([[1280, 800], [1440, 900], [1536, 864]] as [$w, $h]) {
        $page->resize($w, $h)->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
            ->assertScript('[...document.querySelectorAll("[data-test^=card-]")].every((c) => c.scrollWidth <= c.clientWidth)')
            // Names are readable, not squeezed away by the values beside them.
            ->assertScript('[...document.querySelectorAll("[data-test=card-promos] p > span:first-child")].every((s) => s.scrollWidth <= s.clientWidth)');
    }
});
