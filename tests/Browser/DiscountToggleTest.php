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
const BILL = '[aria-label="Discount for the whole bill"]';
const TYPE = '[aria-label="Discount type"]';
const PERCENT = TYPE.' [role=radio]:has-text("%")';

it('applies a line discount in percent', function () {
    discountDialog()->click(PERCENT)->fill(LINE, '10')
        ->assertSee('Rp 45.000')->assertSee('Rp 50.000')->assertNoJavaScriptErrors();
});

it('blocks payment above 100%', function () {
    discountDialog()->click(PERCENT)->fill(LINE, '150')
        ->assertSee('Max 100%')->assertDisabled('button:has-text("Pay Rp")')->assertNoJavaScriptErrors();
});

it('one toggle converts every field instead of clearing it, and switching back restores the typed value', function () {
    discountDialog()->fill(LINE, '5000')->assertValue(LINE, '5.000')->fill(BILL, '2000')
        ->click(PERCENT)->assertValue(LINE, '10')->assertValue(BILL, '4.44') // 5.000 of 50.000; 2.000 of 45.000
        ->click(TYPE.' [role=radio]:has-text("Rp")')->assertValue(LINE, '5.000')->assertValue(BILL, '2.000')->assertNoJavaScriptErrors();
});

it('shows a percent discount in rupiah after the toggle and records the percent that was typed', function () {
    discountDialog()->click(PERCENT)->fill(LINE, '10')->assertSee('Rp 45.000')
        ->click(TYPE.' [role=radio]:has-text("Rp")')->assertValue(LINE, '5.000')
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertMissing('button:has-text("Pay Rp")')->assertNoJavaScriptErrors();

    $line = OrderLine::firstOrFail();
    expect($line->discount_type)->toBe('percent')->and($line->discount_value)->toBe(10)->and($line->discount_amount)->toBe(5_000);
});

it('records percent line and bill discounts', function () {
    discountDialog()->click(PERCENT)->fill(LINE, '10')->fill(BILL, '10')
        ->click('Exact')->click('button:has-text("Pay Rp")')->assertMissing('button:has-text("Pay Rp")')->assertNoJavaScriptErrors();

    $payment = Payment::firstOrFail();
    expect($payment->bill_discount_type)->toBe('percent')->and($payment->bill_discount_value)->toBe(10)->and($payment->bill_discount_amount)->toBe(4_500);
    $line = OrderLine::firstOrFail();
    expect($line->discount_type)->toBe('percent')->and($line->discount_value)->toBe(10);
});
