<?php

use App\Models\MenuItem;
use App\Models\Setting;
use App\Services\BillMath;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    Setting::put('tax_rate', 11);
    Setting::put('service_rate', 5);
});

it('sets menu prices before or including tax and service taxed or not, with a live example of a Rp 100.000 bill', function () {
    actingAsDemo('hendra');
    $page = visit('/settings?section=tax')->resize(1440, 960)
        ->assertSee('Tax & service charge')->assertSee('Menu prices')->assertSee('Before tax')->assertSee('Include tax')->assertSee('Taxed')->assertSee('Not taxed')
        ->assertSee('Total Rp 116.550') // today's behaviour: before tax, service taxed
        ->click('role=radio[name="Include tax"]')->assertSee('PPN 11% included: Rp 9.909')->assertSee('PPN on service: Rp 495')->assertSee('Total Rp 104.999')
        ->click('role=radio[name="Not taxed"]')->assertSee('Total Rp 104.504')
        ->click('role=radio[name="Before tax"]')->assertSee('Total Rp 116.000')
        ->click('role=radio[name="Include tax"]')
        ->click('button:has-text("Printer & receipt")')->assertSeeIn('[data-print-area]', 'PPN 11% included')->assertDontSeeIn('[data-print-area]', 'Tax 11%')
        ->click('button:has-text("Tax & service")')
        ->click('button:has-text("Save changes")')->wait(1)
        ->assertNoJavaScriptErrors();

    expect(Setting::get('tax_included'))->toBeTrue()->and(Setting::get('service_taxed'))->toBeFalse();

    foreach ([375, 768, 1024] as $w) {
        $page->resize($w, 900)->assertSee('Total Rp 104.504');
        expect($page->script('document.documentElement.scrollWidth'))->toBeLessThanOrEqual($w);
    }
});

it('prints "PPN 11% included" on the receipt of a payment priced with tax included, with nothing added to the total', function () {
    Setting::put('service_rate', 0);
    Setting::put('tax_included', true);
    $user = actingAsDemo('tazrin');
    openShift($user);
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => 1, 'choice_ids' => []]]], $user, (string) Str::uuid());
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500_000, (string) Str::uuid(), $user);
    $price = $order->lines[0]->unit_price;
    $rp = fn (int $n) => number_format($n, 0, ',', '.');

    expect($payment->total)->toBe((int) (round($price / 100) * 100))->and($payment->tax)->toBe(intdiv($price * 11, 111));
    visit("/payments/{$payment->id}/receipt")->resize(1440, 960)
        ->assertSee('PPN 11% included')->assertSee($rp($payment->tax))->assertSee('TOTAL')->assertSee('Rp '.$rp($payment->total))->assertDontSee('Tax 11%')
        ->assertNoJavaScriptErrors();
});

it('updates the total on an open till when the owner switches the tax mode, on the next live reload', function () {
    Setting::put('service_rate', 0);
    $user = actingAsDemo('tazrin');
    openShift($user);
    $total = fn () => 'Rp '.number_format(BillMath::quote([['amount' => 22000, 'discount' => 0]], null, 0, 11, 0, (int) Setting::get('rounding'), false, (bool) Setting::get('tax_included'))['total'], 0, ',', '.');

    $page = visit('/pos')->resize(1440, 960)->click('p:has-text("French Fries")')
        ->assertSeeIn('[aria-label="Order summary"]', 'Tax 11%')->assertSeeIn('[aria-label="Order summary"]', $before = $total());

    Setting::put('tax_included', true);
    $after = $total();
    expect($after)->not->toBe($before);

    // The 5-second live reload (the same one an Echo event triggers) brings the new rates.
    $page->wait(6)->assertSeeIn('[aria-label="Order summary"]', 'PPN 11% included')->assertSeeIn('[aria-label="Order summary"]', $after)
        ->assertNoJavaScriptErrors();
});
