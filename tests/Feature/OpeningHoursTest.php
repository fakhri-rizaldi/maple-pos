<?php

use App\Models\Order;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OpeningHours;
use App\Services\OrderService;
use Carbon\Carbon;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->bun = stocked('Bun', 10);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift(User::factory()->create()); // staff orders below need one
    $this->as = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
});

/** Thursday 10 Dec 2026 at the given shop-clock time. */
function at(string $time, int $plusDays = 0): Carbon
{
    return Carbon::parse("2026-12-10 $time", 'Asia/Jakarta')->addDays($plusDays);
}

function guestOrder(): TestResponse
{
    return test()->postJson('/t/'.test()->table->qr_token.'/orders', [
        'idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi',
        'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 1, 'choice_ids' => []]],
    ]);
}

it('lists the chart hours from opening up to closing, keeping hours that sold outside them', function () {
    expect(OpeningHours::hours())->toBe(range(10, 22)); // 10:00 to 23:00
    Setting::put('closes', '22:30');
    expect(OpeningHours::hours())->toBe(range(10, 22)); // a part hour still gets its column
    expect(OpeningHours::hours([8, 23]))->toBe([8, ...range(10, 23)]);
    Setting::put('opens', '22:00');
    Setting::put('closes', '02:00');
    expect(OpeningHours::hours())->toBe([22, 23, 0, 1]); // after midnight, in trading order from the 04:00 day start
    Setting::put('closes', '22:00');
    expect(OpeningHours::hours())->toHaveCount(24); // same open and close time: round the clock
});

it('is open only inside the hours on an open day', function () {
    Setting::put('open_days', [2, 3, 4, 5, 6, 7]); // Monday off
    expect(OpeningHours::isOpen(at('09:59')))->toBeFalse()
        ->and(OpeningHours::isOpen(at('10:00')))->toBeTrue()
        ->and(OpeningHours::isOpen(at('22:59')))->toBeTrue()
        ->and(OpeningHours::isOpen(at('23:00')))->toBeFalse()
        ->and(OpeningHours::isOpen(at('12:00', 4)))->toBeFalse(); // Monday 14 Dec
});

it('runs past midnight on the day it opened', function () {
    Setting::put('opens', '10:00');
    Setting::put('closes', '02:00');
    Setting::put('open_days', [1, 2, 3, 4, 5, 6]); // Sunday off
    expect(OpeningHours::isOpen(at('23:30')))->toBeTrue()
        ->and(OpeningHours::isOpen(at('01:30', 1)))->toBeTrue() // Friday 01:30 belongs to Thursday's evening
        ->and(OpeningHours::isOpen(at('02:00', 1)))->toBeFalse()
        ->and(OpeningHours::isOpen(at('05:00')))->toBeFalse()
        ->and(OpeningHours::isOpen(at('01:30', 3)))->toBeTrue() // Sunday 01:30 is still Saturday's evening
        ->and(OpeningHours::isOpen(at('01:30', 4)))->toBeFalse() // Monday 01:30 follows closed Sunday
        ->and(OpeningHours::isOpen(at('23:30', 3)))->toBeFalse(); // Sunday evening
});

it('says when the doors open next', function () {
    Setting::put('open_days', [1, 2, 3, 4, 6, 7]); // Friday off
    expect(OpeningHours::nextOpening(at('08:00')))->toBe('10:00')
        ->and(OpeningHours::nextOpening(at('23:30')))->toBe('Sat 10:00')
        ->and(OpeningHours::nextOpening(at('23:30', -1)))->toBe('tomorrow 10:00'); // Wednesday night, Thursday is open
    Setting::put('open_days', []);
    expect(OpeningHours::nextOpening(at('08:00')))->toBeNull();
});

it('saves opening hours from Settings and rejects bad values', function () {
    ($this->as)('Owner');
    $this->put('/settings', ['opens' => '09:30', 'closes' => '01:00', 'timezone' => 'Asia/Jakarta', 'open_days' => ['5', '1', '3']])->assertSessionHasNoErrors();
    expect(Setting::get('opens'))->toBe('09:30')->and(Setting::get('closes'))->toBe('01:00')->and(Setting::get('open_days'))->toBe([1, 3, 5]);

    $this->put('/settings', ['open_days' => []])->assertSessionHasErrors('open_days');
    $this->put('/settings', ['open_days' => [8]])->assertSessionHasErrors('open_days.0');
    $this->put('/settings', ['opens' => '25:00'])->assertSessionHasErrors('opens');
    $this->put('/settings', ['timezone' => 'Asia/Tokyo'])->assertSessionHasErrors('timezone');

    $this->get('/settings')->assertInertia(fn (Assert $p) => $p->where('settings.opens', '09:30')->where('settings.open_days', [1, 3, 5]));
    ($this->as)('Kasir');
    $this->put('/settings', ['opens' => '08:00'])->assertForbidden();
});

it('gives the dashboard one chart column per opening hour', function () {
    ($this->as)('Owner');
    $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('hours', range(10, 22))->where('sales_by_hour', []));
});

it('shows guests a closed message and refuses their orders outside opening hours', function () {
    Carbon::setTestNow(at('08:00'));
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn (Assert $p) => $p->component('guest/menu')->where('closed', "We're closed right now, open again at 10:00."));
    guestOrder()->assertUnprocessable()->assertJsonValidationErrors('closed');
    expect(Order::count())->toBe(0);

    Setting::put('open_days', [1, 2, 4, 5, 6, 7]); // Wednesday off, Thursday open
    Carbon::setTestNow(at('12:00'));
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn (Assert $p) => $p->where('closed', null));
    guestOrder()->assertRedirect();
    expect(Order::count())->toBe(1);

    Setting::put('open_days', [1, 2, 3, 5, 6, 7]); // Thursday off
    guestOrder()->assertUnprocessable();
    expect(Order::count())->toBe(1);
});

it('leaves staff ordering on the POS alone while the QR menu is closed', function () {
    Carbon::setTestNow(at('03:00'));
    ($this->as)('Kasir');
    $this->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]])->assertRedirect()->assertSessionHasNoErrors();
    expect(Order::count())->toBe(1);
});

it('links Stock History references to their source, only for people who may open it', function () {
    Carbon::setTestNow(at('12:00'));
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Rafi', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $kasir, (string) Str::uuid());
    $reference = fn ($u, string $type) => collect(test()->actingAs($u)->get('/stock-history?from=2020-01-01&to=2099-01-01&type=all')->viewData('page')['props']['movements']['data'])
        ->firstWhere('type', $type);

    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    expect($reference($owner, 'sale'))->toMatchArray(['reference' => $order->number, 'reference_url' => "/orders?order={$order->id}"]);

    $viewer = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('stock.history')); // may see the ledger, not the orders
    expect($reference($viewer, 'sale'))->toMatchArray(['reference' => $order->number, 'reference_url' => null]);

    DB::table('stock_movements')->where('id', StockMovement::where('type', 'sale')->value('id'))->update(['note' => 'ignored']);
    $this->actingAs($owner)->post('/stock-waste', ['idempotency_key' => (string) Str::uuid(), 'ingredient_id' => $this->bun->id, 'unit_id' => $this->bun->base_unit_id, 'qty' => 1, 'reason' => 'Spoiled'])->assertSessionHasNoErrors();
    expect($reference($owner, 'waste_spoiled'))->toMatchArray(['reference' => 'Spoiled', 'reference_url' => null]);
});

it('opens a given order in Order History from a link, on its own day', function () {
    ($this->as)('Owner');
    Carbon::setTestNow(at('12:00', -20));
    $old = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Dimas', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], auth()->user(), (string) Str::uuid());
    Carbon::setTestNow(at('12:00'));

    $this->get("/orders?order={$old->id}")->assertInertia(fn (Assert $p) => $p
        ->where('open_order', $old->id)->where('filters.date', $old->bill->business_date->toDateString())->where('filters.q', $old->number)
        ->where('orders.data.0.id', $old->id));
    $this->get('/orders?order=999999')->assertOk()->assertInertia(fn (Assert $p) => $p->where('open_order', null)->where('filters.date', 'today'));
    $this->get('/orders?date=2026-13-45')->assertSessionHasErrors('date');
});
