<?php

use App\Events\OrderUpdated;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    $this->bun = stocked('Bun', 50);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1.5]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
});

function pendingOrder(int ...$qtys): Order
{
    return OrderService::place([
        'type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Budi',
        'lines' => array_map(fn ($q) => ['menu_item_id' => test()->burger->id, 'qty' => $q, 'choice_ids' => []], $qtys),
    ], test()->kasir, (string) Str::uuid());
}

function removePending(Order $order, OrderLine $line, ?int $units = null)
{
    return test()->actingAs(test()->kasir)->post("/orders/{$order->id}/void", ['line_ids' => [$line->id], 'reason' => 'Guest changed mind', 'before_kitchen' => true, 'units' => $units]);
}

it('removes a pending line without approval, returns its stock and drops it from the kitchen', function () {
    $order = pendingOrder(1, 2);
    expect($this->bun->fresh()->stock_qty)->toBe(45.5);
    Event::fake([OrderUpdated::class]);

    removePending($order, $order->lines[1])->assertRedirect()->assertSessionHasNoErrors();

    expect($order->lines[1]->fresh()->voided_at)->not->toBeNull()->and($this->bun->fresh()->stock_qty)->toBe(48.5);
    Event::assertDispatched(OrderUpdated::class);
    $this->actingAs($this->dapur)->get('/kitchen')->assertInertia(fn ($p) => $p->count('orders.0.lines', 1));
});

it('takes one unit off a line: the rest stays, stock comes back for one, and voiding the rest nets to the whole', function () {
    $order = pendingOrder(3);
    $line = $order->lines[0];

    removePending($order, $line, 1)->assertSessionHasNoErrors();
    removePending($order, $line, 1)->assertSessionHasNoErrors();

    expect($line->fresh())->qty->toBe(1)->voided_at->toBeNull();
    expect(OrderLine::whereNotNull('voided_at')->pluck('qty')->all())->toBe([1, 1]);
    expect($this->bun->fresh()->stock_qty)->toBe(48.5);

    removePending($order, $line)->assertSessionHasNoErrors();
    expect($this->bun->fresh()->stock_qty)->toBe(50.0)->and($order->fresh()->status)->toBe('voided');
});

it('refuses when the kitchen started first, changing nothing', function () {
    $order = pendingOrder(2);
    OrderService::advance($order, 'cooking', $this->dapur); // the kitchen wins the race

    removePending($order, $order->lines[0])->assertSessionHasErrors(['lines' => "This item is already being cooked and can't be voided."]);
    removePending($order, $order->lines[0], 1)->assertSessionHasErrors('lines');

    expect($order->lines[0]->fresh())->qty->toBe(2)->voided_at->toBeNull();
    expect($this->bun->fresh()->stock_qty)->toBe(47.0);
});

it('treats a repeated remove as done: stock comes back once', function () {
    $order = pendingOrder(2);

    removePending($order, $order->lines[0])->assertSessionHasNoErrors();
    removePending($order, $order->lines[0])->assertSessionHasNoErrors(); // the order is voided now; still a no-op

    expect($this->bun->fresh()->stock_qty)->toBe(50.0);
});

it('needs pos.void_before_kitchen', function () {
    $order = pendingOrder(1);

    $this->actingAs($this->dapur)->post("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'Guest changed mind', 'before_kitchen' => true])->assertForbidden();
    expect($order->lines[0]->fresh()->voided_at)->toBeNull();
});

it('keeps the paid units\' stock out when the unpaid rest of a part-paid line is taken off', function () {
    $order = pendingOrder(3); // 4.5 out
    $line = $order->lines[0];
    $payOne = fn () => PaymentService::pay($order->bill, [$line->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2, 'units' => [$line->id => 1]]);
    $payOne();
    $paid = OrderLine::whereNotNull('payment_id')->sole();
    expect($paid)->qty->toBe(1)->split_from_id->toBe($line->id)->and($line->fresh()->qty)->toBe(2);

    removePending($order, $line, 1)->assertSessionHasNoErrors();
    expect($this->bun->fresh()->stock_qty)->toBe(47.0); // exactly one unit back

    removePending($order, $line)->assertSessionHasNoErrors();
    expect($this->bun->fresh()->stock_qty)->toBe(48.5) // the rest back; the paid unit's 1.5 stays out
        ->and($paid->fresh()->voided_at)->toBeNull()
        ->and(OrderLine::whereNotNull('voided_at')->pluck('split_from_id')->all())->toBe([$line->id, null]);
});

it('returns exactly two units when the unpaid rest of three goes at once', function () {
    $order = pendingOrder(3);
    $line = $order->lines[0];
    PaymentService::pay($order->bill, [$line->id], [], null, 100000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2, 'units' => [$line->id => 1]]);

    removePending($order, $line)->assertSessionHasNoErrors();
    expect($this->bun->fresh()->stock_qty)->toBe(48.5);
});

it('lets a held takeaway lose a unit or a whole line with no stock movement, and cancels the bill when nothing is left', function () {
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'hold' => true,
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    [$a, $b] = [$order->lines[0], $order->lines[1]];
    expect($order->status)->toBe('waiting')->and($this->bun->fresh()->stock_qty)->toBe(50.0);
    $moves = StockMovement::count();

    removePending($order, $a, 1)->assertSessionHasNoErrors();
    removePending($order, $b)->assertSessionHasNoErrors();
    expect($a->fresh()->qty)->toBe(1)->and($b->fresh()->voided_at)->not->toBeNull()->and($order->bill->fresh()->status)->toBe('open');

    removePending($order, $a)->assertSessionHasNoErrors();
    expect($order->bill->fresh()->status)->toBe('cancelled')->and(StockMovement::count())->toBe($moves)->and($this->bun->fresh()->stock_qty)->toBe(50.0);
});
