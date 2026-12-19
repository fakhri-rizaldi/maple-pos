<?php

use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('refunds a QRIS takeaway from its receipt: must choose Transfer or Cash from the drawer', function () {
    $this->seed(DemoSeeder::class);
    Setting::put('qris_image_path', 'qris/test.png');
    DB::table('payment_methods')->where('name', 'QRIS')->update(['is_active' => true]);
    ShiftService::open($tazrin = actingAsDemo('tazrin'), 500_000, (string) Str::uuid());
    $o = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Joko', 'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'French Fries')->id, 'qty' => 1]]], $tazrin, (string) Str::uuid());
    $p = PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 0, (string) Str::uuid(), $tazrin, method: 'qris');

    visit("/payments/{$p->id}/receipt")->resize(1280, 800)->click('Cancel and refund')
        ->assertSee('Pay back by')->assertDisabled('[role=dialog] button[type=submit]')
        ->click('internal:role=radio[name="Cash from the drawer"i]')
        ->fill('Reason', 'Guest left')->fill('Approver username', 'hendra')->type('input[aria-label="Digit 1 of 6"]', '123456')
        ->click('[role=dialog] button[type=submit]')->assertMissing('[role=dialog]')->assertNoJavaScriptErrors();

    expect(Payment::findOrFail($p->id))->refunded_at->not->toBeNull()->refund_cash->toBeTrue();
});
