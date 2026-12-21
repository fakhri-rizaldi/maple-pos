<?php

use App\Models\Bill;
use App\Models\Table;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    alwaysOpen();
    ShiftService::open(actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
});

it('reuses the name on the next table and locks it on the table\'s open bill', function () {
    $t4 = '/t/'.Table::firstWhere('name', 'T4')->qr_token;
    $t5 = '/t/'.Table::firstWhere('name', 'T5')->qr_token;
    $order = fn ($page) => $page->click('p:text-is("French Fries")')->click('[role=dialog] button:has-text("Add ·")')->click('button:has-text("Cart · 1")');
    $noSideways = 'document.documentElement.scrollWidth <= window.innerWidth';

    $page = visit($t4)->resize(375, 812);
    $order($page)->fill('internal:label="Your name"i', 'Rina')->click('Send order')->assertSee('waiting to be accepted');

    // No open bill on T5: this phone's last name is filled in, still editable.
    $page->navigate($t5);
    $order($page)->assertScript('document.querySelector("input[autocomplete=name]").value === "Rina" && !document.querySelector("input[autocomplete=name]").disabled');

    // T4 has Rina's open bill: the name is locked, and the second order joins that bill.
    $page->navigate($t4);
    $order($page)->assertScript('document.querySelector("input[autocomplete=name]").value === "Rina" && document.querySelector("input[autocomplete=name]").disabled')
        ->assertScript('document.querySelector("input[autocomplete=name]").getBoundingClientRect().height >= 40')->assertScript($noSideways)
        ->click('Send order')->assertSee('waiting to be accepted');
    expect(Bill::where('guest_name', 'Rina')->count())->toBe(1)->and(Bill::where('guest_name', 'Rina')->first()->orders()->count())->toBe(2);

    $page->resize(1440, 900)->navigate($t4);
    $order($page)->assertScript($noSideways)->assertNoJavaScriptErrors();
});
