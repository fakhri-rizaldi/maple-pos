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
