<?php

use App\Models\Ingredient;
use App\Models\MenuItem;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $cost = fn (string $name, float $perBase) => Ingredient::firstWhere('name', $name)->forceFill(['avg_cost' => $perBase, 'yield_pct' => 100])->save();
    $cost('Cheddar slice', 2300);
    $cost('Burger sauce', 30);
    $cost('Tomato', 20);
    $extras = MenuItem::firstWhere('name', 'Cheese Burger')->optionGroups()->firstWhere('name', 'Extras');
    $extras->update(['max_select' => 3]);
    $extras->choices()->create(['name' => 'Free sauce', 'price_delta' => 0, 'sort' => 1])
        ->recipeLines()->create(['ingredient_id' => Ingredient::firstWhere('name', 'Burger sauce')->id, 'base_qty' => 20]);
    $extras->choices()->create(['name' => 'No tomato', 'price_delta' => 0, 'sort' => 2])
        ->recipeLines()->create(['ingredient_id' => Ingredient::firstWhere('name', 'Tomato')->id, 'base_qty' => -20]);
});

// Extra cheese +5.000 uses one 2.300 slice (54% margin); a free extra that adds sauce is a loss; "No tomato" saves 400.
it('shows what each option choice costs and earns', function (int $w, int $h) {
    actingAsDemo('hendra');
    visit('/menu')->resize($w, $h)->click('[aria-label="Edit Cheese Burger"]')->click('role=tab[name=/Options/]')
        ->assertSee('Extra cost Rp 2.300 · margin 54%')
        ->assertSee('Extra cost Rp 600 · free, you pay it')
        ->assertSee('Extra cost −Rp 400 · saves on ingredients')
        ->assertScript("[...document.querySelectorAll('[data-option-cost]')].find((e) => e.textContent.includes('free, you pay it')).classList.contains('text-destructive')", true)
        ->assertNoJavaScriptErrors()->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([[375, 812], [800, 1280], [1440, 900]]);
