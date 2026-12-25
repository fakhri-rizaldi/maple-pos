<?php

use App\Events\OrderUpdated;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Broadcasting\Channel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $role = fn (string $r) => tap(User::factory()->create(['pin' => '123456']), fn ($u) => $u->assignRole($r));
    $this->kasir = $role('Kasir');
    $this->dapur = $role('Dapur');
    $this->burger = dish('Cheese Burger', [stocked('Bun', 20)->id => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
    alwaysOpen(); // the queue TV only lists orders in opening hours; its own tests set the hours
});

function kitchenOrder(string $type = 'dine_in', string $status = 'pending'): Order
{
    $data = ['type' => $type, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => [], 'note' => 'no onion']]];
    $order = OrderService::place($type === 'dine_in' ? $data + ['table_id' => test()->table->id] : $data, test()->kasir, (string) Str::uuid());

    $order->forceFill(['status' => $status, 'accepted_at' => now()])->save();

    return $order;
}

it('lists pending, cooking and ready orders with lines, options and notes for Dapur', function () {
    $pending = kitchenOrder();
    $cooking = kitchenOrder('dine_in', 'cooking');
    $ready = kitchenOrder('dine_in', 'ready');
    kitchenOrder('dine_in', 'served');
    $pending->lines()->first()->forceFill(['note' => 'no onion', 'options' => [['group' => 'Size', 'choice' => 'Large', 'delta' => 0]]])->save();

    $this->actingAs($this->dapur)->get('/kitchen')->assertOk()->assertInertia(fn ($p) => $p
        ->component('kitchen/index')
        ->has('orders', 3)
        ->where('orders.0.id', $pending->id)
        ->where('orders.0.table', 'T4')
        ->where('orders.0.lines.0.note', 'no onion')
        ->where('orders.0.lines.0.options', ['Large'])
        ->where('orders.1.id', $cooking->id)
        ->where('orders.2.id', $ready->id)
        ->where('late_minutes', 12)
        ->where('brand.short_name', 'The Maple')
        ->has('now'));

    $this->actingAs($this->kasir)->get('/kitchen')->assertForbidden();
});

it('marks tickets late after kitchen_late_minutes', function () {
    $o = kitchenOrder();
    $o->forceFill(['accepted_at' => now()->subMinutes(13)])->save();
    $fresh = kitchenOrder();

    $this->actingAs($this->dapur)->get('/kitchen')->assertInertia(fn ($p) => $p->where('orders.0.late', true)->where('orders.1.late', false));

    Setting::put('kitchen_late_minutes', 20);
    $this->actingAs($this->dapur)->get('/kitchen')->assertInertia(fn ($p) => $p->where('orders.0.late', false));
});

it('shows the queue only with the right token and only pickup numbers', function () {
    $token = Setting::get('queue_display_token');
    $a = kitchenOrder('takeaway', 'cooking');
    $b = kitchenOrder('takeaway', 'ready');
    $unpaid = kitchenOrder('takeaway', 'pending'); // no pickup number yet (assigned at payment)
    $dine = kitchenOrder('dine_in', 'cooking');
    $old = kitchenOrder('takeaway', 'cooking');
    Bill::whereKey($a->bill_id)->update(['pickup_number' => 'T-001']);
    Bill::whereKey($b->bill_id)->update(['pickup_number' => 'T-002']);
    Bill::whereKey($old->bill_id)->update(['pickup_number' => 'T-000', 'business_date' => BusinessDay::date()->subDay()]);

    $this->get('/queue')->assertNotFound();
    $this->get('/queue?token=wrong')->assertNotFound();
    $this->get("/queue?token=$token")->assertOk()->assertInertia(fn ($p) => $p
        ->component('queue/index')
        ->where('preparing', [['label' => 'T-001', 'kind' => 'takeaway']])
        ->where('ready', [['label' => 'T-002', 'kind' => 'takeaway']])
        ->missing('orders'));
    expect($this->get("/queue?token=$token")->getContent())->not->toContain('Budi')->not->toContain('Cheese Burger');
});

it('lists ready pickup numbers newest first and flags the one that turned ready in the last minute', function () {
    $token = Setting::get('queue_display_token');
    $tk = fn (array $l) => array_map(fn ($x) => ['label' => $x, 'kind' => 'takeaway'], $l);
    foreach (['T-001' => 5, 'T-002' => 3, 'T-003' => 0.5] as $pickup => $minutesAgo) {
        $o = kitchenOrder('takeaway', 'ready');
        $o->forceFill(['ready_at' => now()->subSeconds((int) ($minutesAgo * 60))])->save();
        Bill::whereKey($o->bill_id)->update(['pickup_number' => $pickup]);
    }

    $this->get("/queue?token=$token")->assertInertia(fn ($p) => $p->where('ready', $tk(['T-003', 'T-002', 'T-001']))->where('just_ready', ['label' => 'T-003', 'kind' => 'takeaway'])->has('now'));

    $this->travel(2)->minutes();
    $this->get("/queue?token=$token")->assertInertia(fn ($p) => $p->where('ready', $tk(['T-003', 'T-002', 'T-001']))->where('just_ready', null));
});

it('keeps the takeaway queue broadcast back until the order has a pickup number', function () {
    $o = kitchenOrder('takeaway');
    $queue = fn () => collect((new OrderUpdated($o->fresh(), forQueue: true))->broadcastOn())->filter(fn ($c) => $c instanceof Channel && $c->name === 'queue');

    expect($queue())->toBeEmpty();
    Bill::whereKey($o->bill_id)->update(['pickup_number' => 'T-001']);
    expect($queue())->toHaveCount(1);
});

it('lets staff with settings.outlet reach the TV link with the token in the sidebar', function () {
    $owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $nav = $this->actingAs($owner)->get('/dashboard')->viewData('page')['props']['nav'];
    expect(collect($nav)->pluck('children')->flatten(1)->firstWhere('title', 'Order TV Display')['href'])->toBe('/queue?token='.Setting::get('queue_display_token'));
});

it('shows dine-in orders by table name on the TV only when the scope is "all"', function () {
    $token = Setting::get('queue_display_token');
    $take = kitchenOrder('takeaway', 'cooking');
    Bill::whereKey($take->bill_id)->update(['pickup_number' => 'T-001']);
    $dine = kitchenOrder('dine_in', 'cooking');
    $tv = fn () => $this->get("/queue?token=$token");

    $tk = ['label' => 'T-001', 'kind' => 'takeaway'];
    $t4 = ['label' => 'T4', 'kind' => 'table'];
    $tv()->assertInertia(fn ($p) => $p->where('preparing', [$tk])->where('ready', []));

    Setting::put('queue_display_scope', 'all');
    $tv()->assertInertia(fn ($p) => $p->where('preparing', [$tk, $t4])->where('ready', []));

    $dine->forceFill(['status' => 'ready', 'ready_at' => now()])->save();
    $tv()->assertInertia(fn ($p) => $p->where('preparing', [$tk])->where('ready', [$t4])->where('just_ready', $t4));
    expect($tv()->getContent())->not->toContain('Budi')->not->toContain('Cheese Burger');
});

it('sends the public queue broadcast for dine-in only when the TV shows all orders', function () {
    $dine = kitchenOrder('dine_in', 'cooking');
    Event::fake([OrderUpdated::class]);

    OrderUpdated::send($dine);
    Event::assertDispatchedTimes(OrderUpdated::class, 1);

    Setting::put('queue_display_scope', 'all');
    OrderUpdated::send($dine);
    Event::assertDispatched(OrderUpdated::class, fn ($e) => $e->forQueue && collect($e->broadcastOn())->contains(fn ($c) => $c->name === 'queue') && array_keys($e->broadcastWith()) === ['pickup_number', 'status']);
});

/** Freezes the shop clock. */
function shopClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, 'Asia/Jakarta'));
}

function tvHours(string $opens, string $closes, array $days = [1, 2, 3, 4, 5, 6, 7]): string
{
    Setting::put('opens', $opens);
    Setting::put('closes', $closes);
    Setting::put('open_days', $days);
    $token = Setting::get('queue_display_token');
    test()->get('/queue?token=wrong')->assertNotFound();

    return "/queue?token=$token";
}

it('shows orders during opening hours only, but keeps ready ones until picked up', function () {
    $tv = tvHours('10:00', '22:00');
    shopClock('2026-12-10 12:00');
    Bill::whereKey(kitchenOrder('takeaway', 'pending')->bill_id)->update(['pickup_number' => 'T-001']);
    $done = kitchenOrder('takeaway', 'ready');
    Bill::whereKey($done->bill_id)->update(['pickup_number' => 'T-002']);

    $this->get($tv)->assertInertia(fn ($p) => $p->has('preparing', 1)->has('ready', 1)
        ->where('open', ['now' => true, 'today' => '10:00 – 22:00', 'next' => 'tomorrow 10:00']));

    shopClock('2026-12-10 23:00');
    $done->forceFill(['ready_at' => now()->subSeconds(30)])->save(); // would be "just ready" if the TV were open
    $this->get($tv)->assertInertia(fn ($p) => $p->where('open.now', false)->where('open.next', 'tomorrow 10:00')
        ->where('preparing', [])->where('just_ready', null)->has('ready', 1));
});

it('is open after midnight for an outlet that closes late', function () {
    $tv = tvHours('16:00', '02:00', [4]); // Thursdays only
    shopClock('2026-12-11 01:00'); // Friday on the calendar, still Thursday's evening

    $this->get($tv)->assertInertia(fn ($p) => $p->where('open.now', true)->where('open.today', '16:00 – 02:00'));
});

it('keeps today\'s hours on the TV past the business-day start while still open', function () {
    $tv = tvHours('16:00', '05:00', [4]); // Thursdays only
    shopClock('2026-12-11 04:30'); // Friday, after the 04:00 business-day start

    $this->get($tv)->assertInertia(fn ($p) => $p->where('open.now', true)->where('open.today', '16:00 – 05:00'));
});

it('says when a closed day opens again', function () {
    $tv = tvHours('10:00', '22:00', [1, 2, 3, 4, 5, 6]); // Sunday off
    shopClock('2026-12-12 23:00'); // Saturday, after closing
    $this->get($tv)->assertInertia(fn ($p) => $p->where('open.now', false)->where('open.next', 'Mon 10:00'));

    shopClock('2026-12-13 12:00');
    $this->get($tv)->assertInertia(fn ($p) => $p->where('open.now', false)->where('open.today', null)->where('open.next', 'tomorrow 10:00'));
});
