<?php

use App\Events\OrderUpdated;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    $this->burger = dish('Cheese Burger', [stocked('Bun', 50)->id => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
});

function takeawayOrder(array $lines, string $type = 'dine_in', array $more = []): Order
{
    return OrderService::place([
        'type' => $type, 'table_id' => $type === 'dine_in' ? test()->table->id : null, 'guest_name' => 'Budi',
        'lines' => array_map(fn ($t) => ['menu_item_id' => test()->burger->id, 'qty' => 1, 'choice_ids' => [], 'takeaway' => $t], $lines), ...$more,
    ], test()->kasir, (string) Str::uuid());
}

it('stores the takeaway flag per line on a dine-in order, never on a takeaway bill', function () {
    expect(takeawayOrder([true, false])->lines->pluck('takeaway')->all())->toBe([true, false]);
    expect(takeawayOrder([true], 'takeaway')->lines->pluck('takeaway')->all())->toBe([false]);
});

it('toggles takeaway on a pending order, broadcasts and audits', function () {
    $order = takeawayOrder([false, false]);
    Event::fake([OrderUpdated::class]);

    $this->actingAs($this->kasir)->post("/orders/{$order->id}/takeaway", ['line_ids' => [$order->lines[0]->id], 'takeaway' => true])->assertRedirect();

    expect($order->lines()->orderBy('id')->pluck('takeaway')->all())->toBe([true, false]);
    Event::assertDispatched(OrderUpdated::class);
    expect(AuditLog::where('action', 'order.takeaway')->count())->toBe(1);
    $this->actingAs($this->kasir)->post("/orders/{$order->id}/takeaway", ['line_ids' => [$order->lines[0]->id], 'takeaway' => false])->assertRedirect();
    expect($order->lines()->where('takeaway', true)->exists())->toBeFalse();
});

it('refuses to change a served order or a paid line', function () {
    $order = takeawayOrder([false, false]);
    [$a, $b] = $order->lines;
    PaymentService::pay($order->bill, [$a->id], [], null, 100000, (string) Str::uuid(), $this->kasir);

    expect(fn () => OrderService::setTakeaway($order, [$a->id], true, $this->kasir))->toThrow(ValidationException::class, "This item can't change any more.");
    OrderService::setTakeaway($order, [$b->id], true, $this->kasir);
    $order->forceFill(['status' => 'served'])->save();
    expect(fn () => OrderService::setTakeaway($order, [$b->id], false, $this->kasir))->toThrow(ValidationException::class, "This item can't change any more.");
    expect($b->fresh()->takeaway)->toBeTrue();
});

it('refuses a takeaway change once an equal split started, since it would change the fixed shares', function () {
    $order = takeawayOrder([false, false]);
    $order->bill->forceFill(['split_mode' => 'equal', 'split_parts' => 2, 'split_total' => 1])->save();

    $this->actingAs($this->kasir)->postJson("/orders/{$order->id}/takeaway", ['line_ids' => [$order->lines[0]->id], 'takeaway' => true])
        ->assertUnprocessable()->assertJsonValidationErrors(['lines' => OrderService::SPLIT_REFUSAL]);
    expect($order->lines()->where('takeaway', true)->exists())->toBeFalse();
});

it('needs pos.order', function () {
    $order = takeawayOrder([false]);

    $this->actingAs($this->dapur)->post("/orders/{$order->id}/takeaway", ['line_ids' => [$order->lines[0]->id], 'takeaway' => true])->assertForbidden();
});

it('shows takeaway in the kitchen, ticket, POS card payloads and charges service only on dine-in lines', function () {
    Setting::put('service_rate', 5);
    $order = takeawayOrder([true, false]);

    $this->actingAs($this->dapur)->get('/kitchen')->assertInertia(fn ($p) => $p->where('orders.0.lines.0.takeaway', true)->where('orders.0.lines.1.takeaway', false));
    $this->actingAs($this->kasir)->getJson("/orders/{$order->id}/ticket")->assertJsonPath('lines.0.takeaway', true)->assertJsonPath('lines.1.takeaway', false);
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('open_bills.0.orders.0.lines.0.takeaway', true));

    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), $this->kasir);
    expect($payment)->subtotal->toBe(70000)->service->toBe(1750); // 5% of the dine-in 35.000 only
    $this->actingAs($this->kasir)->getJson("/payments/{$payment->id}/receipt")->assertJsonPath('receipt.lines.0.takeaway', true);
});

it('moves only some units of a line to takeaway by splitting it', function () {
    $order = OrderService::place([
        'type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi',
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 3, 'choice_ids' => [], 'takeaway' => false]],
    ], $this->kasir, (string) Str::uuid());
    $line = $order->lines[0];
    $bun = Ingredient::where('name', 'Bun')->first()->stock_qty;

    $this->actingAs($this->kasir)->post("/orders/{$order->id}/takeaway", ['line_ids' => [$line->id], 'takeaway' => true, 'units' => 1])->assertRedirect();

    $lines = $order->lines()->orderBy('id')->get();
    expect($lines->map(fn ($l) => [$l->qty, (bool) $l->takeaway])->all())->toBe([[2, false], [1, true]])
        ->and($lines[1]->split_from_id)->toBe($line->id)
        ->and(Ingredient::where('name', 'Bun')->first()->stock_qty)->toEqual($bun); // no stock moves on a split

    // All units (or more) flip the whole line, no split.
    $this->post("/orders/{$order->id}/takeaway", ['line_ids' => [$line->id], 'takeaway' => true, 'units' => 2])->assertRedirect();
    expect($order->lines()->count())->toBe(2)->and($order->lines()->where('takeaway', true)->sum('qty'))->toBe(3);
});

it('refuses a typed void reason that borrows the restaurant-mistake prefix the void alert skips', function () {
    $order = takeawayOrder([false]);
    $reason = OrderService::MISTAKE.'burnt';

    expect(fn () => OrderService::voidLines($order, [$order->lines[0]->id], $reason, $this->kasir))->toThrow(ValidationException::class, 'Use "Waste: restaurant mistake"');
    expect(fn () => OrderService::voidLines($order, [$order->lines[0]->id], '  '.$reason, $this->kasir))->toThrow(ValidationException::class);
    expect($order->lines()->whereNotNull('voided_at')->exists())->toBeFalse();
});
