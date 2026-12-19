<?php

use App\Models\ParameterValue;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    ParameterValue::seedFromData();
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->other = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->table = Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 4]);
    $this->burger = dish('Burger', [stocked('Bun', 50)->id => 1]);
    openShift($this->kasir);
    $this->rows = fn (string $event) => DB::table('notifications')->where('event', $event)->get();
    $this->place = fn (string $type, ?User $by) => OrderService::place(['type' => $type, 'table_id' => $type === 'dine_in' ? $this->table->id : null, 'guest_name' => 'Rina',
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => []]]], $by, (string) Str::uuid());
    $this->data = fn ($r) => json_decode($r->data, true);
});

it('tells the other Kasir and the Owner about a first order, then about items added, never the actor', function () {
    $this->actingAs($this->kasir);
    ($this->place)('dine_in', $this->kasir);
    $opened = ($this->rows)('bill_opened');
    expect($opened->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $this->other->id])->sort()->values()->all())
        ->and(($this->data)($opened->first()))->toMatchArray(['title' => 'Open bill · T1 · Rina', 'detail' => '2 items']);

    ($this->place)('dine_in', $this->kasir);
    expect(($this->rows)('bill_opened'))->toHaveCount($opened->count())
        ->and(($this->data)(($this->rows)('bill_items_added')->first()))->toMatchArray(['title' => 'Items added · T1 · Rina', 'detail' => '+2 items (order 2)']);
});

it('keeps a QR order to its own popup until accepted, then announces the bill', function () {
    $this->actingAs($this->kasir);
    $qr = ($this->place)('dine_in', null);
    expect(($this->rows)('qr_order_waiting'))->not->toBeEmpty()->and(($this->rows)('bill_opened'))->toHaveCount(0);

    OrderService::accept($qr, $this->kasir);
    expect(($this->rows)('bill_opened'))->not->toBeEmpty();

    ($this->place)('dine_in', null);
    OrderService::accept(App\Models\Order::latest('id')->first(), $this->kasir);
    expect(($this->data)(($this->rows)('bill_items_added')->first())['detail'])->toBe('+2 items (order 2)');
});

it('announces a takeaway Hold as an open bill and not as a QR order, but not a takeaway paid at once', function () {
    $this->actingAs($this->kasir);
    $this->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => []]]])->assertRedirect();
    expect(($this->rows)('bill_opened'))->toHaveCount(0); // Pay now: the bill closes at once

    $this->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'guest_name' => 'Rina', 'hold' => true, 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => []]]])->assertRedirect();
    expect(($this->rows)('bill_opened'))->not->toBeEmpty()->and(($this->rows)('qr_order_waiting'))->toHaveCount(0)
        ->and(($this->data)(($this->rows)('bill_opened')->first())['title'])->toBe('Open bill · Takeaway · Rina');
});

it('numbers QR orders by the order they are accepted in, not by id', function () {
    $this->actingAs($this->kasir);
    $a = ($this->place)('dine_in', null);
    $b = ($this->place)('dine_in', null);
    OrderService::accept($b, $this->kasir);
    expect(($this->rows)('bill_opened'))->not->toBeEmpty();

    OrderService::accept($a, $this->kasir);
    expect(($this->rows)('bill_opened')->pluck('data')->unique())->toHaveCount(1)
        ->and(($this->data)(($this->rows)('bill_items_added')->first())['detail'])->toBe('+2 items (order 2)');
});
