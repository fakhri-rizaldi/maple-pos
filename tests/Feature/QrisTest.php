<?php

use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('public');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->shift = ShiftService::open($this->owner, 0, (string) Str::uuid());
    $this->item = tap(dish('Iced Orange', []))->update(['price' => 25000]);
});

function qrisOrder(): Order
{
    return OrderService::place(['type' => 'takeaway', 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => test()->item->id, 'qty' => 2, 'choice_ids' => []]]], test()->owner, (string) Str::uuid());
}

function qrisPay(Order $o, array $over = [])
{
    return test()->actingAs(test()->owner)->postJson("/bills/{$o->bill_id}/payments", ['idempotency_key' => (string) Str::uuid(), 'line_ids' => $o->lines->modelKeys(), 'line_discounts' => [], 'bill_discount' => null, 'method' => 'qris', ...$over]);
}

it('saving the image turns QRIS on and removing it turns it off', function () {
    $this->actingAs($this->owner)->put('/settings', ['qris_image' => UploadedFile::fake()->image('q.png')])->assertRedirect()->assertSessionHasNoErrors();
    $path = Setting::get('qris_image_path');
    Storage::disk('public')->assertExists($path);
    expect(DB::table('payment_methods')->where('name', 'QRIS')->value('is_active'))->toBeTrue();
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('qris_url', Storage::disk('public')->url($path)));

    $this->put('/settings', ['remove_qris' => 1])->assertRedirect();
    Storage::disk('public')->assertMissing($path);
    expect(DB::table('payment_methods')->where('name', 'QRIS')->value('is_active'))->toBeFalse();
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('qris_url', null));
});

it('refuses a QRIS payment while no image is set', function () {
    qrisPay(qrisOrder())->assertUnprocessable()->assertJsonValidationErrors(['payment_method' => 'QRIS is not set up.']);
    expect(Payment::count())->toBe(0);
});

it('records a QRIS payment at the exact total with no change, outside the drawer, and in the method report', function () {
    $this->actingAs($this->owner)->put('/settings', ['qris_image' => UploadedFile::fake()->image('q.png')]);
    qrisPay($o = qrisOrder(), ['received' => 1])->assertRedirect(); // a client "received" is ignored

    $p = Payment::firstOrFail();
    expect(DB::table('payment_methods')->where('id', $p->payment_method_id)->value('name'))->toBe('QRIS')
        ->and($p->received)->toBe($p->total)->and($p->change)->toBe(0)->and($p->total)->toBeGreaterThan(0)
        ->and(ShiftService::expectedCash($this->shift))->toBe(0);
    $this->get('/reports/sales?range=today')->assertInertia(fn ($a) => $a->where('methods.0.name', 'QRIS')->where('methods.0.total', $p->total));
    $this->get('/dashboard')->assertInertia(fn ($a) => $a->where('shift.qris_sales', $p->total)->where('shift.cash_sales', 0));
});

it('shows QRIS on the receipt, and nets a QRIS refund out of the QRIS total, not the drawer', function () {
    $this->actingAs($this->owner)->put('/settings', ['qris_image' => UploadedFile::fake()->image('q.png')]);
    qrisPay($o = qrisOrder())->assertRedirect();
    $p = Payment::firstOrFail();

    $this->getJson("/payments/{$p->id}/receipt")->assertOk()->assertJsonPath('receipt.method', 'QRIS');
    expect(ShiftService::qrisSales($this->shift))->toBe($p->total);

    \App\Services\PaymentService::cancelTakeaway($p, 'Changed mind', $this->owner, $this->owner, cash: false);
    expect(ShiftService::qrisSales($this->shift))->toBe(0)->and(ShiftService::expectedCash($this->shift))->toBe(0);
});
