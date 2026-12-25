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
    OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3_000_000, 'active_from' => today()->subYear()]);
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

/** Paket Hemat: Nasi Goreng 30.000 fixed, one drink: Es Teh 8.000 (+0) or Orange Juice 15.000 (+5.000). */
function paketHemat(int $price): Bundle
{
    [$ng, $teh, $oj] = [dish('Nasi Goreng', []), dish('Es Teh', []), dish('Orange Juice', [])];
    $ng->update(['price' => 30000]);
    $teh->update(['price' => 8000]);
    $oj->update(['price' => 15000]);
    $b = Bundle::create(['name' => 'Paket Hemat', 'price' => $price, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $ng->id, 'qty' => 1]);
    $g = $b->groups()->create(['name' => 'Minuman', 'pick' => 1, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $teh->id, 'upcharge' => 0, 'sort' => 0]);
    $g->options()->create(['menu_item_id' => $oj->id, 'upcharge' => 5000, 'sort' => 1]);

    return $b;
}

it('shows the guest saving per pick and warns when a pick costs more than buying separately', function (int $w, int $h) {
    paketHemat(40000);
    actingAsDemo('hendra');
    $page = visit('/menu?view=bundles')->resize($w, $h)->click('td:has-text("Paket Hemat")')
        ->assertSee('−Rp 2.000 – Rp 0')->assertSee('With Es Teh the bundle costs more than buying the items separately.');
    $page->fill('internal:label="Bundle price"i', '35000')
        ->assertSee('Rp 3.000 – Rp 5.000')->assertDontSee('costs more than buying')
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([[375, 812], [1440, 900]]);

it('counts the cheapest and dearest required option in the bundle HPP', function () {
    $box = stocked('Box', 1000);
    $box->forceFill(['avg_cost' => 1000])->save();
    $ice = stocked('Ice', 1000);
    $ice->forceFill(['avg_cost' => 500])->save();
    $juice = dish('Juice', [$box->id => 2]);
    $temp = $juice->optionGroups()->create(['name' => 'Temperature', 'min_select' => 1, 'max_select' => 1]);
    $temp->choices()->create(['name' => 'Iced', 'sort' => 0])->recipeLines()->create(['ingredient_id' => $ice->id, 'base_qty' => 1]);
    $temp->choices()->create(['name' => 'Warm', 'sort' => 1]);
    Bundle::create(['name' => 'Juice Box', 'price' => 10000, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->create(['menu_item_id' => $juice->id, 'qty' => 1]);

    actingAsDemo('hendra');
    // The list shows the margin of the dearest case (2.500 of 10.000: 75%), never a rosier one than the form.
    visit('/menu?view=bundles')->resize(1440, 900)->assertSeeIn('tr:has-text("Juice Box")', '75%')->assertDontSeeIn('tr:has-text("Juice Box")', '80%')
        ->click('td:has-text("Juice Box")')->assertSee('Rp 2.000 – Rp 2.500')->assertNoJavaScriptErrors();
});

it('keeps a required option in the bundle HPP when every choice costs the same', function () {
    $box = stocked('Box', 1000);
    $box->forceFill(['avg_cost' => 1000])->save();
    $ice = stocked('Ice', 1000);
    $ice->forceFill(['avg_cost' => 500])->save();
    $juice = dish('Juice', [$box->id => 2]);
    $juice->optionGroups()->create(['name' => 'Temperature', 'min_select' => 1, 'max_select' => 1])
        ->choices()->create(['name' => 'Iced', 'sort' => 0])->recipeLines()->create(['ingredient_id' => $ice->id, 'base_qty' => 1]);
    Bundle::create(['name' => 'Juice Box', 'price' => 10000, 'days' => [1, 2, 3, 4, 5, 6, 7]])->items()->create(['menu_item_id' => $juice->id, 'qty' => 1]);

    actingAsDemo('hendra');
    visit('/menu?view=bundles')->resize(1440, 900)->click('td:has-text("Juice Box")')->assertSee('Rp 2.500')->assertDontSee('Rp 2.000')->assertNoJavaScriptErrors();
});
