<?php

use App\Models\Payment;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(['name' => 'Nadia']), fn ($u) => $u->assignRole('Kasir'));
    ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->extra = $this->burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
});

it('renders the receipt with outlet info, lines, discounts, tax, rounding, total, cash and change', function () {
    Setting::put('outlet_address', 'Jl. Taman Kemang No. 12');
    Setting::put('outlet_phone', '021 7180 2233');
    Setting::put('outlet_instagram', '@themaple.bgc');
    Setting::put('outlet_whatsapp', '6281271802233');
    Setting::put('paper_width', 58);
    Carbon::setTestNow('2026-12-10 06:05:00 UTC'); // 13:05 in Jakarta
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Tazrin', 'lines' => [
        ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id]],
        ['menu_item_id' => $this->orange->id, 'qty' => 2, 'choice_ids' => []],
    ]], $this->kasir, (string) Str::uuid());
    // 40.000 − 10% = 36.000; + 50.000 = 86.000; − 6.000 = 80.000; tax 8.000 → 88.000.
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [$order->lines[0]->id => ['type' => 'percent', 'value' => 10]],
        ['type' => 'amount', 'value' => 6000], 100000, (string) Str::uuid(), $this->kasir);

    $this->actingAs($this->kasir)->get("/payments/{$p->id}/receipt")->assertOk()->assertInertia(fn ($page) => $page
        ->component('receipts/show')
        ->where('paper_width', 58)
        ->where('outlet.name', 'The Maple Board Game Cafe')
        ->where('outlet.address', 'Jl. Taman Kemang No. 12')
        ->where('outlet.phone', '021 7180 2233')
        ->where('outlet.instagram', '@themaple.bgc')
        ->where('outlet.whatsapp', '0812 7180 2233')
        ->where('footer', 'Thank you for playing with us! · See you next game.')
        ->where('receipt.orders', [$order->number])
        ->where('receipt.date', '10 Dec 2026 · 13:05')
        ->where('receipt.cashier', 'Nadia')
        ->where('receipt.table', 'T4')
        ->where('receipt.guest_name', 'Tazrin')
        ->where('receipt.pickup_number', null)
        ->where('receipt.lines.0', ['bundle_group' => null, 'bundle_name' => null, 'bundle_units' => null, 'takeaway' => false, 'name' => 'Cheese Burger', 'qty' => 1, 'unit_price' => 40000, 'options' => ['Extra cheese'], 'note' => null, 'discount' => 4000, 'total' => 36000])
        ->where('receipt.lines.1', ['bundle_group' => null, 'bundle_name' => null, 'bundle_units' => null, 'takeaway' => false, 'name' => 'Iced Orange', 'qty' => 2, 'unit_price' => 25000, 'options' => [], 'note' => null, 'discount' => 0, 'total' => 50000])
        ->where('receipt.subtotal', 86000)
        ->where('receipt.bill_discount', 6000)
        ->where('receipt.service', 0)
        ->where('receipt.tax', 8000)
        ->where('receipt.rounding', 0)
        ->where('receipt.total', 88000)
        ->where('receipt.received', 100000)
        ->where('receipt.change', 12000)
        ->where('receipt.refunded', false)
        ->where('can_cancel', false));
});

it('shows a takeaway pickup number, offers the cancel while pending and marks a refund', function () {
    $approver = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo('pos.approve_refund')));
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 27500, (string) Str::uuid(), $this->kasir);
    $get = fn () => $this->actingAs($this->kasir)->get("/payments/{$p->id}/receipt");

    $get()->assertInertia(fn ($page) => $page->where('receipt.table', null)->where('receipt.pickup_number', 'T-001')->where('can_cancel', true));

    PaymentService::cancelTakeaway($p, 'Wrong order', $this->kasir, $approver, true);
    $get()->assertInertia(fn ($page) => $page->where('receipt.refunded', true)->where('can_cancel', false));
});

it('needs pos.order to see a receipt', function () {
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 27500, (string) Str::uuid(), $this->kasir);

    $this->actingAs(User::factory()->create())->get("/payments/{$p->id}/receipt")->assertForbidden();
    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertOk()->assertJsonPath('receipt.pickup_number', 'T-001'); // what direct printing reads
});

it('opens the receipt for printing after a dine-in payment', function () {
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => Table::create(['name' => 'T9', 'area' => 'Main hall', 'seats' => 4])->id, 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());

    $this->actingAs($this->kasir)->post("/bills/{$order->bill_id}/payments", ['idempotency_key' => (string) Str::uuid(), 'line_ids' => $order->lines->modelKeys(), 'line_discounts' => [], 'bill_discount' => null, 'received' => 30000])
        ->assertRedirect('/payments/'.Payment::sole()->id.'/receipt?print=auto');
});

it('puts each line\'s note on the receipt', function () {
    $this->burger->update(['allow_notes' => true]);
    $fries = tap(dish('French Fries', []))->update(['price' => 22000]);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Tazrin', 'lines' => [
        ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => [$this->extra->id], 'note' => 'no onion'],
        ['menu_item_id' => $fries->id, 'qty' => 1, 'choice_ids' => []],
    ]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);

    $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->assertOk()
        ->assertJsonPath('receipt.lines.0.name', 'Cheese Burger')->assertJsonPath('receipt.lines.0.note', 'no onion')
        ->assertJsonPath('receipt.lines.1.name', 'French Fries')->assertJsonPath('receipt.lines.1.note', null);
});

it('shows every payment receipt of a bill on one page', function () {
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Tazrin', 'lines' => [
        ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []],
        ['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []],
    ]], $this->kasir, (string) Str::uuid());
    [$burger, $orange] = $order->lines->all();
    $first = PaymentService::pay($order->bill, [$burger->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2, 'units' => [$burger->id => 1]]);
    $second = PaymentService::pay($order->bill->refresh(), [$orange->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => 2, 'parts' => 2, 'units' => [$orange->id => 1]]);
    $url = "/bills/{$order->bill_id}/receipts";

    $this->actingAs($this->kasir)->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('receipts/bill')
        ->has('receipts', 2)
        ->where('receipts.0.receipt.id', $first->id)
        ->where('receipts.0.receipt.guest_name', 'Tazrin · Guest 1/2')
        ->where('receipts.1.receipt.id', $second->id)
        ->where('receipts.1.receipt.lines.0.name', 'Iced Orange'));

    $second->forceFill(['refunded_at' => now()])->save();
    $this->get($url)->assertInertia(fn ($page) => $page->has('receipts', 1)->where('receipts.0.receipt.id', $first->id));

    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')))->get($url)->assertForbidden();
});

it('splits the PPN of a payment priced with tax included into the part inside the prices and the part added on the service, so the rows add up to the total', function () {
    Setting::put('tax_rate', 11);
    Setting::put('service_rate', 5);
    Setting::put('rounding', 1);
    Setting::put('tax_included', true);
    $this->orange->update(['price' => 25000]);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Tazrin', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 4, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->kasir);

    $r = $this->actingAs($this->kasir)->getJson("/payments/{$p->id}/receipt")->json('receipt');
    // 100.000 holds 9.909 PPN; service 5% of 90.091 = 4.504, its PPN 495: 104.999.
    expect($r)->toMatchArray(['subtotal' => 100000, 'service' => 4504, 'tax' => 10404, 'service_tax' => 495, 'rounding' => 0, 'total' => 104999, 'tax_included' => true, 'tax_rate' => 11])
        ->and($r['subtotal'] - $r['bill_discount'] + $r['service'] + $r['service_tax'] + $r['rounding'])->toBe($r['total'])
        ->and($r['tax'] - $r['service_tax'])->toBe(9909);
});

it('gives a payment from before the tax modes no tax rate on its receipt, whatever the setting is now', function () {
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Tazrin', 'lines' => [['menu_item_id' => $this->orange->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->kasir);
    $p->forceFill(['tax_rate' => null])->save(); // as migrated
    Setting::put('tax_rate', 12);

    $this->actingAs($this->kasir)->get("/payments/{$p->id}/receipt")->assertInertia(fn ($page) => $page
        ->where('receipt.tax_rate', null)->where('receipt.tax_included', false)->where('receipt.service_tax', 0)->where('receipt.tax', 2500));
});
