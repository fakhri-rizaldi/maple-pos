<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\Supplier;
use Database\Seeders\DemoSeeder;

beforeEach(fn () => $this->seed(DemoSeeder::class));

function uxDraftReceipt(): array
{
    $gr = GoodsReceipt::create(['number' => 'GR-9100', 'supplier_id' => Supplier::firstOrFail()->id, 'received_on' => now()->toDateString(), 'user_id' => auth()->id()]);

    return [$gr, Ingredient::with('baseUnit')->whereHas('purchaseUnits')->firstOrFail()];
}

it('adds a purchase unit from the receipt line and keeps it on the saved draft', function (int $width) {
    actingAsDemo('hendra');
    [$gr, $ing] = uxDraftReceipt();

    $page = visit("/goods-receipts/{$gr->id}")->resize($width, 960)
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->click('[aria-label="Line 1 purchase unit"]')->click('[role=option]:has-text("+ Add purchase unit")')
        ->assertSee('Add purchase unit');
    if ($width < 1280) {
        $page->assertScript("[...document.querySelectorAll('[role=dialog] input, [role=dialog] button[type=submit]')].every((e) => e.getBoundingClientRect().height >= 40)");
    }
    $page->fill('internal:label="Unit name"s', 'Ux Box')->fill('internal:label="Contains"s', '12')
        ->click('[role=dialog] button[type=submit]')->assertSee('Purchase unit added')
        ->assertSeeIn('[aria-label="Line 1 purchase unit"]', 'Ux Box · 12 '.$ing->baseUnit->symbol)
        ->fill('[aria-label="Line 1 qty"]', '2')->fill('[aria-label="Line 1 price per unit"]', '10000')
        ->click('button:has-text("Save draft")')->assertSee('Draft saved');
    $page->assertNoJavaScriptErrors();

    $unit = $ing->purchaseUnits()->where('name', 'Ux Box')->sole();
    expect(GoodsReceipt::find($gr->id)->lines()->sole()->purchase_unit_id)->toBe($unit->id);
})->with([1440, 1024]);

it('does not offer Add purchase unit to the kitchen', function () {
    actingAsDemo('budi');
    [$gr, $ing] = uxDraftReceipt();

    visit("/goods-receipts/{$gr->id}")->resize(1024, 960)
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->click('[aria-label="Line 1 purchase unit"]')->assertDontSee('+ Add purchase unit');
});

it('posts a receipt from another store and shows it in the list', function (int $width) {
    actingAsDemo('hendra');
    [$gr, $ing] = uxDraftReceipt();

    $page = visit("/goods-receipts/{$gr->id}")->resize($width, 960)
        ->click('[aria-label="Supplier"]')->click('[role=option]:has-text("Other store")')
        ->assertSee('Store name');
    if ($width < 1280) {
        $page->assertScript("document.querySelector('input[placeholder=\"e.g. Toko Sinar\"]').getBoundingClientRect().height >= 40");
    }
    $page->fill('internal:label="Store name"s', 'Toko Sinar')
        ->click('button:has-text("Add line")')
        ->click('[aria-label="Line 1 ingredient"]')->click("[role=option]:has-text(\"{$ing->name}\")")
        ->click('[aria-label="Line 1 purchase unit"]')->click('[role=option]:not(:has-text("+ Add")) >> nth=0')
        ->fill('[aria-label="Line 1 qty"]', '2')->fill('[aria-label="Line 1 price per unit"]', '10000')
        ->click('button:has-text("Post receipt")')->assertSee('posted');
    $page->navigate('/goods-receipts')->assertSee('Other store · Toko Sinar')->assertNoJavaScriptErrors();

    expect($gr->fresh())->status->toBe('posted')->supplier_id->toBeNull()->store_name->toBe('Toko Sinar');
})->with([1440, 1024, 744]);
