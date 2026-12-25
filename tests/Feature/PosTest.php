<?php

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $role = fn (string $r) => tap(User::factory()->create(['pin' => '123456']), fn ($u) => $u->assignRole($r));
    $this->kasir = $role('Kasir');
    $this->dapur = $role('Dapur');
    $this->owner = $role('Owner');
    $this->bun = stocked('Bun', 10);
    $this->burger = dish('Cheese Burger', [$this->bun->id => 1]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
});

function posLines(int $qty = 1): array
{
    return [['menu_item_id' => test()->burger->id, 'qty' => $qty, 'choice_ids' => []]];
}

function qrOrder(): Order
{
    return OrderService::place(['type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Rafi', 'lines' => posLines()], null, (string) Str::uuid());
}

function cashierOrder(int $qty = 1): Order
{
    return OrderService::place(['type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Budi', 'lines' => posLines($qty)], test()->kasir, (string) Str::uuid());
}

it('serves the POS page with categories, items, sold-out ids, incoming, open bills and ready orders', function () {
    $waiting = qrOrder();
    $ready = cashierOrder();
    OrderService::advance($ready, 'cooking', $this->dapur);
    OrderService::advance($ready, 'ready', $this->dapur);
    $soldOut = dish('Pasta', [stocked('Noodle', 0)->id => 1]);

    $this->actingAs($this->kasir)->get('/pos')->assertOk()->assertInertia(fn ($p) => $p
        ->component('pos/index')
        ->where('categories.0.items.0.id', $this->burger->id)
        ->where('sold_out_ids', [$soldOut->id])
        ->where('incoming.0.id', $waiting->id)
        ->where('incoming.0.total', 35000)
        ->where('open_bills.0.table', 'T4')
        ->where('open_bills.0.total', 35000) // the waiting QR order is not on the bill yet
        ->where('ready.0.id', $ready->id)
        ->has('tables', 1));

    $this->actingAs($this->dapur)->get('/pos')->assertForbidden();
});

it('gives the POS tile the category photo URL, or null without one', function () {
    Storage::fake('public');
    MenuCategory::first()->forceFill(['photo_path' => 'categories/food.png'])->save();

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p
        ->where('categories.0.photo_url', Storage::disk('public')->url('categories/food.png'))
        ->where('categories.1.photo_url', null));
});

it('tells the incoming panel how many orders the table already has, lists open bills in the order they were opened, and keeps empty categories', function () {
    $other = Table::create(['name' => 'T5', 'area' => 'Main hall', 'seats' => 4]);
    cashierOrder(); // T4 opens its bill first, then T5
    OrderService::place(['type' => 'dine_in', 'table_id' => $other->id, 'guest_name' => 'Sari', 'lines' => posLines()], $this->kasir, (string) Str::uuid());
    qrOrder(); // a guest at T4 orders again: waiting, with one order already on the bill

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p
        ->where('open_bills.0.table', 'T4')->where('open_bills.1.table', 'T5')
        ->where('incoming.0.bill_orders', 1)->where('incoming.0.new_table', false)
        ->has('categories', 4)); // Food has the burger; Drinks, Snacks and Dessert are empty but still listed
});

it('places a cashier order with server prices and replays the same idempotency key', function () {
    $body = ['idempotency_key' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi',
        'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 2, 'choice_ids' => [], 'unit_price' => 1]]];

    $this->actingAs($this->kasir)->post('/orders', $body)->assertRedirect();
    $this->post('/orders', $body)->assertRedirect();

    expect(Order::count())->toBe(1)->and(OrderLine::sole()->unit_price)->toBe(35000)
        ->and(Order::sole()->status)->toBe('pending')->and($this->bun->fresh()->stock_qty)->toBe(8.0);
});

it('refuses to replay an idempotency key against another bill', function () {
    $held = fn (array $extra = []) => ['idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'hold' => true, 'guest_name' => 'Rina', 'lines' => posLines()] + $extra;
    $first = $held();
    $this->actingAs($this->kasir)->post('/orders', $first)->assertRedirect();
    $this->post('/orders', $held())->assertRedirect();
    $other = Order::latest('id')->first()->bill_id;

    $this->post('/orders', $first + ['bill_id' => $other])->assertStatus(409);
    expect(Order::count())->toBe(2);
});

it('authorises each order action by its permission', function () {
    $body = ['idempotency_key' => (string) Str::uuid(), 'type' => 'takeaway', 'guest_name' => 'Rina', 'lines' => posLines()];
    $this->actingAs($this->dapur)->post('/orders', $body)->assertForbidden();

    $order = qrOrder();
    $this->actingAs($this->dapur)->post("/orders/{$order->id}/accept")->assertForbidden();
    $this->actingAs($this->kasir)->post("/orders/{$order->id}/accept")->assertRedirect();
    expect($order->fresh()->status)->toBe('pending');

    // Cooking/ready is the kitchen's move, served is the cashier's.
    $this->post("/orders/{$order->id}/status", ['to' => 'cooking'])->assertForbidden();
    $this->actingAs($this->dapur)->post("/orders/{$order->id}/status", ['to' => 'cooking'])->assertRedirect();
    $this->post("/orders/{$order->id}/status", ['to' => 'ready'])->assertRedirect();
    $this->post("/orders/{$order->id}/status", ['to' => 'served'])->assertForbidden();
    $this->actingAs($this->kasir)->post("/orders/{$order->id}/status", ['to' => 'served'])->assertRedirect();
    expect($order->fresh()->status)->toBe('served');

    $rejected = qrOrder();
    $this->post("/orders/{$rejected->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/orders/{$rejected->id}/reject", ['reason' => 'Item sold out'])->assertRedirect();
    expect($rejected->fresh())->status->toBe('rejected')->reject_reason->toBe('Item sold out');
});

it('accepts and rejects only QR orders', function () {
    // A cashier takeaway waits for payment (Task 15); accepting it here would skip paying.
    $takeaway = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Rina', 'lines' => posLines()], $this->kasir, (string) Str::uuid());

    $this->actingAs($this->kasir)->post("/orders/{$takeaway->id}/accept")->assertSessionHasErrors('order');
    $this->post("/orders/{$takeaway->id}/reject", ['reason' => 'Other'])->assertSessionHasErrors('order');
    expect($takeaway->fresh()->status)->toBe('waiting');
});

it('voids a pending line without an approver and returns its stock', function () {
    $order = cashierOrder(2);

    $this->actingAs($this->kasir)->post("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'Guest changed mind'])->assertRedirect();

    expect($order->fresh()->status)->toBe('voided')->and($this->bun->fresh()->stock_qty)->toBe(10.0);
});

it('refuses a void once the kitchen started, even with an Owner PIN', function () {
    $order = cashierOrder();
    OrderService::advance($order, 'cooking', $this->dapur);

    $this->actingAs($this->owner)->postJson("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'Burnt', 'approver_username' => $this->owner->username, 'approver_pin' => '123456'])
        ->assertStatus(422)->assertJsonValidationErrors(['lines' => "This item is already being cooked and can't be voided."]);
    // The bill's remove/− (before_kitchen) is refused the same way.
    $this->actingAs($this->kasir)->postJson("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'x', 'before_kitchen' => true])->assertStatus(422);
    expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0)->and(StockMovement::where('type', 'waste_void')->count())->toBe(0)
        ->and($order->fresh()->status)->toBe('cooking')->and($this->owner->fresh()->failed_pin_attempts)->toBe(0); // the PIN is not even looked at
});

it('wastes a restaurant mistake without a PIN: off the bill and the payment, stock kept out as waste, Owner and Dapur told', function () {
    $order = cashierOrder(); // T4: 1 × Cheese Burger
    $second = cashierOrder(); // another 1 × Cheese Burger on the same bill
    OrderService::advance($order, 'cooking', $this->dapur);
    $line = $order->lines[0];

    $this->actingAs($this->kasir)->post("/orders/{$order->id}/waste-mistake", ['line_ids' => [$line->id], 'reason' => 'Wrong item cooked'])->assertRedirect();

    expect($line->fresh())->voided_at->not->toBeNull()->void_reason->toBe('Restaurant mistake · Wrong item cooked')->void_approved_by->toBeNull()
        ->and($order->fresh()->status)->toBe('voided')
        ->and($this->bun->fresh()->stock_qty)->toBe(8.0) // nothing returned
        ->and(StockMovement::where('type', 'waste_void')->sole())->qty_change->toBe(0.0)->note->toBe('Restaurant mistake · Wrong item cooked · 1 × Cheese Burger')
        ->and(AuditLog::where('action', 'order.waste_mistake')->sole()->data)->toMatchArray(['reason' => 'Restaurant mistake · Wrong item cooked']);
    $told = DB::table('notifications')->where('event', 'item_voided_after_cooking')->get();
    expect($told->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $this->dapur->id])->sort()->values()->all())
        ->and(json_decode($told->first()->data, true)['title'])->toBe("Item wasted · {$order->number}");

    // The bill now holds only the second burger, and paying the bill pays only that.
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('open_bills.0.total', 35000));
    $payment = PaymentService::pay($order->bill->fresh(), $second->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    expect($payment->fresh()->bill->status)->toBe('paid')->and($line->fresh()->payment_id)->toBeNull();
});

it('refuses a restaurant mistake on a paid line, before the kitchen, or with a reason not in Parameters', function () {
    $order = cashierOrder();
    $waste = fn (array $extra = []) => $this->actingAs($this->kasir)->postJson("/orders/{$order->id}/waste-mistake", $extra + ['line_ids' => [$order->lines[0]->id], 'reason' => 'Quality issue']);

    $waste()->assertStatus(422)->assertJsonValidationErrors(['lines' => 'The kitchen has not started this item: use Void instead.']); // pending
    OrderService::advance($order, 'cooking', $this->dapur);
    $waste(['reason' => 'Made up'])->assertStatus(422)->assertJsonValidationErrors('reason');
    $waste(['reason' => ''])->assertStatus(422)->assertJsonValidationErrors('reason');
    PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    $waste()->assertStatus(422)->assertJsonValidationErrors(['lines' => 'A paid line cannot be wasted']);
    expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0)->and(StockMovement::where('type', 'waste_void')->count())->toBe(0);
});

it('locks the needed ingredient rows before the stock check on a cashier dine-in order', function () {
    // Two concurrent cashier orders cannot be raced in one test process: check the lock comes before the check instead.
    DB::enableQueryLog();
    cashierOrder();
    $queries = collect(DB::getQueryLog())->pluck('query');
    $lock = $queries->search(fn ($q) => str_contains($q, 'from "ingredients"') && str_contains($q, 'for update'));
    $check = $queries->search(fn ($q) => str_starts_with($q, 'select "stock_qty", "id" from "ingredients" where'));

    expect($lock)->toBeInt()->and($check)->toBeInt()->and($lock)->toBeLessThan($check);
});

it('authorises private channels by permission', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => '1']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $auth = fn (User $u, string $channel) => $this->actingAs($u)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"]);

    $auth($this->kasir, 'kitchen')->assertForbidden();
    $auth($this->dapur, 'kitchen')->assertOk();
    $auth($this->kasir, 'cashier')->assertOk();
    $auth($this->dapur, 'cashier')->assertForbidden();
});

it('lists today\'s paid takeaways in the kitchen with their payment, for the receipt and cancel', function () {
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Sari', 'lines' => posLines()], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    OrderService::place(['type' => 'takeaway', 'guest_name' => 'Unpaid', 'lines' => posLines()], $this->kasir, (string) Str::uuid());

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($page) => $page
        ->has('takeaways', 1)
        ->where('takeaways.0', ['payment_id' => $p->id, 'pickup_number' => 'T-001', 'guest_name' => 'Sari', 'total' => $p->total, 'status' => 'pending']));

    OrderService::advance($order, 'cooking', $this->kasir);
    OrderService::advance($order, 'ready', $this->kasir);
    OrderService::advance($order, 'picked_up', $this->kasir);
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($page) => $page->has('takeaways', 0));
});

it('takes no staff order without an open shift: nothing reaches the kitchen, no stock moves', function () {
    closeShift();

    foreach (['dine_in', 'takeaway'] as $type) {
        $this->actingAs($this->kasir)->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => $type, 'table_id' => $type === 'dine_in' ? $this->table->id : null, 'guest_name' => 'Budi', 'lines' => posLines()])
            ->assertSessionHasErrors(['shift' => 'Open a shift first']);
    }
    // The Owner is no exception.
    $this->actingAs($this->owner)->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'lines' => posLines()])->assertSessionHasErrors('shift');

    expect(Order::count())->toBe(0)->and(Bill::count())->toBe(0)->and((float) $this->bun->fresh()->stock_qty)->toBe(10.0);
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('shift_open', false));
});

it('keeps a QR order waiting until a shift is open, then accepts it', function () {
    closeShift();
    $order = qrOrder(); // guests can still send it

    $this->actingAs($this->kasir)->post("/orders/{$order->id}/accept")->assertSessionHasErrors('shift');
    expect($order->fresh()->status)->toBe('waiting')->and(StockMovement::count())->toBe(0);

    openShift($this->kasir);
    $this->post("/orders/{$order->id}/accept")->assertSessionHasNoErrors();
    expect($order->fresh()->status)->toBe('pending');
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('shift_open', true));
});

it('still lets the kitchen finish and the cashier reject after the shift closed', function () {
    $cooking = cashierOrder();
    $waiting = qrOrder();
    closeShift();

    $this->actingAs($this->dapur)->post("/orders/{$cooking->id}/status", ['to' => 'cooking'])->assertSessionHasNoErrors();
    $this->actingAs($this->kasir)->post("/orders/{$waiting->id}/reject", ['reason' => 'Closed'])->assertSessionHasNoErrors();
    expect($cooking->fresh()->status)->toBe('cooking')->and($waiting->fresh()->status)->toBe('rejected');
});

it('tells the POS whose open bill a table has', function () {
    $free = Table::create(['name' => 'T5', 'area' => 'Main hall', 'seats' => 2]);
    cashierOrder(); // Budi at T4

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p
        ->where('tables.0', ['id' => $this->table->id, 'name' => 'T4', 'area' => 'Main hall', 'guest' => 'Budi', 'phone' => null, 'paid' => false])
        ->where('tables.1.id', $free->id)->where('tables.1.guest', null));

    // Paid early the table stays in use until the order is served (R4-1); then it is free.
    Bill::query()->update(['status' => 'paid']);
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.guest', 'Budi')->where('tables.0.paid', true));
    Order::query()->update(['status' => 'served']);
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.guest', null));
});

it('sends the new rates on the live reload of an open till after the tax mode changes', function () {
    // The till opened with prices before tax; the owner then switches the mode while it stays open.
    $till = $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('rates.tax_included', false));
    Setting::put('tax_included', true);
    Setting::put('service_taxed', false);

    // The POS live reload (X-Inertia-Partial-Data) carries the rates with the other live props.
    $till->assertInertia(fn ($p) => $p->reloadOnly(['rates', 'incoming'], fn ($r) => $r->where('rates.tax_included', true)->where('rates.service_taxed', false)->missing('categories')));
});
