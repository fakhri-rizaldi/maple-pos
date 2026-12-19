<?php

use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('pays an open bill by QRIS: image, exact amount, Payment received', function () {
    $this->seed(DemoSeeder::class);
    Setting::put('qris_image_path', 'qris/test.png');
    DB::table('payment_methods')->where('name', 'QRIS')->update(['is_active' => true]);
    MenuItem::firstWhere('name', 'French Fries')->update(['price' => 25_000]);
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    OrderService::place(['type' => 'dine_in', 'table_id' => App\Models\Table::firstWhere('name', 'T3')->id, 'guest_name' => 'Joko',
        'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 2]]], $tazrin, (string) Str::uuid());

    visit('/pos')->resize(1280, 800)->click('button:has-text("Open bills")')->click('[aria-label^="Open bill "]')->click('internal:role=button[name="Pay bill"s]')->click('Take payment')
        ->click('internal:role=radio[name="QRIS"i]')->assertSee('Pay exactly Rp')->assertPresent('img[alt="QRIS code"]')->assertSee('Debit')
        ->click('button:has-text("Payment received")')->assertMissing('button:has-text("Payment received")')->assertNoJavaScriptErrors();

    $p = Payment::firstOrFail();
    expect(DB::table('payment_methods')->where('id', $p->payment_method_id)->value('name'))->toBe('QRIS')->and($p->change)->toBe(0)->and($p->received)->toBe($p->total);
});
