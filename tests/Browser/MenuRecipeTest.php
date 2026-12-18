<?php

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
