<?php

use App\Models\Ingredient;
use App\Models\Opname;
use Database\Seeders\DemoSeeder;

it('asks why as soon as the count differs, and drops the reason once it matches again', function (int $width, int $height) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('budi');
    $first = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();
    $field = "internal:label=\"Counted {$first->name}\"i";
    $reason = "[aria-label=\"Reason for {$first->name}\"]";
    $same = (string) $first->stock_qty;

    visit('/stock-opname')->resize($width, $height)->click('button:has-text("Start count")')
        ->assertMissing($reason)
        ->fill($field, '0')->assertSeeIn($reason, 'Why is it different?')
        ->click($reason)->click('internal:role=option[name="Counting error"s]')->assertSeeIn($reason, 'Counting error')
        ->fill($field, $same)->assertMissing($reason)
        ->click('text=Count what is on the shelf') // leaving the field with a matching number clears the pick
        ->fill($field, '0')->assertSeeIn($reason, 'Why is it different?')
        ->click($reason)->click('internal:role=option[name="Theft or loss"s]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click('button:has-text("Save draft")')->assertSee('Draft saved')->assertSeeIn($reason, 'Theft or loss')
        ->assertNoJavaScriptErrors();

    expect(Opname::firstOrFail()->lines()->where('ingredient_id', $first->id)->first()->reason)->toBe('Theft or loss');
})->with([[375, 1400], [1024, 768]]); // tall phone: Playwright scrolling to the box would close its list
