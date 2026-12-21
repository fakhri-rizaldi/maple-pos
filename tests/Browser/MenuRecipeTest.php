<?php

use App\Models\MenuItem;
use Database\Seeders\DemoSeeder;

it('labels an empty recipe row picker "Pick ingredient"', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/menu')->resize(1440, 960)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Recipe"]')
        ->click('button:has-text("Add ingredient")')
        ->assertSeeIn('[aria-label="Ingredient"]', 'Pick ingredient')
        ->assertNoJavaScriptErrors();
});

it('filters the ingredient combobox by typing and picks with the keyboard, then saves the recipe', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/menu')->resize(1440, 960)
        ->click('[aria-label="Edit Iced Orange"]')->click('role=tab[name="Recipe"]')
        ->click('button:has-text("Add ingredient")')
        ->click('[aria-label="Ingredient"]')
        ->assertPresent('[role=option]:has-text("Burger bun")')
        ->type('[placeholder="Search ingredients"]', 'PICK')
        ->assertMissing('[role=option]:has-text("Burger bun")')
        ->assertPresent('[role=option]:has-text("Pickles")')
        ->type('[placeholder="Search ingredients"]', 'zzz')->assertSee('No ingredient found')
        ->type('[placeholder="Search ingredients"]', 'PICK')
        ->keys('[placeholder="Search ingredients"]', 'Enter')
        ->assertSee('Pickles')->assertMissing('[placeholder="Search ingredients"]')
        ->fill('internal:label="Quantity"s', '10')
        ->click('button:has-text("Save changes")')->assertSee('Item saved')
        ->assertNoJavaScriptErrors();

    $line = MenuItem::firstWhere('name', 'Iced Orange')->recipeLines()->sole();
    expect($line->ingredient->name)->toBe('Pickles')->and((float) $line->base_qty)->toBe(10.0);
});

it('picks an ingredient with a tap and closes on Escape without closing the sheet', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/menu')->resize(744, 1133)
        ->click('[aria-label="Edit Iced Orange"]')->click('role=tab[name="Recipe"]')
        ->click('button:has-text("Add ingredient")')
        ->assertScript("document.querySelector('[aria-label=Ingredient]').getBoundingClientRect().height >= 40")
        ->click('[aria-label="Ingredient"]')->keys('[placeholder="Search ingredients"]', 'Escape')
        ->assertMissing('[placeholder="Search ingredients"]')->assertPresent('[role=dialog]')
        ->click('[aria-label="Ingredient"]')->click('[role=option]:has-text("Tomato")')
        ->assertSee('Tomato')->assertNoJavaScriptErrors();
});

it('picks an ingredient for an option choice recipe from the combobox', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/menu')->resize(1440, 960)
        ->click('[aria-label="Edit Iced Orange"]')->click('role=tab[name="Options"]')
        ->click('button:has-text("Adjust ingredient") >> nth=0')
        ->click('[aria-label="Ingredient"]')->type('[placeholder="Search ingredients"]', 'lettu')->keys('[placeholder="Search ingredients"]', 'Enter')
        ->fill('internal:label="Quantity"s', '-2')
        ->click('button:has-text("Save changes")')->assertSee('Item saved')
        ->assertNoJavaScriptErrors();

    $choice = MenuItem::firstWhere('name', 'Iced Orange')->optionGroups()->first()->choices()->first();
    expect($choice->recipeLines()->sole()->ingredient->name)->toBe('Lettuce');
});

it('keeps the combobox panel inside the viewport for a row low in the sheet', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');

    visit('/menu')->resize(800, 700)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Recipe"]')
        ->click('button:has-text("Add ingredient")')
        ->click('[aria-label="Ingredient"]')
        ->assertScript("(() => { const r = document.querySelector('[role=listbox]').parentElement.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth })()")
        ->assertPresent('[role=option]:has-text("Tomato")')
        ->assertNoJavaScriptErrors();
});
