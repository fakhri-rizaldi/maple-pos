<?php

use App\Events\OrderUpdated;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\Availability;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($this->kasir);
    $this->bun = stocked('Bun', 10);
    $this->cheddar = stocked('Cheddar', 10);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1, $this->cheddar->id => 1]);
    $this->extraCheese = $this->burger->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $this->extraCheese->recipeLines()->create(['ingredient_id' => $this->cheddar->id, 'base_qty' => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
});

function burgerLine(int $qty = 1, array $choiceIds = []): array
{
    return ['menu_item_id' => test()->burger->id, 'qty' => $qty, 'choice_ids' => $choiceIds];
}

function dineIn(array $lines): array
{
    return ['type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Budi', 'lines' => $lines];
}

function placeOrder(array $data, ?User $by = null): Order
{
    return OrderService::place($data, $by, (string) Str::uuid());
}

function stockOf($ingredient): float
{
    return $ingredient->fresh()->stock_qty;
}

it('places a cashier dine-in order on the table open bill and deducts stock', function () {
    $order = placeOrder(dineIn([burgerLine(2)]), $this->kasir);

    expect($order)->status->toBe('pending')->source->toBe('cashier')->number->toStartWith('#MK')
        ->created_by->toBe($this->kasir->id)->accepted_by->toBe($this->kasir->id);
    expect($order->bill)->table_id->toBe($this->table->id)->status->toBe('open')->type->toBe('dine_in')->guest_name->toBe('Budi');
    expect(stockOf($this->bun))->toBe(8.0)->and(stockOf($this->cheddar))->toBe(8.0);
    expect(StockMovement::where('type', 'sale')->pluck('qty_change')->all())->toBe([-2.0, -2.0]);
});

it('opens one bill per table and flags it as new table', function () {
    $a = placeOrder(dineIn([burgerLine()]), $this->kasir);
    $b = placeOrder(dineIn([burgerLine()]));

    expect($b->bill_id)->toBe($a->bill_id)->and(Bill::count())->toBe(1);
    expect($a->bill->is_new_table)->toBeTrue()->and($this->table->hasOpenBill())->toBeTrue();

    // Takeaway gets its own bill and waits for payment: no stock yet.
    $t = placeOrder(['type' => 'takeaway', 'guest_name' => 'Sari', 'lines' => [burgerLine()]], $this->kasir);
    expect($t)->status->toBe('waiting')->and($t->bill)->table_id->toBeNull()->is_new_table->toBeFalse()->pickup_number->toBeNull();
    expect(Bill::count())->toBe(2)->and(stockOf($this->bun))->toBe(9.0);
});

it('refuses a dine-in order for an inactive table', function () {
    $this->table->update(['is_active' => false]);

    expect(fn () => placeOrder(dineIn([burgerLine()]), $this->kasir))->toThrow(ValidationException::class);
    expect(Bill::count())->toBe(0);
});

it('keeps a QR order waiting until accepted, then deducts stock once', function () {
    $order = placeOrder(dineIn([burgerLine()]));
    expect($order)->status->toBe('waiting')->source->toBe('qr')->created_by->toBeNull();
    expect(StockMovement::count())->toBe(0);

    OrderService::accept($order, $this->kasir);
    OrderService::accept($order->fresh(), $this->kasir);

    expect($order->fresh())->status->toBe('pending')->accepted_by->toBe($this->kasir->id)->accepted_at->not->toBeNull();
    expect(StockMovement::where('type', 'sale')->get()->countBy('ingredient_id')->all())->toBe([$this->bun->id => 1, $this->cheddar->id => 1]);
    expect(stockOf($this->bun))->toBe(9.0);
});

it('deducts option adjustments', function () {
    placeOrder(dineIn([burgerLine(1, [$this->extraCheese->id])]), $this->kasir);

    expect(stockOf($this->cheddar))->toBe(8.0)->and(stockOf($this->bun))->toBe(9.0);
});

it('deducts from the line snapshot even if the choice is deleted before accept', function () {
    $order = placeOrder(dineIn([burgerLine(1, [$this->extraCheese->id])]));
    $this->extraCheese->delete();

    OrderService::accept($order, $this->kasir);

    expect(stockOf($this->cheddar))->toBe(9.0);
});

it('takes prices from the database, not the request', function () {
    $order = placeOrder(dineIn([burgerLine(1, [$this->extraCheese->id]) + ['price' => 1, 'unit_price' => 1]]), $this->kasir);
    $line = $order->lines->first();

    expect($line)->unit_price->toBe(40000)->name->toBe('Cheese Burger')->choice_ids->toBe([$this->extraCheese->id])
        ->options->toEqual([['group' => 'Extras', 'choice' => 'Extra cheese', 'delta' => 5000]]);
});

it('requires required option groups', function () {
    $orange = dish('Iced Orange', [stocked('Orange', 5)->id => 1]);
    $temp = $orange->optionGroups()->create(['name' => 'Temperature', 'min_select' => 1, 'max_select' => 1, 'sort' => 0]);
    $ice = $temp->choices()->create(['name' => 'Ice', 'price_delta' => 0, 'sort' => 0, 'is_active' => true]);
    $hot = $temp->choices()->create(['name' => 'Hot', 'price_delta' => 0, 'sort' => 1, 'is_active' => true]);
    $line = fn (array $choices) => dineIn([['menu_item_id' => $orange->id, 'qty' => 1, 'choice_ids' => $choices]]);

    expect(fn () => placeOrder($line([])))->toThrow(ValidationException::class, 'Choose Temperature for Iced Orange');
    expect(fn () => placeOrder($line([$ice->id, $hot->id])))->toThrow(ValidationException::class);
    expect(fn () => placeOrder($line([$ice->id, $this->extraCheese->id])))->toThrow(ValidationException::class, 'not an option of Iced Orange');
    $hot->update(['is_active' => false]);
    expect(fn () => placeOrder($line([$hot->id])))->toThrow(ValidationException::class);
    expect(fn () => placeOrder(dineIn([burgerLine(0)])))->toThrow(ValidationException::class);
    expect(Order::count())->toBe(0)->and(Bill::count())->toBe(0);

    expect(placeOrder($line([$ice->id]))->lines->first()->choice_ids)->toBe([$ice->id]);
});

it('returns the same order for the same idempotency key', function () {
    $key = (string) Str::uuid();
    $a = OrderService::place(dineIn([burgerLine()]), $this->kasir, $key);
    $b = OrderService::place(dineIn([burgerLine(3)]), $this->kasir, $key);

    expect($b->id)->toBe($a->id)->and(Order::count())->toBe(1)->and(stockOf($this->bun))->toBe(9.0);
});

it('checks stock for the whole order, not line by line', function () {
    $this->bun->forceFill(['stock_qty' => 1])->save();

    expect(fn () => placeOrder(dineIn([burgerLine(), burgerLine()]), $this->kasir))->toThrow(ValidationException::class, 'Not enough stock for this order');
    expect(Order::count())->toBe(0)->and(stockOf($this->bun))->toBe(1.0);
});

it('allows only forward status changes', function () {
    $order = placeOrder(dineIn([burgerLine()]), $this->kasir);

    expect(fn () => OrderService::advance($order, 'ready', $this->kasir))->toThrow(ValidationException::class);
    OrderService::advance($order, 'cooking', $this->kasir);
    OrderService::advance($order, 'ready', $this->kasir);
    expect(fn () => OrderService::advance($order, 'cooking', $this->kasir))->toThrow(ValidationException::class, 'Cannot move order from ready to cooking');
    expect(fn () => OrderService::advance($order, 'picked_up', $this->kasir))->toThrow(ValidationException::class);
    $order = OrderService::advance($order, 'served', $this->kasir);

    expect($order)->status->toBe('served')->cooking_at->not->toBeNull()->ready_at->not->toBeNull()->done_at->not->toBeNull();
});

it('voids a pending line and returns its stock', function () {
    $order = placeOrder(dineIn([burgerLine(2), burgerLine(1, [$this->extraCheese->id])]), $this->kasir);
    [$first, $second] = $order->lines;
    expect(stockOf($this->cheddar))->toBe(6.0);

    $dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    expect(fn () => OrderService::voidLines($order, [$first->id], 'Guest changed mind', $dapur))->toThrow(AuthorizationException::class);

    OrderService::voidLines($order, [$first->id], 'Guest changed mind', $this->kasir);

    expect(stockOf($this->bun))->toBe(9.0)->and(stockOf($this->cheddar))->toBe(8.0);
    expect(StockMovement::where('type', 'return_void')->pluck('qty_change')->all())->toBe([2.0, 2.0]);
    expect($first->fresh())->voided_at->not->toBeNull()->void_reason->toBe('Guest changed mind')->voided_by->toBe($this->kasir->id);
    expect($order->fresh()->status)->toBe('pending');
    expect(fn () => OrderService::voidLines($order, [$first->id], 'Again', $this->kasir))->toThrow(ValidationException::class);

    OrderService::voidLines($order, [$second->id], 'Out of time', $this->kasir);
    expect($order->fresh()->status)->toBe('voided')->and(stockOf($this->cheddar))->toBe(10.0);
    expect(AuditLog::where('action', 'order.void')->count())->toBe(2);
});

it('needs an approver PIN holder to void after cooking and keeps stock', function () {
    $order = OrderService::advance(placeOrder(dineIn([burgerLine()]), $this->kasir), 'cooking', $this->kasir);
    $line = $order->lines->first();

    expect(fn () => OrderService::voidLines($order, [$line->id], 'Burnt', $this->kasir))->toThrow(AuthorizationException::class);
    expect(fn () => OrderService::voidLines($order, [$line->id], 'Burnt', $this->kasir, $this->kasir))->toThrow(AuthorizationException::class);

    OrderService::voidLines($order, [$line->id], 'Burnt', $this->kasir, $this->owner);

    expect(stockOf($this->bun))->toBe(9.0)->and(stockOf($this->cheddar))->toBe(9.0);
    $waste = StockMovement::where('type', 'waste_void')->get();
    expect($waste)->toHaveCount(2)->and($waste->pluck('qty_change')->unique()->all())->toBe([0.0])
        ->and($waste->first()->note)->toBe('Waste (void) · 1 × Cheese Burger');
    expect($line->fresh())->void_approved_by->toBe($this->owner->id);
    expect($order->fresh()->status)->toBe('voided');
    expect(AuditLog::where('action', 'order.void')->first()->data)->toMatchArray(['reason' => 'Burnt', 'approved_by' => $this->owner->id]);
});

it('accepts concurrently without crashing when stock runs short', function () {
    $this->bun->forceFill(['stock_qty' => 1])->save();
    $a = placeOrder(dineIn([burgerLine()]));
    $b = placeOrder(dineIn([burgerLine()]));

    OrderService::accept($a, $this->kasir);
    OrderService::accept($b, $this->owner);

    expect($a->fresh()->status)->toBe('pending')->and($b->fresh()->status)->toBe('pending');
    expect(stockOf($this->bun))->toBe(-1.0)->and(Availability::soldOutItemIds())->toContain($this->burger->id);
});

it('broadcasts pickup number only on the queue channel', function () {
    Event::fake([OrderUpdated::class]);

    $order = placeOrder(['type' => 'takeaway', 'guest_name' => 'Sari', 'guest_phone' => '0812', 'lines' => [burgerLine()]], $this->kasir);
    $order->bill->forceFill(['pickup_number' => 'T-001'])->save(); // the queue copy stays silent until payment gives the number

    Event::assertDispatched(OrderUpdated::class, function (OrderUpdated $e) {
        $names = collect($e->broadcastOn())->map->name->all();
        if ($names === ['queue']) {
            return $e->broadcastOn()[0] instanceof Channel && ! $e->broadcastOn()[0] instanceof PrivateChannel
                && array_keys($e->broadcastWith()) === ['pickup_number', 'status'];
        }

        return false;
    });
    Event::assertDispatched(OrderUpdated::class, function (OrderUpdated $e) use ($order) {
        $payload = $e->broadcastWith();

        return collect($e->broadcastOn())->map->name->all() === ['private-kitchen', 'private-cashier']
            && $payload['id'] === $order->id && $payload['type'] === 'takeaway' && ! array_key_exists('guest_name', $payload)
            && ! str_contains(json_encode($payload), 'Sari');
    });

    Event::fake([OrderUpdated::class]);
    placeOrder(dineIn([burgerLine()]), $this->kasir);
    Event::assertDispatchedTimes(OrderUpdated::class, 1);
    Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->broadcastWith()['table'] === 'T4' && $e->broadcastWith()['lines'][0]['name'] === 'Cheese Burger');
});
