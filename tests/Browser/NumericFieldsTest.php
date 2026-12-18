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
        ->fill('[aria-label="Price change"] >> nth=-1', '5000')->assertValue('[aria-label="Price change"] >> nth=-1', '5000')
        ->fill('[aria-label="Price change"] >> nth=-1', '')
        ->click('button:has-text("Save changes")')->wait(1)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Options"]')
        ->assertValue('internal:label="Min"i >> nth=-1', '')->assertValue('[aria-label="Price change"] >> nth=-1', '')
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
