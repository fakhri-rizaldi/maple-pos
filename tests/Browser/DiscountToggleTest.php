<?php

use App\Models\MenuItem;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Table;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

/** Opens the payment dialog of an open bill with one Rp 50.000 line (2 x Rp 25.000). */
function discountDialog()
{
    test()->seed(DemoSeeder::class);
    MenuItem::firstWhere('name', 'French Fries')->update(['price' => 25_000]);
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $tazrin, (string) Str::uuid());

    return visit('/pos')->resize(1280, 800)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment');
}

const LINE = '[aria-label="Discount for French Fries"]';
const LINE_TYPE = '[aria-label="Discount for French Fries type"]';
const BILL = '[aria-label="Discount for the whole bill"]';
const BILL_TYPE = '[aria-label="Discount for the whole bill type"]';

it('applies a line discount in percent', function () {
    discountDialog()->click(LINE_TYPE.' [role=radio]:has-text("%")')->fill(LINE, '10')
        ->assertSee('Rp 45.000')->assertSee('Rp 50.000')->assertNoJavaScriptErrors();
});

it('blocks payment above 100%', function () {
    discountDialog()->click(LINE_TYPE.' [role=radio]:has-text("%")')->fill(LINE, '150')
        ->assertSee('Max 100%')->assertDisabled('button:has-text("Pay Rp")')->assertNoJavaScriptErrors();
});

it('groups an amount with dots and clears the text when the mode switches', function () {
    discountDialog()->fill(LINE, '5000')->assertValue(LINE, '5.000')
        ->click(LINE_TYPE.' [role=radio]:has-text("%")')->assertValue(LINE, '')->assertNoJavaScriptErrors();
});

it('records a percent bill discount applied after the item discounts', function () {
    discountDialog()->click(LINE_TYPE.' [role=radio]:has-text("Rp")')->fill(LINE, '10000')
        ->click(BILL_TYPE.' [role=radio]:has-text("%")')->fill(BILL, '10')
        ->assertSeeIn('main, body', '−Rp 4.000') // 10% of the Rp 40.000 left after the item discount
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertMissing('button:has-text("Pay Rp")')->assertNoJavaScriptErrors();

    $payment = Payment::firstOrFail();
    expect($payment->bill_discount_type)->toBe('percent')->and($payment->bill_discount_value)->toBe(10)->and($payment->bill_discount_amount)->toBe(4_000);
    expect(OrderLine::firstWhere('discount_type', 'amount')?->discount_value)->toBe(10_000);
});
