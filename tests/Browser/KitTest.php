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
