<?php

use App\Models\Ingredient;
use App\Models\MenuItem;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
});

it('leaves option Min, Max and Price change empty with placeholders, and stores 0 / 1 / 0', function () {
    actingAsDemo('hendra');
    $item = MenuItem::where('name', 'Cheese Burger')->firstOrFail();

    $page = visit('/menu')->resize(1440, 960)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Options"]')
        ->click('button:has-text("Add option group")')
        ->fill('internal:label="Group name"i >> nth=-1', 'Zero defaults')
        ->fill('[aria-label="Choice name"] >> nth=-1', 'Plain')
        ->assertValue('internal:label="Min"i >> nth=-1', '')->assertAttribute('internal:label="Min"i >> nth=-1', 'placeholder', '0')
        ->assertValue('internal:label="Max"i >> nth=-1', '')->assertAttribute('internal:label="Max"i >> nth=-1', 'placeholder', '1')
        ->assertValue('[aria-label="Price change"] >> nth=-1', '')->assertAttribute('[aria-label="Price change"] >> nth=-1', 'placeholder', 'Rp 0')
        ->type('[aria-label="Price change"] >> nth=-1', '5000')->assertValue('[aria-label="Price change"] >> nth=-1', '5000')
        ->fill('[aria-label="Price change"] >> nth=-1', '')
        ->click('button:has-text("Save changes")')->wait(1)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Options"]')
        ->assertValue('internal:label="Min"i >> nth=-1', '')->assertValue('[aria-label="Price change"] >> nth=-1', '')
        ->assertValue('internal:label="Max"i >> nth=-1', '1')
        ->assertNoJavaScriptErrors();

    $g = $item->fresh()->optionGroups->firstWhere('name', 'Zero defaults');
    expect($g->min_select)->toBe(0)->and($g->max_select)->toBe(1)->and($g->choices->first()->price_delta)->toBe(0);
});

it('refuses an empty opening cash and opens the shift with 0', function () {
    actingAsDemo('tazrin');
    visit('/pos')->resize(1280, 800)
        ->click('[role=dialog] button:has-text("Start shift")')
        ->assertSee('Enter the cash in the drawer, or 0')
        ->fill('internal:label="Opening cash in the drawer"i', '0')
        ->click('[role=dialog] button:has-text("Start shift")')
        ->assertDontSee('Opening cash')->assertNoJavaScriptErrors();

    expect(\App\Models\Shift::count())->toBe(1);
});

it('shows a min stock of 0 empty with the placeholder and keeps 0 on save', function () {
    actingAsDemo('hendra');
    $i = Ingredient::firstOrFail();
    $i->forceFill(['min_stock' => 0])->save();

    visit('/ingredients')->resize(1440, 960)
        ->click("[aria-label=\"Edit {$i->name}\"]")
        ->assertValue('internal:label="Min stock"i', '')->assertAttribute('internal:label="Min stock"i', 'placeholder', '0')
        ->click('[role=dialog] button:has-text("Save changes")')->wait(1)
        ->assertNoJavaScriptErrors();

    expect((float) $i->fresh()->min_stock)->toBe(0.0);
});

it('saves a new supplier with an empty lead time as 1', function () {
    actingAsDemo('hendra');

    visit('/suppliers')->resize(1440, 960)
        ->click('button:has-text("Add supplier")')
        ->assertValue('internal:label="Lead time"i', '')->assertAttribute('internal:label="Lead time"i', 'placeholder', '1')
        ->fill('internal:label="Supplier name"i', 'Empty Lead Co')
        ->click('[role=dialog] button:has-text("Add supplier")')->wait(1)
        ->assertNoJavaScriptErrors();

    expect(\App\Models\Supplier::firstWhere('name', 'Empty Lead Co')->lead_time_days)->toBe(1);
});

it('saves an Insights number left empty as its default', function () {
    actingAsDemo('hendra');
    \App\Services\Insights\Params::save(['forecast' => ['history_weeks' => 20, 'weight_bands' => [[1, 20, 1]]]]);

    visit('/settings?section=insights')->resize(1440, 960)
        ->fill('internal:label="Weeks of history"i >> nth=0', '')
        ->assertAttribute('internal:label="Weeks of history"i >> nth=0', 'placeholder', '12')
        ->click('button:has-text("Save changes")')->wait(1)
        ->assertNoJavaScriptErrors();

    expect(\App\Services\Insights\Params::current()->get('forecast.history_weeks'))->toBe(12);
});

it('shows a tax of 0 as 0, refuses an empty tax, and saves an empty service charge as 0', function () {
    actingAsDemo('hendra');
    \App\Models\Setting::put('tax_rate', 0);
    \App\Models\Setting::put('service_rate', 5);

    $page = visit('/settings')->resize(1440, 960)
        ->click('button:has-text("Tax & service")')
        ->assertValue('internal:label="Tax rate (%)"i', '0')
        ->fill('internal:label="Tax rate (%)"i', '')
        ->click('button:has-text("Save changes")')
        ->assertSee('Enter the tax rate, or 0');
    expect(\App\Models\Setting::get('tax_rate'))->toBe(0);

    $page->fill('internal:label="Tax rate (%)"i', '11')
        ->fill('internal:label="Service charge (%)"i', '')
        ->assertAttribute('internal:label="Service charge (%)"i', 'placeholder', '0')
        ->click('button:has-text("Save changes")')->wait(1)
        ->assertNoJavaScriptErrors();
    expect(\App\Models\Setting::get('tax_rate'))->toBe(11)->and(\App\Models\Setting::get('service_rate'))->toBe(0);
});

it('turns service on takeaway items on from Tax & service', function () {
    actingAsDemo('hendra');

    visit('/settings')->resize(1440, 960)
        ->click('button:has-text("Tax & service")')
        ->assertSee('Off: takeaway items in a dine-in bill have no service charge.')
        ->click('role=switch[name="Charge service on takeaway items"]')
        ->click('button:has-text("Save changes")')->wait(1)
        ->assertNoJavaScriptErrors();
    expect(\App\Models\Setting::get('service_on_takeaway'))->toBeTrue();
});
