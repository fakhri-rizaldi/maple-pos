<?php

use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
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
    ($this->as)('Owner');
    $this->get('/reports/costs')->assertOk();
    $this->post('/reports/costs', costPayload())->assertSessionHasNoErrors();
    $cost = OperatingCost::firstOrFail();
    expect($cost->monthly_amount)->toBe(5000000);

    $this->put("/reports/costs/{$cost->id}", costPayload(['monthly_amount' => 6000000, 'active_until' => '2026-12-31']))->assertSessionHasNoErrors();
    expect($cost->fresh()->monthly_amount)->toBe(6000000);

    $this->delete("/reports/costs/{$cost->id}");
    expect(OperatingCost::count())->toBe(0);
});

it('validates an operating cost', function () {
    ($this->as)('Owner');
    $this->post('/reports/costs', costPayload(['category' => 999999, 'monthly_amount' => 1.5]))->assertSessionHasErrors(['category', 'monthly_amount']);
    $this->post('/reports/costs', costPayload(['active_until' => '2026-11-01']))->assertSessionHasErrors('active_until');
});

it('keeps operating costs from Kasir and Dapur', function (string $role) {
    ($this->as)($role);
    $cost = OperatingCost::create(['category_id' => costCategory('Rent')] + costPayload());
    $this->get('/reports/costs')->assertForbidden();
    $this->post('/reports/costs', costPayload())->assertForbidden();
    $this->put("/reports/costs/{$cost->id}", costPayload())->assertForbidden();
    $this->delete("/reports/costs/{$cost->id}")->assertForbidden();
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
        $this->post('/reports/costs', $body)->assertSessionHasNoErrors();
        $cost = OperatingCost::sole();
        $this->put("/reports/costs/{$cost->id}", ['monthly_amount' => 2_600_000] + $body)->assertSessionHasNoErrors();

        $cost = $cost->fresh();
        expect($cost->monthAmount(CarbonImmutable::parse('2026-11-01')))->toBe(2_000_000)
            ->and($cost->monthAmount(CarbonImmutable::parse('2026-12-01')))->toBe(2_600_000);
        expect($this->get('/reports/costs')->inertiaProps('costs')[0]['monthly_amount'])->toBe(2_600_000);
    });
});
