<?php

use App\Models\Bundle;
use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Models\User;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    // 3.000.000 a month over 300 portions sold in 30 days: 10.000 overhead per portion.
    OperatingCost::query()->delete();
    OperatingCost::create(['name' => 'Rent', 'category' => 'rent', 'monthly_amount' => 3_000_000, 'active_from' => today()->subYear()]);
    soldOrder(now()->subDays(2)->toDateTimeString(), [MenuItem::firstWhere('name', 'French Fries')->id => 300]);
    $id = fn (string $name) => MenuItem::firstWhere('name', $name)->id;
    $b = Bundle::create(['name' => 'Snack Box', 'price' => 60000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $id('Margherita Pizza'), 'qty' => 1]);
    $g = $b->groups()->create(['name' => 'Sides', 'pick' => 2, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $id('French Fries'), 'upcharge' => 0, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $id('Garden Salad'), 'upcharge' => 5000, 'sort' => 1]);
});

// Tap the row (not the pencil) and the form shows the Owner the overhead of its 3 portions and the net profit over the guest's picks.
it('opens a bundle from its row and shows overhead and net profit to the Owner', function (int $w, int $h) {
    actingAsDemo('hendra');
    $page = visit('/menu?view=bundles')->resize($w, $h)
        ->click('td:has-text("Snack Box")')
        ->assertSee('Edit bundle')->assertSee('Overhead')->assertSee('Rp 30.000')->assertSee('3 portions × Rp 10.000')->assertSee('Net profit')
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    $page->screenshot(false, "bundle-cost-{$w}");
})->with([[375, 812], [800, 1280], [1440, 900]]);

it('keeps overhead and net profit from a bundle manager without costs.manage', function () {
    $manager = User::factory()->create();
    $manager->givePermissionTo('master.bundles');
    $this->actingAs($manager);
    visit('/menu?view=bundles')->resize(1440, 900)->click('td:has-text("Snack Box")')
        ->assertSee('Cost (HPP)')->assertDontSee('Overhead')->assertDontSee('Net profit')->assertNoJavaScriptErrors();
});

// Main 10.000 HPP + 2 sides: Side A (HPP 2.000, +0) or Side B (HPP 6.000, +5.000). At 50.000: all A pays 50.000 for 14.000 HPP (72%),
// all B pays 60.000 for 22.000 (63%); less 3 portions × 10.000 overhead, the net is 6.000 to 8.000.
it('shows margin and net profit as a range over the guest\'s picks', function () {
    $box = stocked('Box', 1000);
    $box->forceFill(['avg_cost' => 1000])->save();
    [$main, $a, $b] = [dish('Main', [$box->id => 10]), dish('Side A', [$box->id => 2]), dish('Side B', [$box->id => 6])];
    $bundle = Bundle::create(['name' => 'Range Box', 'price' => 50000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $bundle->items()->create(['menu_item_id' => $main->id, 'qty' => 1]);
    $g = $bundle->groups()->create(['name' => 'Sides', 'pick' => 2, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $a->id, 'upcharge' => 0, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $b->id, 'upcharge' => 5000, 'sort' => 1]);

    actingAsDemo('hendra');
    visit('/menu?view=bundles')->resize(1440, 900)->click('td:has-text("Range Box")')
        ->assertSee('63% – 72%')->assertSee('Rp 6.000 – Rp 8.000')->assertNoJavaScriptErrors();
});
