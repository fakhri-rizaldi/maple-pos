<?php

it('renders every base component on the dev kit page', function () {
    visit('/dev/kit')
        ->assertSee('Button')
        ->assertSee('Badge')
        ->assertSee('PIN input')
        ->assertSee('Stat card')
        ->assertSee('Rp 162.800')
        ->assertNoJavascriptErrors();
});

it('formats rupiah and parses discounts in the browser', function () {
    visit('/dev/kit')
        ->assertSee('formatRupiah(162800) = Rp 162.800')
        ->assertSee("parseDiscount('10%') = percent 10")
        ->assertSee("parseDiscount('7.000') = amount 7000")
        ->assertSee("parseDiscount('abc') = invalid")
        ->assertNoJavascriptErrors();
});

it('takes PIN digits typed key by key and filled in one go', function () {
    $page = visit('/dev/kit')->typeSlowly('input[aria-label="Digit 1 of 6"]:not([aria-invalid])', '1234');
    $page->assertSee('PIN value: 1234');

    visit('/dev/kit')->type('input[aria-label="Digit 1 of 6"]:not([aria-invalid])', '123456')
        ->assertSee('PIN value: 123456')
        ->assertNoJavascriptErrors();
});

it('clears a filled PIN cell when the key press is not reported as Backspace', function () {
    // Filling the cell with '' fires only an input event, like an IME that sends key "Unidentified".
    visit('/dev/kit')->type('input[aria-label="Digit 1 of 6"]:not([aria-invalid])', '123456')
        ->type('input[aria-label="Digit 3 of 6"]:not([aria-invalid])', '')
        ->assertSee('PIN value: 12456')
        ->assertNoJavascriptErrors();
});

it('slides the segmented toggle by click and arrow keys', function () {
    visit('/dev/kit')
        ->assertAttribute('[aria-label="Discount unit"] [role=radio]:first-of-type', 'aria-checked', 'true')
        ->click('[aria-label="Discount unit"] [role=radio]:last-of-type')
        ->assertAttribute('[aria-label="Discount unit"] [role=radio]:last-of-type', 'aria-checked', 'true')
        ->keys('[aria-label="Discount unit"] [role=radio]:last-of-type', 'ArrowLeft')
        ->assertAttribute('[aria-label="Discount unit"] [role=radio]:first-of-type', 'aria-checked', 'true')
        ->assertNoJavascriptErrors();
});
