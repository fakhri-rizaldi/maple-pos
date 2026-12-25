<?php

use App\Models\Ingredient;
use App\Models\Unit;
use Database\Seeders\DemoSeeder;

it('offers a shared ingredient in the recipe picker and explains what to enter', function (int $w, int $h) {
    $this->seed(DemoSeeder::class);
    Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => Unit::where('symbol', 'ml')->value('id'), 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
    actingAsDemo('hendra');

    visit('/menu')->resize($w, $h)
        ->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name="Recipe"]')
        ->click('button:has-text("Add ingredient")')->click('[aria-label="Ingredient"]')
        ->click('[role=option]:has-text("Frying oil · Shared")')
        ->assertSee('Only what this dish uses up, e.g. for sautéing. Oil reused in the fryer is counted when you tap Replace.')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->fill('[role=dialog] div.border-b:has-text("Frying oil") [aria-label="Quantity"]', '15')
        ->click('button:has-text("Save changes")')->assertSee('Item saved')
        ->navigate('/ingredients')->click('[aria-label="Edit Frying oil"]')
        ->assertSee('Also used per portion in: Cheese Burger. Each portion takes its recipe amount from stock; Replace takes one batch.')
        ->assertNoJavaScriptErrors();
})->with([[375, 812], [1440, 900]]);
