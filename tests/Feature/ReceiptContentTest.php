<?php

use App\Models\Bill;
use App\Models\BillFeedback;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    Setting::put('wifi_name', 'Maple Guest');
    Setting::put('wifi_password', 'hunter2-wifi');
});

function paidBill(string $type = 'takeaway')
{
    $order = OrderService::place(['type' => $type, 'table_id' => $type === 'dine_in' ? Table::create(['name' => 'T9', 'area' => 'Main', 'seats' => 2])->id : null, 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []]]], test()->kasir, (string) Str::uuid());

    return PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), test()->kasir);
}

it('prints everything but Wi-Fi and the feedback QR by default, and sends neither', function () {
    $p = paidBill();
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertOk()
        ->assertJsonPath('options', ['logo' => true, 'address' => true, 'contact' => true, 'cashier' => true, 'table' => true, 'tax' => true, 'wifi' => null, 'feedback_url' => null]);
    expect(BillFeedback::count())->toBe(0);
});

it('lets settings.printer holders change the checks and nobody else', function () {
    $this->actingAs($this->kasir)->put('/settings', ['receipt_tax' => '0', 'receipt_qr' => '1', 'receipt_logo' => false])->assertRedirect();
    expect(Setting::get('receipt_tax'))->toBeFalse()->and(Setting::get('receipt_qr'))->toBeTrue()->and(Setting::get('receipt_logo'))->toBeFalse()->and(Setting::get('receipt_cashier'))->toBeTrue();
    $this->put('/settings', ['receipt_tax' => 'maybe'])->assertSessionHasErrors('receipt_tax');

    $this->actingAs($this->dapur)->put('/settings', ['receipt_wifi' => '1'])->assertForbidden();
    expect(Setting::get('receipt_wifi'))->toBeFalse();
});

it('shows the receipt without the sections that are off', function () {
    Setting::put('receipt_tax', false);
    Setting::put('receipt_cashier', false);
    $p = paidBill();
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertJsonPath('options.tax', false)->assertJsonPath('options.cashier', false)->assertJsonPath('receipt.total', $p->total);
});

it('keeps the Wi-Fi password to receipts and the printer preview while the check is on', function () {
    $p = paidBill();
    $leaks = function () use ($p) {
        $this->actingAs($this->kasir);
        foreach (['/pos', '/settings', '/dashboard', "/payments/{$p->id}/receipt"] as $url) {
            $body = $this->get($url)->getContent().$this->getJson($url)->getContent();
            if (str_contains($body, 'hunter2-wifi')) {
                yield $url;
            }
        }
    };
    expect(iterator_to_array($leaks(), false))->toBe([]);

    Setting::put('receipt_wifi', true);
    expect(iterator_to_array($leaks(), false))->toBe(['/settings', "/payments/{$p->id}/receipt"]); // and still not the POS or dashboard
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertJsonPath('options.wifi', ['name' => 'Maple Guest', 'password' => 'hunter2-wifi']);

    // A user who cannot print (no settings.printer) never gets it on the Settings page.
    $this->actingAs($this->dapur)->get('/settings')->assertInertia(fn ($page) => $page->where('wifi', null));
    expect($this->get('/settings')->getContent())->not->toContain('hunter2-wifi');

    Setting::put('wifi_name', ''); // no network: nothing to print
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertJsonPath('options.wifi', null);
});

it('gives every receipt of a bill the same feedback link, and none once it is refunded', function () {
    Setting::put('receipt_qr', true);
    $p = paidBill();
    $url = BillFeedback::forBill($p->bill)->url();
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertJsonPath('options.feedback_url', $url);
    expect(strlen(basename($url)))->toBeGreaterThanOrEqual(32);

    // A split bill: two receipts, one link.
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', 'T9')?->id ?? Table::create(['name' => 'T9', 'area' => 'Main', 'seats' => 2])->id, 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $lines = $order->lines->first();
    $paid = [];
    foreach ([1, 2] as $guest) {
        $paid[] = PaymentService::pay($order->bill, [$lines->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => $guest, 'parts' => 2, 'units' => [$lines->id => 1]]);
    }
    $links = collect($paid)->map(fn ($x) => $this->actingAs($this->kasir)->getJson("/payments/{$x->id}/receipt")->json('options.feedback_url'));
    expect($links->unique()->all())->toBe([BillFeedback::forBill($order->bill)->url()]);

    $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo('pos.approve_refund')));
    $this->actingAs($this->kasir)->postJson("/payments/{$p->id}/refund", ['reason' => 'No', 'approver_username' => $manager->username, 'approver_pin' => '123456'])->assertRedirect();
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertJsonPath('options.feedback_url', null);
});

it('serves the kitchen ticket without prices to cashiers only', function () {
    $p = paidBill();
    $order = $p->bill->orders()->first();
    $res = $this->actingAs($this->kasir)->getJson("/orders/{$order->id}/ticket")->assertOk()
        ->assertJsonPath('number', $order->number)->assertJsonPath('type', 'takeaway')->assertJsonPath('pickup_number', $p->bill->pickup_number)
        ->assertJsonPath('lines.0.name', 'Cheese Burger')->assertJsonPath('lines.0.qty', 2)->assertJsonPath('paper_width', 80);
    expect($res->getContent())->not->toContain('price')->not->toContain('total');

    $this->actingAs($this->dapur)->getJson("/orders/{$order->id}/ticket")->assertForbidden();
    auth()->logout();
    $this->getJson("/orders/{$order->id}/ticket")->assertUnauthorized();
});
