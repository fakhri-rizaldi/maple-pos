<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
use App\Models\OperatingCostMonth;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Services\CostBreakdown;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->as = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
    $this->ml = Unit::where('symbol', 'ml')->first();
});

function costPayload(array $over = []): array
{
    return $over + ['name' => 'Rent', 'category' => costCategory('Rent'), 'monthly_amount' => 5000000, 'active_from' => '2026-12-01', 'active_until' => null];
}

function itemNamed(string $name): MenuItem
{
    return MenuItem::create(['menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'name' => $name, 'price' => 20000]);
}

it('seeds the new permissions for Owner and Dapur', function () {
    expect(Permission::whereIn('name', ['costs.manage', 'stock.replace_shared'])->count())->toBe(2)
        ->and(Role::findByName('Owner')->hasPermissionTo('costs.manage'))->toBeTrue()
        ->and(Role::findByName('Dapur')->hasPermissionTo('stock.replace_shared'))->toBeTrue()
        ->and(Role::findByName('Dapur')->hasPermissionTo('costs.manage'))->toBeFalse();
});

it('lets the owner add, change and delete an operating cost', function () {
    $this->travelTo('2026-12-01 09:00:00'); // the day it starts: an edit corrects it in place
    ($this->as)('Owner');
    $this->get('/operating-costs')->assertOk();
    $this->post('/operating-costs', costPayload())->assertSessionHasNoErrors();
    $cost = OperatingCost::firstOrFail();
    expect($cost->monthly_amount)->toBe(5000000);

    $this->put("/operating-costs/{$cost->id}", costPayload(['monthly_amount' => 6000000, 'active_until' => '2026-12-31']))->assertSessionHasNoErrors();
    expect($cost->fresh()->monthly_amount)->toBe(6000000);

    // Once it has run, "End this cost" stops it the day before; Delete then removes it.
    $this->travelTo('2026-12-25 09:00:00');
    $this->delete("/operating-costs/{$cost->id}?end=1")->assertSessionHasNoErrors();
    expect($cost->fresh()->active_until->toDateString())->toBe('2026-12-24');
    $this->delete("/operating-costs/{$cost->id}")->assertSessionHasNoErrors();
    expect(OperatingCost::count())->toBe(0);
});

it('validates an operating cost', function () {
    ($this->as)('Owner');
    $this->post('/operating-costs', costPayload(['category' => 999999, 'monthly_amount' => 1.5]))->assertSessionHasErrors(['category', 'monthly_amount']);
    $this->post('/operating-costs', costPayload(['active_until' => '2026-11-01']))->assertSessionHasErrors('active_until');
});

it('keeps operating costs from Kasir and Dapur', function (string $role) {
    ($this->as)($role);
    $cost = OperatingCost::create(['category_id' => costCategory('Rent')] + costPayload());
    $this->get('/operating-costs')->assertForbidden();
    $this->post('/operating-costs', costPayload())->assertForbidden();
    $this->put("/operating-costs/{$cost->id}", costPayload())->assertForbidden();
    $this->delete("/operating-costs/{$cost->id}")->assertForbidden();
})->with(['Kasir', 'Dapur']);

it('marks an ingredient shared and links it to menu items', function () {
    ($this->as)('Owner');
    $kentang = itemNamed('Kentang');
    $ayam = itemNamed('Ayam');
    $oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100]);
    $body = ['name' => 'Frying oil', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'purchase_units' => [],
        'shared_batch_qty' => 5000, 'shared_menu_item_ids' => [$kentang->id, $ayam->id]];

    $this->put("/ingredients/{$oil->id}", $body)->assertSessionHasNoErrors();
    expect($oil->fresh()->shared_batch_qty)->toBe(5000.0)
        ->and($oil->sharedMenuItems()->pluck('name')->sort()->values()->all())->toBe(['Ayam', 'Kentang'])
        ->and($kentang->sharedIngredients->pluck('name')->all())->toBe(['Frying oil']);

    $this->put("/ingredients/{$oil->id}", ['shared_batch_qty' => null] + $body)->assertSessionHasNoErrors();
    expect($oil->fresh()->shared_batch_qty)->toBeNull()->and($oil->sharedMenuItems()->count())->toBe(0);
});

it('accepts a shared ingredient in a recipe', function () {
    ($this->as)('Owner');
    $oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
    $payload = ['menu_category_id' => MenuCategory::where('name', 'Food')->value('id'), 'name' => 'Fries', 'price' => 20000, 'is_available' => true,
        'show_in_qr' => true, 'allow_notes' => true, 'option_groups' => [], 'recipe' => [['ingredient_id' => $oil->id, 'qty' => 10, 'unit_id' => $this->ml->id]]];

    $this->post('/menu', $payload)->assertSessionHasNoErrors();
    expect(MenuItem::sole()->recipeLines()->sole()->ingredient_id)->toBe($oil->id);
    $row = collect($this->get('/menu')->inertiaProps('ingredients'))->firstWhere('id', $oil->id);
    expect($row['shared'])->toBeTrue();
});

it('makes an ingredient shared while recipes use it', function () {
    ($this->as)('Owner');
    $water = Ingredient::create(['name' => 'Air mineral', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100]);
    itemNamed('Jus Alpukat')->recipeLines()->create(['ingredient_id' => $water->id, 'qty' => 100, 'unit_id' => $this->ml->id, 'base_qty' => 100]);

    $this->put("/ingredients/{$water->id}", ['name' => 'Air mineral', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'purchase_units' => [], 'shared_batch_qty' => 19000])
        ->assertSessionHasNoErrors();
    expect($water->fresh()->shared_batch_qty)->toBe(19000.0);
    $row = collect($this->get('/ingredients')->inertiaProps('ingredients'))->firstWhere('id', $water->id);
    expect($row['also_in_recipes'])->toBe(['Jus Alpukat']);
});

it('leaves the shared setting alone when the user lacks costs.manage', function () {
    $oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
    ($this->as)('Owner');
    Role::findOrCreate('Buyer', 'web')->syncPermissions(['master.ingredients']);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Buyer')));

    $this->put("/ingredients/{$oil->id}", ['name' => 'Frying oil 2', 'base_unit_id' => $this->ml->id, 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true, 'purchase_units' => [], 'shared_batch_qty' => null])->assertSessionHasNoErrors();
    expect($oil->fresh()->shared_batch_qty)->toBe(5000.0)->and($oil->name)->toBe('Frying oil');
});

describe('menu cost breakdown', function () {
    beforeEach(function () {
        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
        $this->flour = Ingredient::create(['name' => 'Flour', 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'yield_pct' => 100]);
        $this->flour->forceFill(['avg_cost' => 3000])->save();
        $this->oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => Unit::where('symbol', 'ml')->value('id'), 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
        $this->oil->forceFill(['stock_qty' => 100000, 'avg_cost' => 20])->save();
        $this->fries = dish('Fries', [$this->flour->id => 2]); // recipe 6.000
        $this->drink = dish('Tea', []);
        $this->oil->sharedMenuItems()->attach($this->fries->id);
        OperatingCost::create(['name' => 'Rent', 'category_id' => costCategory('Rent'), 'monthly_amount' => 3000000, 'active_from' => today()->subYear()]);
        OperatingCost::create(['name' => 'Old', 'category_id' => costCategory('Other'), 'monthly_amount' => 999, 'active_from' => today()->subYear(), 'active_until' => today()->subDay()]);
    });

    it('adds the shared ingredient to HPP and spreads active overhead over 30-day portions', function () {
        // one finished cycle: 100000 rupiah batch over 125 portions = 800 per portion
        DB::table('shared_replacements')->insert([
            ['ingredient_id' => $this->oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->owner->id, 'replaced_at' => now()->subDays(3)],
            ['ingredient_id' => $this->oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->owner->id, 'replaced_at' => now()->subDay()],
        ]);
        soldOrder(now()->subDays(2)->toDateTimeString(), [$this->fries->id => 125]);
        $b = CostBreakdown::forItem($this->fries);
        expect($b)->toMatchArray(['recipe' => 6000, 'hpp' => 6800, 'hpp_pct' => 19.4, 'overhead' => 24000, 'full' => 30800, 'net' => 4200])
            ->and($b['shared'])->toBe([['name' => 'Frying oil', 'amount' => 800, 'cycles' => 1]]);
        expect(CostBreakdown::forItem($this->drink)['shared'])->toBe([]);
    });

    it('spreads overhead over portions of all menus, not just this item', function () {
        soldOrder(now()->subDays(2)->toDateTimeString(), [$this->fries->id => 125, $this->drink->id => 125]);
        expect(CostBreakdown::forItem($this->fries)['overhead'])->toBe(12000)
            ->and(CostBreakdown::forItem($this->drink, 3000000, 250)['overhead'])->toBe(12000);
    });

    it('has no overhead without portions; the page shows it to the Owner only', function () {
        $b = CostBreakdown::forItem($this->fries);
        expect($b)->toMatchArray(['hpp' => 6000, 'overhead' => null, 'full' => null, 'net' => null])->and($b['shared'][0]['cycles'])->toBe(0);
        $this->actingAs($this->owner)->get('/menu')->assertInertia(fn ($p) => $p->where("breakdowns.{$this->fries->id}.hpp", 6000));
        $manager = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('master.menu'));
        $this->actingAs($manager)->get('/menu')->assertInertia(fn ($p) => $p->where('breakdowns', null));
    });

    it('gives the bundle form the menu page HPP (shared ingredients too) and, to the Owner only, the overhead per portion', function () {
        DB::table('shared_replacements')->insert([
            ['ingredient_id' => $this->oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->owner->id, 'replaced_at' => now()->subDays(3)],
            ['ingredient_id' => $this->oil->id, 'batch_qty' => 5000, 'unit_cost' => 100000, 'user_id' => $this->owner->id, 'replaced_at' => now()->subDay()],
        ]);
        soldOrder(now()->subDays(2)->toDateTimeString(), [$this->fries->id => 125]);

        $this->actingAs($this->owner)->get('/menu')->assertInertia(fn ($p) => $p->where('overhead_per_portion', 24000)->where('catalog', fn ($c) => collect($c)->firstWhere('id', $this->fries->id)['cost'] === 6800));
        $bundler = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('master.bundles'));
        $this->actingAs($bundler)->get('/menu')->assertInertia(fn ($p) => $p->where('overhead_per_portion', null)->where('catalog', fn ($c) => collect($c)->firstWhere('id', $this->fries->id)['cost'] === 6800));
    });

    it('gives the bundle catalog the extra cost range of an item\'s required options', function () {
        $ice = Ingredient::create(['name' => 'Ice cube', 'base_unit_id' => Unit::where('symbol', 'pcs')->value('id'), 'yield_pct' => 100]);
        $ice->forceFill(['avg_cost' => 500])->save();
        $temp = $this->drink->optionGroups()->create(['name' => 'Temperature', 'min_select' => 1, 'max_select' => 1]);
        $temp->choices()->create(['name' => 'Iced', 'sort' => 0])->recipeLines()->create(['ingredient_id' => $ice->id, 'base_qty' => 1]);
        $temp->choices()->create(['name' => 'Warm', 'sort' => 1]);
        $this->drink->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1])
            ->choices()->create(['name' => 'Jelly', 'sort' => 0])->recipeLines()->create(['ingredient_id' => $ice->id, 'base_qty' => 9]); // optional: a bundle never asks
        $this->drink->recipeLines()->create(['ingredient_id' => $this->flour->id, 'qty' => 1, 'unit_id' => $this->flour->base_unit_id, 'base_qty' => 1]);

        $entry = fn () => collect($this->actingAs($this->owner)->get('/menu')->inertiaProps('catalog'))->keyBy('id');
        expect($entry()[$this->drink->id]['option_cost'])->toBe([0, 500])
            ->and($entry()[$this->fries->id]['option_cost'])->toBe([0, 0]);
    });

    it('counts margin, net and HPP% on the price before the PPN inside it when menu prices include tax', function () {
        $this->fries->update(['price' => 22200]);
        soldOrder(now()->subDays(2)->toDateTimeString(), [$this->fries->id => 125]); // overhead 3.000.000 / 125 = 24.000
        Setting::put('tax_rate', 11);
        $menu = fn () => $this->actingAs($this->owner)->get('/menu');

        // Prices before tax (the default): the price is the revenue, as before.
        expect(CostBreakdown::forItem($this->fries->fresh()))->toMatchArray(['hpp' => 6000, 'hpp_pct' => 27.0, 'full' => 30000, 'net' => -7800]);
        $menu()->assertInertia(fn ($p) => $p->where('tax', ['rate' => 11, 'included' => false])
            ->where('items', fn ($i) => collect($i)->firstWhere('id', $this->fries->id)['margin'] === 73));

        // Include tax: Rp 22.200 holds Rp 2.200 PPN, so the outlet earns Rp 20.000.
        Setting::put('tax_included', true);
        expect(CostBreakdown::forItem($this->fries->fresh()))->toMatchArray(['hpp' => 6000, 'hpp_pct' => 30.0, 'full' => 30000, 'net' => -10000]);
        $menu()->assertInertia(fn ($p) => $p->where('tax', ['rate' => 11, 'included' => true])
            ->where('items', fn ($i) => collect($i)->firstWhere('id', $this->fries->id)['margin'] === 70)
            ->where("breakdowns.{$this->fries->id}.net", -10000));
    });
});

/** A cost in a new category of the given kind. */
function costOfKind(string $kind, array $data): OperatingCost
{
    $category = OperatingCostCategory::create(['name' => ucfirst($kind), 'kind' => $kind]);

    return OperatingCost::create($data + ['category_id' => $category->id, 'monthly_amount' => 0, 'active_from' => '2026-01-01']);
}

describe('monthly costs', function () {
    beforeEach(fn () => Carbon::setTestNow('2026-12-25 12:00:00'));
    afterEach(fn () => Carbon::setTestNow());

    it('totals a month from fixed, variable, salary and depreciation costs', function () {
        costOfKind('fixed', ['name' => 'Rent', 'monthly_amount' => 8_000_000]);
        $gas = costOfKind('variable', ['name' => 'Gas']);
        $gas->months()->create(['month' => '2026-11-01', 'amount' => 1_200_000]);
        costOfKind('salary', ['name' => 'Tazrin', 'monthly_amount' => 4_000_000]);
        $stove = costOfKind('depreciation', ['name' => 'Kompor', 'asset_value' => 12_000_000, 'life_months' => 24]);
        $month = fn (string $m) => [CarbonImmutable::parse("$m-01"), CarbonImmutable::parse("$m-01")->endOfMonth()->startOfDay()];

        expect(CostBreakdown::monthly())->toBe(13_700_000)
            ->and(CostBreakdown::operating(...$month('2026-12')))->toBe(13_700_000)
            ->and(CostBreakdown::operating(...$month('2027-12')))->toBe(13_700_000)
            ->and(CostBreakdown::operating(...$month('2028-01')))->toBe(13_200_000)
            ->and($stove->monthAmount(CarbonImmutable::parse('2028-01-01')))->toBe(0)
            ->and($gas->fresh()->monthAmount(CarbonImmutable::parse('2026-10-01')))->toBe(0);
    });

    it('prorates each day at its own month', function () {
        $gas = costOfKind('variable', ['name' => 'Gas']);
        $gas->months()->create(['month' => '2026-12-01', 'amount' => 3_100_000]);
        $gas->months()->create(['month' => '2027-01-01', 'amount' => 6_200_000]);

        expect(CostBreakdown::operating(CarbonImmutable::parse('2026-12-31'), CarbonImmutable::parse('2027-01-01')))->toBe(100_000 + 200_000);
    });

    it('migrates old operating costs into categories', function () {
        $migration = require database_path('migrations/2026_12_25_000002_monthly_operating_costs.php');
        $migration->down();
        $row = fn (string $name, string $category, int $amount, string $from = '2026-10-01', ?string $until = null) => DB::table('operating_costs')->insert(['name' => $name, 'category' => $category, 'monthly_amount' => $amount, 'active_from' => $from, 'active_until' => $until]);
        $row('Sewa tempat', 'rent', 8_000_000);
        $row('Gaji karyawan', 'wages', 14_000_000);
        $row('Listrik', 'electricity', 2_500_000);
        $row('Gas LPG', 'gas', 1_200_000, '2026-12-16'); // started mid-month
        $row('Air & internet', 'other', 800_000);
        $row('Old gas', 'gas', 930_000, '2026-10-01', '2026-11-15'); // ended: past periods keep it
        $migration->up();

        expect(OperatingCost::with('category')->orderBy('id')->get()->map(fn ($c) => [$c->name, $c->category->name, $c->category->kind])->all())->toBe([
            ['Sewa tempat', 'Rent', 'fixed'],
            ['Wages (all staff)', 'Salary', 'salary'],
            ['Listrik', 'Electricity', 'variable'],
            ['Gas LPG', 'Gas', 'variable'],
            ['Air & internet', 'Other', 'fixed'],
            ['Old gas', 'Gas', 'variable'],
        ]);
        $total = fn (string $from, string $to) => CostBreakdown::operating(CarbonImmutable::parse($from), CarbonImmutable::parse($to));
        // As before the migration: 25.300.000 all month plus 16 of 31 days of the gas; November keeps 15 of 30 days of the old one.
        expect(CostBreakdown::monthly())->toBe(26_500_000)
            ->and($total('2026-12-01', '2026-12-31'))->toBe((int) round(25_300_000 + 1_200_000 * 16 / 31))
            ->and($total('2026-11-01', '2026-11-30'))->toBe(25_300_000 + 465_000)
            ->and(DB::table('operating_cost_months')->where('month', '2026-12-01')->sum('amount'))->toEqual(3_700_000);
    });

    it('keeps earlier months of a variable cost when its amount is edited on the costs screen', function () {
        ($this->as)('Owner');
        $body = costPayload(['name' => 'Listrik', 'category' => costCategory('Electricity'), 'monthly_amount' => 2_000_000, 'active_from' => '2026-10-01']);
        $this->post('/operating-costs', $body)->assertSessionHasNoErrors();
        $cost = OperatingCost::sole();
        $this->put("/operating-costs/{$cost->id}", ['monthly_amount' => 2_600_000] + $body)->assertSessionHasNoErrors();

        $cost = $cost->fresh();
        expect($cost->monthAmount(CarbonImmutable::parse('2026-11-01')))->toBe(2_000_000)
            ->and($cost->monthAmount(CarbonImmutable::parse('2026-12-01')))->toBe(2_600_000);
        expect($this->get('/operating-costs')->inertiaProps('costs')[0]['month_amount'])->toBe(2_600_000);
    });
});

describe('operating costs screen', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-12-15 12:00:00');
        ($this->as)('Owner');
    });
    afterEach(fn () => Carbon::setTestNow());

    $total = fn (string $from, string $to) => CostBreakdown::operating(CarbonImmutable::parse($from), CarbonImmutable::parse($to));

    it('redirects the old Reports address', function () {
        $this->get('/reports/costs')->assertRedirect('/operating-costs');
        $this->get('/reports/costs/shared')->assertRedirect('/operating-costs/shared');
    });

    it('adds, renames and deletes a category, listed in sort order', function () {
        $this->post('/operating-costs/categories', ['name' => 'Internet', 'kind' => 'fixed'])->assertSessionHasNoErrors();
        $category = OperatingCostCategory::where('name', 'Internet')->sole();
        $list = $this->get('/operating-costs')->inertiaProps('categories');
        expect(array_column($list, 'name'))->toBe(['Rent', 'Salary', 'Electricity', 'Gas', 'Other', 'Internet'])
            ->and($list[5])->toMatchArray(['id' => $category->id, 'kind' => 'fixed']);

        $this->put("/operating-costs/categories/{$category->id}", ['name' => 'Wifi', 'kind' => 'variable'])->assertSessionHasNoErrors();
        expect($category->fresh()->only('name', 'kind'))->toBe(['name' => 'Wifi', 'kind' => 'variable']);

        $this->post('/operating-costs/categories', ['name' => '', 'kind' => 'weekly'])->assertSessionHasErrors(['name', 'kind']);
        $this->delete("/operating-costs/categories/{$category->id}")->assertSessionHasNoErrors();
        expect(OperatingCostCategory::find($category->id))->toBeNull();
    });

    it('keeps a category in use: no delete, no change of kind', function () {
        $this->post('/operating-costs', costPayload())->assertSessionHasNoErrors();
        $id = costCategory('Rent');

        $this->deleteJson("/operating-costs/categories/{$id}")->assertStatus(422)->assertJsonValidationErrors(['category' => 'Move or delete its costs first']);
        $this->put("/operating-costs/categories/{$id}", ['name' => 'Rent', 'kind' => 'variable'])->assertSessionHasErrors('kind');
        expect(OperatingCostCategory::find($id)->kind)->toBe('fixed');
    });

    it('keeps categories from Kasir', function () {
        ($this->as)('Kasir');
        $id = costCategory('Gas');
        $this->post('/operating-costs/categories', ['name' => 'X', 'kind' => 'fixed'])->assertForbidden();
        $this->put("/operating-costs/categories/{$id}", ['name' => 'X', 'kind' => 'fixed'])->assertForbidden();
        $this->delete("/operating-costs/categories/{$id}")->assertForbidden();
    });

    it('adds a salary row from staff or for someone without a POS account', function () {
        $budi = tap(User::factory()->create(['name' => 'Budi']), fn ($u) => $u->assignRole('Kasir'));
        $base = ['category' => costCategory('Salary'), 'monthly_amount' => 3_000_000, 'active_from' => '2026-12-01'];

        $this->post('/operating-costs', $base + ['user_id' => $budi->id])->assertSessionHasNoErrors();
        $this->post('/operating-costs', $base + ['name' => 'Pak Udin', 'role_label' => 'Cleaner'])->assertSessionHasNoErrors();
        $this->post('/operating-costs', $base)->assertSessionHasErrors('name');

        $page = $this->get('/operating-costs');
        expect(collect($page->inertiaProps('costs'))->map(fn ($c) => [$c['name'], $c['user_id'], $c['role_label']])->all())
            ->toBe([['Budi', $budi->id, 'Kasir'], ['Pak Udin', null, 'Cleaner']])
            ->and(collect($page->inertiaProps('staff'))->firstWhere('id', $budi->id))->toBe(['id' => $budi->id, 'name' => 'Budi', 'role' => 'Kasir'])
            ->and(collect($page->inertiaProps('categories'))->firstWhere('name', 'Salary')['total'])->toBe(6_000_000)
            ->and($page->inertiaProps('total'))->toBe(6_000_000);
    });

    it('sets a variable amount per month and shows the month asked for', function () use ($total) {
        $gas = ['category' => costCategory('Gas'), 'name' => 'Gas', 'active_from' => '2026-11-01'];
        $this->post('/operating-costs', $gas + ['monthly_amount' => 1_000_000])->assertSessionHasNoErrors();
        $cost = OperatingCost::sole();
        $this->put("/operating-costs/{$cost->id}", $gas + ['monthly_amount' => 1_300_000, 'month' => '2026-12'])->assertSessionHasNoErrors();
        // An empty amount (the placeholder) writes no entry.
        $this->put("/operating-costs/{$cost->id}", $gas + ['monthly_amount' => null, 'month' => '2027-01'])->assertSessionHasNoErrors();

        expect($cost->months()->orderBy('month')->pluck('amount', 'month')->all())->toHaveCount(2)
            ->and($total('2026-11-01', '2026-11-30'))->toBe(1_000_000)
            ->and($total('2026-12-01', '2026-12-31'))->toBe(1_300_000);
        expect($this->get('/operating-costs')->inertiaProps('costs')[0])->toMatchArray(['month_amount' => 1_300_000, 'entry' => 1_300_000, 'previous' => 1_000_000]);
        $january = $this->get('/operating-costs?month=2027-01');
        expect($january->inertiaProps('month'))->toBe('2027-01')
            ->and($january->inertiaProps('costs')[0])->toMatchArray(['month_amount' => 1_300_000, 'entry' => null, 'previous' => 1_300_000])
            ->and($this->get('/operating-costs?month=2026-10')->inertiaProps('costs'))->toBe([]);
    });

    it('does not re-price the days before a change of a fixed or salary amount', function (string $category) use ($total) {
        $body = ['category' => costCategory($category), 'name' => 'Rent', 'monthly_amount' => 5_000_000, 'active_from' => '2026-12-01'];
        $this->post('/operating-costs', $body)->assertSessionHasNoErrors();
        $old = OperatingCost::sole();
        $this->put("/operating-costs/{$old->id}", ['monthly_amount' => 6_000_000] + $body)->assertSessionHasNoErrors();

        $new = OperatingCost::whereKeyNot($old->id)->sole();
        expect($old->fresh()->only('monthly_amount'))->toBe(['monthly_amount' => 5_000_000])
            ->and($old->fresh()->active_until->toDateString())->toBe('2026-12-14')
            ->and($new->active_from->toDateString())->toBe('2026-12-15')
            ->and($new->monthly_amount)->toBe(6_000_000)
            ->and($total('2026-12-01', '2026-12-14'))->toBe((int) round(5_000_000 * 14 / 31))
            ->and($total('2026-12-01', '2026-12-31'))->toBe((int) round(5_000_000 * 14 / 31 + 6_000_000 * 17 / 31));

        // A second change the same day, and a rename, keep the row.
        $this->put("/operating-costs/{$new->id}", ['monthly_amount' => 7_000_000, 'name' => 'Ruko', 'active_from' => '2026-12-15'] + $body)->assertSessionHasNoErrors();
        expect(OperatingCost::count())->toBe(2)->and($new->fresh()->only('name', 'monthly_amount'))->toBe(['name' => 'Ruko', 'monthly_amount' => 7_000_000]);
    })->with(['Rent', 'Salary']);

    it('starts a new amount at a later "Active from" date', function () use ($total) {
        $body = costPayload();
        $this->post('/operating-costs', $body);
        $old = OperatingCost::sole();
        $this->put("/operating-costs/{$old->id}", ['monthly_amount' => 6_000_000, 'active_from' => '2027-01-01'] + $body)->assertSessionHasNoErrors();

        expect($old->fresh()->active_until->toDateString())->toBe('2026-12-31')
            ->and($total('2026-12-01', '2026-12-31'))->toBe(5_000_000)
            ->and($total('2027-01-01', '2027-01-31'))->toBe(6_000_000);
    });

    it('never re-prices an ended cost', function () {
        $rent = costPayload(['active_from' => '2026-10-01', 'active_until' => '2026-11-30']);
        $this->post('/operating-costs', $rent)->assertSessionHasNoErrors();
        $cost = OperatingCost::sole();
        $this->put("/operating-costs/{$cost->id}", ['monthly_amount' => 9_000_000] + $rent)->assertSessionHasErrors('monthly_amount');

        $gas = ['category' => costCategory('Gas'), 'name' => 'Gas', 'monthly_amount' => 1_000_000, 'active_from' => '2026-10-01', 'active_until' => '2026-11-15'];
        $this->post('/operating-costs', $gas)->assertSessionHasNoErrors();
        $ended = OperatingCost::where('name', 'Gas')->sole();
        // No month given (the current one, after it ended): nothing to write to, so the field says so.
        $this->put("/operating-costs/{$ended->id}", ['monthly_amount' => 9_000_000] + $gas)->assertSessionHasErrors('monthly_amount');
        $this->putJson("/operating-costs/{$ended->id}", ['monthly_amount' => 9_000_000, 'month' => '2026-09'] + $gas)->assertStatus(422)->assertJsonValidationErrors('monthly_amount');
        $this->put("/operating-costs/{$ended->id}", ['monthly_amount' => 9_000_000, 'month' => '2026-10'] + $gas)->assertSessionHasErrors('monthly_amount');
        expect($ended->months()->pluck('amount')->all())->toBe([1_000_000]);
        // A month without an entry may still get its late bill.
        $this->put("/operating-costs/{$ended->id}", ['monthly_amount' => 1_100_000, 'month' => '2026-11'] + $gas)->assertSessionHasNoErrors();
        expect($ended->months()->orderBy('month')->pluck('amount')->all())->toBe([1_000_000, 1_100_000])
            ->and($cost->fresh()->monthly_amount)->toBe(5_000_000);
    });

    it('saves a variable cost ended before the month on screen while its entry is still in the form', function () {
        $gas = ['category' => costCategory('Gas'), 'name' => 'Gas', 'monthly_amount' => 1_000_000, 'active_from' => '2026-12-01'];
        $this->post('/operating-costs', $gas);
        $cost = OperatingCost::sole();
        $this->put("/operating-costs/{$cost->id}", ['month' => '2026-12', 'active_from' => '2026-11-01', 'active_until' => '2026-11-30'] + $gas)->assertSessionHasNoErrors();
        expect($cost->fresh()->active_until->toDateString())->toBe('2026-11-30');
    });

    it('ends a running cost instead of erasing its past days', function () use ($total) {
        $this->post('/operating-costs', costPayload());
        $cost = OperatingCost::sole();
        $this->travelTo('2026-12-25 09:00:00');
        $before = $total('2026-12-01', '2026-12-24');
        $this->delete("/operating-costs/{$cost->id}?end=1");

        expect($cost->fresh()->active_until->toDateString())->toBe('2026-12-24')
            ->and($total('2026-12-01', '2026-12-24'))->toBe($before)
            ->and($total('2026-12-01', '2026-12-31'))->toBe($before);
        // Already ended: nothing moves, even later.
        $this->travelTo('2027-02-01 09:00:00');
        $this->delete("/operating-costs/{$cost->id}?end=1");
        expect($cost->fresh()->active_until->toDateString())->toBe('2026-12-24');
    });

    it('deletes a cost for good, past months included, when Delete is chosen', function () use ($total) {
        $this->post('/operating-costs', costPayload());
        $cost = OperatingCost::sole();
        $this->travelTo('2026-12-25 09:00:00');
        $this->delete("/operating-costs/{$cost->id}")->assertSessionHasNoErrors();

        expect(OperatingCost::count())->toBe(0)
            ->and(OperatingCostMonth::count())->toBe(0)
            ->and($total('2026-12-01', '2026-12-24'))->toBe(0);
    });

    it('deletes a cost that starts today or later', function (string $from) {
        $this->post('/operating-costs', costPayload(['active_from' => $from]));
        $this->delete('/operating-costs/'.OperatingCost::sole()->id);
        expect(OperatingCost::count())->toBe(0);
    })->with(['2026-12-15', '2027-01-01']);

    it('edits a cost that has not started in place', function () {
        $body = costPayload(['active_from' => '2027-01-01']);
        $this->post('/operating-costs', $body);
        $this->put('/operating-costs/'.OperatingCost::sole()->id, ['monthly_amount' => 6_000_000] + $body)->assertSessionHasNoErrors();
        expect(OperatingCost::sole()->monthly_amount)->toBe(6_000_000)->and(OperatingCost::sole()->active_from->toDateString())->toBe('2027-01-01');
    });

    it('keeps the staff member on the new row of a salary change', function () {
        $budi = User::factory()->create(['name' => 'Budi']);
        $body = ['category' => costCategory('Salary'), 'user_id' => $budi->id, 'monthly_amount' => 3_000_000, 'active_from' => '2026-12-01'];
        $this->post('/operating-costs', $body);
        $old = OperatingCost::sole();
        $this->put("/operating-costs/{$old->id}", ['monthly_amount' => 3_500_000] + $body)->assertSessionHasNoErrors();
        expect(OperatingCost::whereKeyNot($old->id)->sole()->only('user_id', 'name', 'monthly_amount'))->toBe(['user_id' => $budi->id, 'name' => 'Budi', 'monthly_amount' => 3_500_000]);
    });

    it('charges depreciation by whole months from the month it starts', function () use ($total) {
        $category = OperatingCostCategory::create(['name' => 'Equipment', 'kind' => 'depreciation']);
        $this->post('/operating-costs', ['category' => $category->id, 'name' => 'Stove', 'asset_value' => 12_000_000, 'life_months' => 24, 'active_from' => '2026-12-20'])->assertSessionHasNoErrors();
        $this->post('/operating-costs', ['category' => $category->id, 'name' => 'Oven', 'active_from' => '2026-12-20'])->assertSessionHasErrors(['asset_value', 'life_months']);

        expect($total('2026-12-01', '2026-12-31'))->toBe(500_000)
            ->and($total('2028-11-01', '2028-11-30'))->toBe(500_000)
            ->and($total('2028-12-01', '2028-12-31'))->toBe(0)
            ->and($this->get('/operating-costs')->inertiaProps('costs')[0]['month_amount'])->toBe(500_000)
            ->and($this->get('/operating-costs?month=2028-12')->inertiaProps('costs'))->toBe([]);
        // Sold on the 10th: that month still counts whole, as the first one does.
        OperatingCost::sole()->update(['active_until' => '2027-01-10']);
        expect($total('2027-01-01', '2027-01-31'))->toBe(500_000)->and($total('2027-02-01', '2027-02-28'))->toBe(0);
    });
});
