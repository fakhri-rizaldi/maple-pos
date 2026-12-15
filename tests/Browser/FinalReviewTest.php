<?php

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Numbers;
use Database\Seeders\DemoSeeder;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->actingAs(User::role('Owner')->first());
});

it('reads an Indonesian decimal comma in the goods receipt qty', function () {
    $draft = GoodsReceipt::create(['number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')), 'received_on' => BusinessDay::date()->toDateString(), 'user_id' => auth()->id()]);
    $draft->lines()->create(GoodsReceiptLine::first()->only('ingredient_id', 'purchase_unit_id', 'qty', 'price', 'line_total', 'base_qty'));

    visit("/goods-receipts/{$draft->id}")->resize(1440, 900)
        ->fill('internal:label="Line 1 qty"i', '1,5')
        ->assertScript("document.querySelector('input[aria-label=\"Line 1 qty\"]').value === '1.5'");
});

it('offers a custom date range on stock history', function () {
    visit('/stock-history')->resize(1440, 900)
        ->assertScript("!document.querySelector('input[aria-label=\"From date\"]')")
        ->click('internal:role=combobox[name="Date range"i]')->click('internal:role=option[name="Custom…"i]')
        ->assertScript("!!document.querySelector('input[aria-label=\"From date\"]') && !!document.querySelector('input[aria-label=\"To date\"]')");
});

it('keeps the edit sheet open when Change photo is clicked', function () {
    $item = App\Models\MenuItem::first();
    $item->update(['photo_path' => 'menu/x.png']);

    visit('/menu')->resize(1440, 900)
        ->click("internal:role=button[name=\"Edit {$item->name}\"i]")
        ->click('internal:role=dialog >> internal:role=button[name="Change"s]')
        ->wait(1.5)
        ->assertSee('Edit item')
        ->assertDontSee('Menu item saved');

    expect(App\Models\AuditLog::where('action', 'menu.item_saved')->count())->toBe(0);
});
