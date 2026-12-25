<?php

use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\ParameterValue;
use Database\Seeders\DemoSeeder;

/** Opens the reason list. The box is scrolled into view first: the list closes on any scroll, including the one a click makes. */
function openReasons(mixed $page, string $reason): void
{
    $page->script("new Promise((done) => { document.querySelector('{$reason}').scrollIntoView({ block: 'center' }); requestAnimationFrame(() => requestAnimationFrame(done)); })");
    $page->click($reason);
}

it('asks why as soon as the count differs, and drops the reason once it matches again', function (int $width, int $height) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('budi');
    $first = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();
    $field = "internal:label=\"Counted {$first->name}\"i";
    $reason = "[aria-label=\"Reason for {$first->name}\"]";
    $same = (string) $first->stock_qty;

    $page = visit('/stock-opname')->resize($width, $height)->click('button:has-text("Start count")')
        ->assertMissing($reason)
        ->fill($field, '0')->assertSeeIn($reason, 'Why is it different?');
    openReasons($page, $reason);
    $page->assertScript("[...document.querySelectorAll('[role=option]')].length > 0 && [...document.querySelectorAll('[role=option]')].every((e) => e.getBoundingClientRect().height >= 39.5)")
        ->click('internal:role=option[name="Counting error"s]')->assertSeeIn($reason, 'Counting error')
        ->fill($field, $same)->assertMissing($reason)
        ->click('text=Count what is on the shelf') // leaving the field with a matching number clears the pick
        ->fill($field, '0')->assertSeeIn($reason, 'Why is it different?');
    openReasons($page, $reason);
    $page->click('internal:role=option[name="Theft or loss"s]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click('button:has-text("Save draft")')->assertSee('Draft saved')->assertSeeIn($reason, 'Theft or loss')
        ->assertNoJavaScriptErrors();

    expect(Opname::firstOrFail()->lines()->where('ingredient_id', $first->id)->first()->reason)->toBe('Theft or loss');
})->with([[375, 812], [1024, 768]]);

it('says why a reason was refused', function (int $width, int $height) {
    $this->seed(DemoSeeder::class);
    actingAsDemo('budi');
    $first = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();
    $reason = "[aria-label=\"Reason for {$first->name}\"]";

    $page = visit('/stock-opname')->resize($width, $height)->click('button:has-text("Start count")')
        ->fill("internal:label=\"Counted {$first->name}\"i", '0');
    openReasons($page, $reason);
    $page->click('internal:role=option[name="Counting error"s]');
    ParameterValue::where(['group' => 'opname_reason', 'name' => 'Counting error'])->update(['is_active' => false]); // switched off in Parameters meanwhile
    $page->click('button:has-text("Save draft")')->assertSee('Pick a value from Parameters.');
    openReasons($page, $reason);
    $page->click('internal:role=option[name="Theft or loss"s]')->assertDontSee('Pick a value from Parameters.')->assertNoJavaScriptErrors();
})->with([[375, 812], [1440, 960]]);
