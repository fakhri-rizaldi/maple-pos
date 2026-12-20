<?php

use App\Models\Ingredient;
use App\Models\Opname;
use Database\Seeders\DemoSeeder;

it('starts straight into the count sheet and shows a red negative difference for a lower count', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('budi');
    $milk = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();

    visit('/stock-opname')->resize(1440, 960)
        ->click('button:has-text("Start count")')
        ->assertSee('Starts at the system quantity; change only what differs.')
        ->assertSee('System')->assertSee('Difference')
        ->fill("internal:label=\"Counted {$milk->name}\"i", '0')
        ->assertSeeIn('tbody tr:first-child td:nth-child(5)', '−')
        ->assertNoJavaScriptErrors();

    expect(Opname::count())->toBe(1);
    visit('/stock-opname')->resize(1440, 960)->assertSee('Continue count');
});

it('prefills counted with the system quantity and selects it on focus', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
    $first = Ingredient::where('is_active', true)->orderBy('name')->firstOrFail();
    $total = Ingredient::where('is_active', true)->count();

    $page = visit('/stock-opname')->resize(1440, 960)->click('button:has-text("Start count")');
    $sys = $page->script("document.querySelector('tbody tr:first-child td:nth-child(3)').textContent.trim()");
    $field = "internal:label=\"Counted {$first->name}\"i";
    expect($page->script("document.querySelector('tbody tr:first-child input').value.replace(/\\s/g, '')"))->toBe(preg_replace('/\\s/', '', $sys));
    $page->click($field);
    expect($page->script("(() => { const i = document.querySelector('tbody tr:first-child input'); return i.value === i.value.trim() && i.selectionStart === 0 && i.selectionEnd === i.value.length && i.value.length > 0; })()"))->toBeTrue();
    $page->fill($field, '0')->assertSeeIn('tbody tr:first-child td:nth-child(5)', '−')
        ->click('button:has-text("Submit count")')->assertSee('submitted for approval');
    visit('/stock-opname/'.Opname::firstOrFail()->id)->resize(1440, 960)
        ->assertSee('1 counted, '.($total - 1).' confirmed as system')->assertSee('As system')
        ->assertNoJavaScriptErrors();
    expect($sys)->not->toBeEmpty();
});

it('prefills the card layout at 744 and submits untouched rows as system', function () {
    $this->seed(DemoSeeder::class);
    actingAsDemo('hendra');
    $total = Ingredient::where('is_active', true)->count();

    $page = visit('/stock-opname')->resize(744, 1000)->click('button:has-text("Start count")');
    $sys = $page->script("document.querySelector('ul[aria-label=\"Count lines\"] li:first-child span.text-subtle-foreground').textContent.replace(/System|\\s/g, '').replace(/[^0-9.,]/g, '')");
    $val = $page->script("document.querySelector('ul[aria-label=\"Count lines\"] li:first-child input').value.replace(/\\s/g, '')");
    expect($val)->not->toBeEmpty()->and($sys)->toStartWith($val);
    $page->click('button:has-text("Submit count")')->assertSee('submitted for approval');
    visit('/stock-opname/'.Opname::firstOrFail()->id)->resize(1440, 960)
        ->assertSee("0 counted, {$total} confirmed as system")->assertNoJavaScriptErrors();
});
