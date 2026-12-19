<?php

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Models\MenuCategory;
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

it('refuses an approver who still has a temporary PIN, even with the right PIN', function () {
    $order = cashierOrder();
    OrderService::advance($order, 'cooking', $this->dapur);
    $this->owner->forceFill(['must_change_pin' => true])->save();
    $void = fn () => $this->actingAs($this->kasir)->post("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'Burnt', 'approver_username' => $this->owner->username, 'approver_pin' => '123456']);

    $void()->assertSessionHasErrors(['approver_pin' => "{$this->owner->name} has a temporary PIN and must choose their own at sign-in before approving."]);
    expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0);

    $this->owner->forceFill(['must_change_pin' => false])->save();
    $void()->assertRedirect();
    expect(OrderLine::sole()->voided_at)->not->toBeNull();
});

it('voids after cooking only with a valid approver PIN', function () {
    $order = cashierOrder();
    OrderService::advance($order, 'cooking', $this->dapur);
    $void = fn (array $extra) => $this->actingAs($this->kasir)->post("/orders/{$order->id}/void", ['line_ids' => [$order->lines[0]->id], 'reason' => 'Burnt'] + $extra);
    $nothingWritten = fn () => expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0)
        ->and(StockMovement::where('type', 'waste_void')->count())->toBe(0)
        ->and($order->fresh()->status)->toBe('cooking');

    $void([])->assertSessionHasErrors(['approver_username', 'approver_pin']);
    $nothingWritten();

    $void(['approver_username' => $this->owner->username, 'approver_pin' => '999999'])->assertSessionHasErrors(['approver_pin' => 'Approver PIN is incorrect. 4 attempts left.']);
    $nothingWritten();
    expect($this->owner->fresh()->failed_pin_attempts)->toBe(1);

    $void(['approver_username' => 'nobody', 'approver_pin' => '123456'])->assertSessionHasErrors(['approver_pin' => 'Approver PIN is incorrect. 4 attempts left.']);
    $nothingWritten();

    // A right PIN from a user who may not approve voids.
    $other = tap(User::factory()->create(['pin' => '654321']), fn ($u) => $u->assignRole('Kasir'));
    $void(['approver_username' => $other->username, 'approver_pin' => '654321'])->assertForbidden();
    $nothingWritten();

    $void(['approver_username' => $this->owner->username, 'approver_pin' => '123456'])->assertRedirect();
    expect(OrderLine::sole())->voided_at->not->toBeNull()->void_approved_by->toBe($this->owner->id)
        ->and(StockMovement::where('type', 'waste_void')->count())->toBe(1)
        ->and($this->owner->fresh()->failed_pin_attempts)->toBe(0);
});

it('locks the approver after 5 wrong PINs, like sign in', function () {
    $order = cashierOrder();
    OrderService::advance($order, 'cooking', $this->dapur);
    $void = fn (string $pin) => $this->actingAs($this->kasir)->post("/orders/{$order->id}/void",
        ['line_ids' => [$order->lines[0]->id], 'reason' => 'Burnt', 'approver_username' => $this->owner->username, 'approver_pin' => $pin]);

    foreach (range(1, 5) as $_) {
        $void('999999')->assertSessionHasErrors('approver_pin');
    }
    expect($this->owner->fresh()->locked_at)->not->toBeNull();
    $void('123456')->assertSessionHasErrors(['approver_pin' => 'Account locked. Ask the Owner to reset your PIN.']);
    expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0);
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

    expect(Order::count())->toBe(0)->and(App\Models\Bill::count())->toBe(0)->and((float) $this->bun->fresh()->stock_qty)->toBe(10.0);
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
    App\Models\Bill::query()->update(['status' => 'paid']);
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.guest', 'Budi')->where('tables.0.paid', true));
    App\Models\Order::query()->update(['status' => 'served']);
    $this->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.guest', null));
});
