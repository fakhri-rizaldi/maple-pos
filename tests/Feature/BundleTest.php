<?php

use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\OrderLine;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\Bundles;
use App\Services\OrderService;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta'); // a Thursday
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($this->kasir);
    openShift($this->kasir);
    $this->bun = stocked('Bun', 10);
    $this->tea = stocked('Tea', 10);
    $this->cola = stocked('Cola', 10);
    $this->burger = dish('Burger', [$this->bun->id => 1]);
    $this->icedTea = tap(dish('Iced Tea', [$this->tea->id => 1]))->update(['price' => 12000]);
    $this->colaItem = tap(dish('Cola', [$this->cola->id => 1]))->update(['price' => 10000]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
    // Combo: a burger and a drink (cola, or tea for +3.000) at 50.000.
    $this->combo = makeBundle();
});

function makeBundle(array $over = [], bool $withParts = true): Bundle
{
    $t = test();
    $b = Bundle::create($over + ['name' => 'Combo', 'price' => 50000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    if ($withParts) {
        $b->items()->create(['menu_item_id' => $t->burger->id, 'qty' => 1]);
        $g = $b->groups()->create(['name' => 'Drink', 'pick' => 1, 'sort' => 0]);
        $g->options()->create(['menu_item_id' => $t->colaItem->id, 'upcharge' => 0, 'sort' => 0]);
        $g->options()->create(['menu_item_id' => $t->icedTea->id, 'upcharge' => 3000, 'sort' => 1]);
    }

    return $b->fresh(); // column defaults
}

/** Every fixed item of the bundle, with nothing to choose. */
function fixedPicks(Bundle $b): array
{
    return $b->items()->pluck('id')->mapWithKeys(fn ($id) => [$id => []])->all();
}

/** A bundle request picking the tea (option 2) or the cola (option 1) for its drink group. */
function comboReq(?Bundle $b = null, int $qty = 1, string $drink = 'tea', array $over = []): array
{
    $b ??= test()->combo;
    $group = $b->groups->first();

    return $over + ['bundle_id' => $b->id, 'qty' => $qty, 'picks' => ['groups' => [$group->id => [['option_id' => $group->options[$drink === 'tea' ? 1 : 0]->id]]], 'choices' => fixedPicks($b)]];
}

function stockLeft($ingredient): float
{
    return $ingredient->fresh()->stock_qty;
}

function bundleOrder(array $bundles, array $lines = [], ?User $by = null, ?string $key = null)
{
    $data = ['type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Budi', 'lines' => $lines, 'bundles' => $bundles];

    return OrderService::place($data, $by ?? test()->kasir, $key ?? (string) Str::uuid());
}

it('shares a total over units in proportion with the exact sum', function (int $total, array $prices) {
    $shares = Bundles::shares($total, $prices);

    expect(array_sum($shares))->toBe($total)->and($shares)->toHaveCount(count($prices));
})->with([
    [100, [1, 1, 1]], [53000, [35000, 12000]], [1, [5, 5, 5]], [0, [10, 20]], [99999, [0, 0, 0]], [50000, [35000, 0]], [7, [1]],
]);

it('hands the leftover rupiah to the largest remainders, the first on a tie', function () {
    expect(Bundles::shares(100, [1, 1, 1]))->toBe([34, 33, 33])
        ->and(Bundles::shares(53000, [35000, 12000]))->toBe([39468, 13532])
        ->and(Bundles::shares(9, [0, 0, 0]))->toBe([3, 3, 3]);
});

it('adds up to the exact price over lines, bill and split, for a bundle of 3 with an upcharge', function () {
    $order = bundleOrder([comboReq(qty: 3)]);
    $lines = $order->lines;

    // (50.000 + 3.000 upcharge) × 3, one line per unit inside, each qty 3.
    expect($lines)->toHaveCount(2)->and($lines->pluck('qty')->unique()->all())->toBe([3])
        ->and($lines->sum(fn ($l) => $l->qty * $l->unit_price))->toBe(159000)
        ->and($lines->pluck('bundle_group')->unique())->toHaveCount(1)
        ->and($lines->pluck('bundle_name')->unique()->all())->toBe(['Combo'])->and($lines->pluck('bundle_id')->unique()->all())->toBe([$this->combo->id]);

    // One guest pays one of the three bundles (1 unit of each line): the bundle price, to the rupiah.
    $payment = PaymentService::pay($order->bill, [$lines[0]->id, $lines[1]->id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 3, 'units' => [$lines[0]->id => 1, $lines[1]->id => 1]]);
    expect($payment->subtotal)->toBe(53000);

    $all = OrderLine::where('order_id', $order->id)->get();
    expect($all)->toHaveCount(4)->and($all->sum(fn ($l) => $l->qty * $l->unit_price))->toBe(159000)
        ->and($all->pluck('bundle_group')->unique())->toHaveCount(1)->and($all->pluck('bundle_name')->unique()->all())->toBe(['Combo']);

    $rest = PaymentService::pay($order->bill->fresh(), $all->whereNull('payment_id')->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 2, 'parts' => 3]);
    expect($rest->subtotal)->toBe(106000);
});

it('prices only from the server: a posted price, extra picks and wrong picks are refused', function () {
    $req = comboReq();
    $req['unit_price'] = 1;
    $req['price'] = 1;
    $order = bundleOrder([$req]);
    expect($order->lines->sum('unit_price'))->toBe(53000);

    $group = $this->combo->groups->first();
    [$cola, $tea] = [$group->options[0]->id, $group->options[1]->id];
    $other = makeBundle(['name' => 'Other']);
    $bad = [
        'too many' => [$group->id => [['option_id' => $cola], ['option_id' => $tea]]],
        'none' => [],
        'option of another group' => [$group->id => [['option_id' => $other->groups->first()->options[0]->id]]],
        'unknown group' => [$group->id => [['option_id' => $cola]], 999999 => [['option_id' => $cola]]],
        'not an option' => [$group->id => [['option_id' => 999999]]],
    ];
    foreach ($bad as $label => $groups) {
        expect(fn () => bundleOrder([['bundle_id' => $this->combo->id, 'qty' => 1, 'picks' => ['groups' => $groups, 'choices' => fixedPicks($this->combo)]]]))->toThrow(ValidationException::class);
    }
    expect(OrderLine::count())->toBe(2);
});

it('lets the same option be picked twice', function () {
    $b = makeBundle(['name' => 'Two drinks'], false);
    $g = $b->groups()->create(['name' => 'Drink', 'pick' => 2, 'sort' => 0]);
    $o = $g->options()->create(['menu_item_id' => $this->colaItem->id, 'upcharge' => 0, 'sort' => 0]);
    $order = bundleOrder([['bundle_id' => $b->id, 'qty' => 1, 'picks' => ['groups' => [$g->id => [['option_id' => $o->id], ['option_id' => $o->id]]]]]]);

    expect($order->lines)->toHaveCount(2)->and($order->lines->sum('unit_price'))->toBe(50000);
});

it('needs the required option of an item inside, and adds its delta to the price', function () {
    $size = $this->burger->optionGroups()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1, 'sort' => 0]);
    $large = $size->choices()->create(['name' => 'Large', 'price_delta' => 4000, 'sort' => 0, 'is_active' => true]);
    $fixed = $this->combo->items->first();

    expect(fn () => bundleOrder([comboReq()]))->toThrow(ValidationException::class);
    $req = comboReq();
    $req['picks']['choices'] = [$fixed->id => [$large->id]];
    $order = bundleOrder([$req]);

    expect($order->lines->sum('unit_price'))->toBe(57000)->and($order->lines->firstWhere('menu_item_id', $this->burger->id)->choice_ids)->toBe([$large->id]);
});

it('checks availability: day, hours past midnight, dates, active, channel', function () {
    $at = fn (string $t) => CarbonImmutable::parse("$t Asia/Jakarta");
    $night = makeBundle(['name' => 'Night', 'days' => [4], 'starts_at' => '22:00', 'ends_at' => '02:00'], false); // Thursday night
    expect(Bundles::available($night, 'pos', $at('2026-12-10 23:00')))->toBeTrue()
        ->and(Bundles::available($night, 'pos', $at('2026-12-11 01:30')))->toBeTrue() // Friday 01:30 is still Thursday's night
        ->and(Bundles::available($night, 'pos', $at('2026-12-11 02:00')))->toBeFalse()
        ->and(Bundles::available($night, 'pos', $at('2026-12-10 01:30')))->toBeFalse() // Wednesday's night
        ->and(Bundles::available($night, 'pos', $at('2026-12-10 21:59')))->toBeFalse()
        ->and(Bundles::available($night, 'pos', $at('2026-12-11 23:00')))->toBeFalse(); // Friday

    $lunch = makeBundle(['name' => 'Lunch', 'starts_at' => '11:00', 'ends_at' => '14:00', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-10'], false);
    expect(Bundles::available($lunch, 'pos', $at('2026-12-10 11:00')))->toBeTrue()
        ->and(Bundles::available($lunch, 'pos', $at('2026-12-10 14:00')))->toBeFalse()
        ->and(Bundles::available($lunch, 'pos', $at('2026-12-11 12:00')))->toBeFalse()
        ->and(Bundles::available($lunch, 'pos', $at('2026-12-09 12:00')))->toBeFalse();

    $this->combo->update(['show_qr' => false]);
    expect(Bundles::available($this->combo, 'pos'))->toBeTrue()->and(Bundles::available($this->combo, 'qr'))->toBeFalse();
    $this->combo->update(['is_active' => false]);
    expect(Bundles::available($this->combo, 'pos'))->toBeFalse();
});

it('refuses a bundle that turned inactive, left its hours or sold out between cart and send', function () {
    $this->combo->update(['is_active' => false]);
    expect(fn () => bundleOrder([comboReq()]))->toThrow(ValidationException::class, 'not available');

    $this->combo->update(['is_active' => true, 'starts_at' => '13:00', 'ends_at' => '14:00']); // it is 12:00
    expect(fn () => bundleOrder([comboReq()]))->toThrow(ValidationException::class, 'not available');

    $this->combo->update(['starts_at' => null, 'ends_at' => null, 'show_qr' => false]);
    expect(fn () => OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'G', 'bundles' => [comboReq()]], null, (string) Str::uuid()))
        ->toThrow(ValidationException::class, 'not available'); // a guest; the cashier still sells it

    $this->colaItem->update(['is_available' => false]);
    expect(fn () => bundleOrder([comboReq(drink: 'cola')]))->toThrow(ValidationException::class, 'Combo: Cola is sold out');
    expect(OrderLine::count())->toBe(0);
});

it('marks a bundle sold out for a fixed item or a group with no option left, and archived items count', function () {
    expect(Bundles::soldOutIds())->toBe([]);
    $this->colaItem->update(['is_available' => false]);
    expect(Bundles::soldOutIds())->toBe([]); // tea is still there
    $this->icedTea->update(['archived_at' => now()]);
    expect(Bundles::soldOutIds())->toBe([$this->combo->id]);
    $this->icedTea->update(['archived_at' => null]);
    $this->bun->forceFill(['stock_qty' => 0])->save();
    expect(Bundles::soldOutIds())->toBe([$this->combo->id]);
});

it('sums the stock of bundle units and normal lines before checking', function () {
    $burgers = fn (int $n) => [['menu_item_id' => $this->burger->id, 'qty' => $n, 'choice_ids' => []]];

    // 6 + 5 burgers on 10 buns: each alone fits, together they do not.
    expect(fn () => bundleOrder([comboReq(qty: 6, drink: 'cola')], $burgers(5)))->toThrow(ValidationException::class, 'Not enough stock');
    expect(OrderLine::count())->toBe(0);

    $order = bundleOrder([comboReq(qty: 6, drink: 'cola')], $burgers(4));
    expect($order->status)->toBe('pending')->and(stockLeft($this->bun))->toBe(0.0)->and(stockLeft($this->cola))->toBe(4.0);
    expect(StockMovement::where('type', 'sale')->where('reference_type', (new OrderLine)->getMorphClass())->count())->toBe(3);
});

it('replays the same idempotency key to the same order', function () {
    $key = (string) Str::uuid();
    $first = bundleOrder([comboReq(qty: 2)], key: $key);
    $again = bundleOrder([comboReq(qty: 2)], key: $key);

    expect($again->id)->toBe($first->id)->and(OrderLine::count())->toBe(2)->and(stockLeft($this->bun))->toBe(8.0);
});

it('takes a bundle from a guest as a waiting QR order, deducting at accept', function () {
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Guest', 'bundles' => [comboReq(drink: 'cola')]], null, (string) Str::uuid());

    expect($order->status)->toBe('waiting')->and(stockLeft($this->bun))->toBe(10.0); // a waiting order holds no stock
    OrderService::accept($order, $this->kasir);
    expect(stockLeft($this->bun))->toBe(9.0);
});

it('needs lines or bundles', function () {
    expect(fn () => OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'B'], $this->kasir, (string) Str::uuid()))->toThrow(ValidationException::class);
    expect(fn () => OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'B', 'lines' => [], 'bundles' => []], $this->kasir, (string) Str::uuid()))->toThrow(ValidationException::class);
});

it('voids a whole bundle when one of its lines is voided, returning the stock', function () {
    $order = bundleOrder([comboReq(qty: 2)], [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]);
    $bundleLines = $order->lines->whereNotNull('bundle_group');
    $normal = $order->lines->whereNull('bundle_group')->first();
    expect(stockLeft($this->bun))->toBe(7.0);

    OrderService::voidLines($order, [$bundleLines->first()->id], 'Guest left', $this->kasir);

    expect(OrderLine::whereIn('id', $bundleLines->modelKeys())->whereNotNull('voided_at')->count())->toBe(2)
        ->and($normal->fresh()->voided_at)->toBeNull()->and($order->fresh()->status)->toBe('pending')
        ->and(stockLeft($this->bun))->toBe(9.0)->and(stockLeft($this->tea))->toBe(10.0);
});

it('refuses to void a bundle with any paid line, also after a split by units', function () {
    $order = bundleOrder([comboReq(qty: 3)]);
    [$a, $b] = [$order->lines[0], $order->lines[1]];
    PaymentService::pay($order->bill, [$a->id, $b->id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 3, 'units' => [$a->id => 1, $b->id => 1]]);

    // The unpaid rest is a line of its own, yet still the same group: the paid unit blocks the void.
    expect(fn () => OrderService::voidLines($order, [$a->id], 'Oops', $this->kasir))->toThrow(ValidationException::class, 'partly paid');
    expect(OrderLine::whereNotNull('voided_at')->count())->toBe(0);
});

it('voids no bundle after cooking and wastes a mistaken bundle whole', function () {
    $order = bundleOrder([comboReq()]);
    OrderService::advance($order, 'cooking', $this->kasir);

    expect(fn () => OrderService::voidLines($order, [$order->lines[0]->id], 'Late', $this->owner))->toThrow(ValidationException::class);
    OrderService::wasteMistake($order, [$order->lines[0]->id], 'Dropped / damaged', $this->kasir); // one line picked: the whole bundle goes
    expect(StockMovement::where('type', 'waste_void')->count())->toBe(2)
        ->and($order->lines()->whereNull('voided_at')->count())->toBe(0);
});

it('cancels a paid takeaway bundle as a whole', function () {
    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Budi', 'bundles' => [comboReq(qty: 2)]], $this->kasir, (string) Str::uuid());
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    PaymentService::cancelTakeaway($payment, 'Changed mind', $this->kasir, $this->owner, true);

    expect(OrderLine::whereNull('voided_at')->count())->toBe(0)->and(stockLeft($this->bun))->toBe(10.0);
});

it('lists sellable bundles with items, groups and options in a fixed number of queries', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = Bundles::sellable('pos');
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), $rows];
    };
    [$one, $rows] = $count();
    foreach (range(1, 4) as $n) {
        makeBundle(['name' => "B$n"]);
    }
    [$five, $rows5] = $count();

    expect($five)->toBe($one)->and($rows5)->toHaveCount(5)
        ->and($rows[0])->toMatchArray(['id' => $this->combo->id, 'name' => 'Combo', 'price' => 50000, 'sold_out' => false])
        ->and($rows[0]['items'][0])->toMatchArray(['menu_item_id' => $this->burger->id, 'qty' => 1])
        ->and($rows[0]['groups'][0]['options'])->toHaveCount(2)->and($rows[0]['groups'][0]['options'][1])->toMatchArray(['upcharge' => 3000, 'sold_out' => false]);

    $this->combo->update(['show_pos' => false]);
    expect(Bundles::sellable('pos'))->toHaveCount(4);
});

function bundleForm(array $over = []): array
{
    return $over + ['name' => 'Breakfast', 'price' => 40000, 'days' => [1, 2, 3], 'show_pos' => true, 'show_qr' => true, 'is_active' => true,
        'items' => [['menu_item_id' => test()->burger->id, 'qty' => 1]],
        'groups' => [['name' => 'Drink', 'pick' => 1, 'options' => [['menu_item_id' => test()->colaItem->id, 'upcharge' => 0], ['menu_item_id' => test()->icedTea->id, 'upcharge' => 2000]]]]];
}

it('creates, updates, toggles and deletes bundles for master.bundles only', function () {
    $this->actingAs($this->kasir)->post('/bundles', bundleForm())->assertForbidden();
    $this->actingAs($this->kasir)->put("/bundles/{$this->combo->id}", bundleForm())->assertForbidden();
    $this->actingAs($this->kasir)->post("/bundles/{$this->combo->id}/toggle")->assertForbidden();
    $this->actingAs($this->kasir)->delete("/bundles/{$this->combo->id}")->assertForbidden();
    expect($this->combo->fresh())->not->toBeNull()->name->toBe('Combo');

    $this->actingAs($this->owner)->post('/bundles', bundleForm())->assertSessionHasNoErrors();
    $b = Bundle::firstWhere('name', 'Breakfast');
    expect($b->items)->toHaveCount(1)->and($b->groups->first()->options)->toHaveCount(2)->and(AuditLog::where('action', 'bundle.saved')->count())->toBe(1);

    $this->actingAs($this->owner)->put("/bundles/{$b->id}", bundleForm(['price' => 45000, 'starts_at' => '07:00', 'ends_at' => '10:00', 'groups' => []]))->assertSessionHasNoErrors();
    expect($b->fresh())->price->toBe(45000)->and($b->groups()->count())->toBe(0)->and($b->fresh()->starts_at)->toStartWith('07:00');

    $this->actingAs($this->owner)->post("/bundles/{$b->id}/toggle");
    expect($b->fresh()->is_active)->toBeFalse();

    $this->actingAs($this->owner)->delete("/bundles/{$b->id}");
    expect(Bundle::find($b->id))->toBeNull();
});

it('ignores a sent menu banner flag', function () {
    $this->actingAs($this->owner)->post('/bundles', bundleForm(['show_banner' => true]))->assertSessionHasNoErrors();
    expect(Bundle::firstWhere('name', 'Breakfast')->show_banner)->toBeFalse();
});

it('validates the bundle form', function () {
    $post = fn (array $over) => $this->actingAs($this->owner)->post('/bundles', bundleForm($over));

    $post(['items' => [], 'groups' => []])->assertSessionHasErrors('items');
    $post(['starts_at' => '07:00'])->assertSessionHasErrors('ends_at');
    $post(['days' => []])->assertSessionHasErrors('days');
    $post(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'])->assertSessionHasErrors('ends_on');
    $post(['items' => [['menu_item_id' => $this->burger->id, 'qty' => 0]]])->assertSessionHasErrors('items.0.qty');
    $this->burger->update(['archived_at' => now()]);
    $post([])->assertSessionHasErrors('items.0.menu_item_id');
    expect(Bundle::count())->toBe(1);
});

it('deactivates instead of deleting a bundle that was ordered', function () {
    bundleOrder([comboReq()]);
    $this->actingAs($this->owner)->delete("/bundles/{$this->combo->id}");

    expect($this->combo->fresh())->is_active->toBeFalse()->and(Bundles::listing()[0]['referenced'])->toBeTrue();
});

it('never goes below zero when a negative option delta outweighs the price', function () {
    $size = $this->burger->optionGroups()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1, 'sort' => 0]);
    $deal = $size->choices()->create(['name' => 'Voucher', 'price_delta' => -90000, 'sort' => 0, 'is_active' => true]);
    $req = comboReq();
    $req['picks']['choices'] = [$this->combo->items->first()->id => [$deal->id]];
    $order = bundleOrder([$req]);

    expect($order->lines->pluck('unit_price')->min())->toBeGreaterThanOrEqual(0)->and($order->lines->sum('unit_price'))->toBe(0)
        ->and(array_sum(Bundles::shares(max(0, -5000), [10000, 12000])))->toBe(0);
});

it('puts the bundle note on the first unit that takes notes, or refuses it', function () {
    $this->icedTea->update(['allow_notes' => true]); // the burger (first unit) does not
    $order = bundleOrder([comboReq(over: ['note' => 'no ice'])]);
    expect($order->lines->firstWhere('menu_item_id', $this->icedTea->id)->note)->toBe('no ice')->and($order->lines->whereNotNull('note'))->toHaveCount(1);

    $this->icedTea->update(['allow_notes' => false]);
    expect(fn () => bundleOrder([comboReq(over: ['note' => 'no ice'])]))->toThrow(ValidationException::class, 'note');
    expect(bundleOrder([comboReq()])->lines->whereNotNull('note'))->toHaveCount(0); // no note, nothing to refuse
});

it('answers 422, never 500, to malformed picks on the public QR endpoint', function (array $picks) {
    alwaysOpen();
    $res = $this->postJson("/t/{$this->table->qr_token}/orders", ['idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Budi', 'bundles' => [['bundle_id' => $this->combo->id, 'qty' => 1, 'picks' => $picks]]]);

    $res->assertStatus(422);
    expect(OrderLine::count())->toBe(0);
})->with(fn () => [
    'groups a string' => [['groups' => 'x']],
    'group entries a scalar' => [['groups' => [1 => 5]]],
    'entry a scalar' => [['groups' => [1 => [5]]]],
    'choice_ids a string' => [['groups' => [1 => [['option_id' => 1, 'choice_ids' => '5']]]]],
    'choice id not an integer' => [['groups' => [1 => [['option_id' => 1, 'choice_ids' => [[1]]]]]]],
    'option_id an array' => [['groups' => [1 => [['option_id' => [1, 2]]]]]],
    'option_id missing' => [['groups' => [1 => [['choice_ids' => []]]]]],
    'choices a string' => [['choices' => 'x']],
    'choices entries a scalar' => [['choices' => [1 => 5]]],
    'choices ids an array' => [['choices' => [1 => [[1]]]]],
]);

it('refuses a bad bundle request with an error on that bundle', function () {
    $e = null;
    try {
        bundleOrder([comboReq(), comboReq(over: ['picks' => ['groups' => []]])]);
    } catch (ValidationException $e) {
    }

    expect(array_keys($e->errors()))->each->toStartWith('bundles');
});

it('stores the days of a multipart save as integers', function () {
    $this->actingAs($this->owner)->post('/bundles', bundleForm(['days' => ['2', '1']]))->assertSessionHasNoErrors();

    expect(DB::table('bundles')->where('name', 'Breakfast')->value('days'))->toBe('[2, 1]');
});

it('counts the units of a fixed item when judging sold out', function () {
    $b = makeBundle(['name' => 'Double'], false);
    $b->items()->create(['menu_item_id' => $this->burger->id, 'qty' => 2]);
    $this->bun->forceFill(['stock_qty' => 1])->save();

    expect(Bundles::soldOutIds())->toBe([$b->id]); // the combo needs 1 bun, the double 2
    $this->bun->forceFill(['stock_qty' => 2])->save();
    expect(Bundles::soldOutIds())->toBe([]);
});

it('counts a voided bundle once towards the voids limit', function () {
    Setting::put('notify_voids_per_shift', 1);
    $order = bundleOrder([comboReq()]);
    OrderService::voidLines($order, [$order->lines[0]->id], 'Mistake', $this->kasir); // 2 lines, 1 bundle
    expect(DB::table('notifications')->where('event', 'many_voids')->count())->toBe(0);

    $second = bundleOrder([comboReq()]);
    OrderService::voidLines($second, [$second->lines[0]->id], 'Mistake', $this->kasir);
    expect(DB::table('notifications')->where('event', 'many_voids')->count())->toBeGreaterThan(0);
});

it('opens the Menu List for either permission, each with only its own list', function () {
    $with = fn (string ...$p) => tap(User::factory()->create(), fn ($u) => $u->givePermissionTo($p));

    $this->actingAs($with('master.bundles'))->get('/menu')->assertOk()->assertInertia(fn ($p) => $p->component('menu/index')
        ->where('items', null)->where('ingredients', [])->where('bundles.0.name', 'Combo')
        ->where('catalog.0', ['id' => $this->burger->id, 'name' => 'Burger', 'price' => 35000, 'menu_category_id' => $this->burger->menu_category_id, 'archived' => false, 'cost' => 0, 'option_cost' => [0, 0]]));
    $this->actingAs($with('master.menu'))->get('/menu')->assertOk()->assertInertia(fn ($p) => $p->has('items', 3)->where('bundles', null)->where('catalog', []));
    $this->actingAs($this->owner)->get('/menu')->assertOk()->assertInertia(fn ($p) => $p->has('items', 3)->has('bundles', 1)->has('catalog', 3));
    $this->actingAs($this->kasir)->get('/menu')->assertForbidden();

    $titles = fn (User $u) => collect($this->actingAs($u)->get('/dashboard')->inertiaProps('nav'))->pluck('children')->filter()->flatten(1)->pluck('title');
    expect($titles($with('master.bundles')))->toContain('Menu List')->and($titles($this->kasir))->not->toContain('Menu List');
    $this->actingAs($with('master.bundles'))->post('/menu', [])->assertForbidden(); // the items stay with master.menu
});

it('offers only what can be sold now on the POS and on the QR menu', function () {
    makeBundle(['name' => 'QR only', 'show_pos' => false]);
    makeBundle(['name' => 'Weekend', 'days' => [6, 7]]);

    expect(collect($this->actingAs($this->kasir)->get('/pos')->inertiaProps('bundles'))->pluck('name')->all())->toBe(['Combo'])
        ->and(collect($this->get("/t/{$this->table->qr_token}")->inertiaProps('bundles'))->pluck('name')->all())->toBe(['Combo', 'QR only']);
});

it('tells every screen which bundle a line belongs to', function () {
    $guest = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Rina', 'device_id' => 'rina-phone', 'bundles' => [comboReq()]], null, (string) Str::uuid());
    $tag = $guest->lines[0]->only('bundle_group', 'bundle_name', 'bundle_units');
    expect($tag)->toMatchArray(['bundle_name' => 'Combo', 'bundle_units' => 2])->and($tag['bundle_group'])->not->toBeNull();
    $has = fn (?array $line) => expect($line)->toMatchArray($tag);

    $has($this->withCookie('maple_guest_device', 'rina-phone')->get("/t/{$this->table->qr_token}/orders/{$guest->id}")->inertiaProps('order.lines.0'));
    $has($this->actingAs($this->kasir)->get('/pos')->inertiaProps('incoming.0.lines.0'));
    OrderService::accept($guest, $this->kasir);
    $has($this->withCookie('maple_guest_device', 'rina-phone')->get("/t/{$this->table->qr_token}")->inertiaProps('my_orders.0.lines.0')); // was the table bill, now "My orders"
    $has($this->actingAs($this->owner)->get('/pos')->inertiaProps('open_bills.0.orders.0.lines.0'));
    $has($this->get('/kitchen')->inertiaProps('orders.0.lines.0'));
    $has($this->get('/orders')->inertiaProps('orders.data.0.detail.lines.0'));
    $has($this->get('/orders')->inertiaProps('orders.data.0.detail.actions.void.lines.0'));
    $payment = PaymentService::pay($guest->bill, $guest->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    $has($this->get("/payments/{$payment->id}/receipt")->inertiaProps('receipt.lines.0'));
});

it('does not offer to void the open rest of a partly paid bundle', function () {
    $order = bundleOrder([comboReq()], [['menu_item_id' => $this->colaItem->id, 'qty' => 1]]);
    $lines = $order->lines()->whereNotNull('bundle_group')->get();
    PaymentService::pay($order->bill, [$lines[0]->id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2]);

    expect(collect($this->actingAs($this->owner)->get('/orders')->inertiaProps('orders.data.0.detail.actions.void.lines'))->pluck('name')->all())->toBe(['Cola']);
});

it('reports bundle sales beside the items inside, also when the bill is split', function () {
    $order = bundleOrder([comboReq(qty: 3)]); // 3 × 53.000
    [$a, $b] = $order->lines->all();
    PaymentService::pay($order->bill, [$a->id, $b->id], [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 1, 'parts' => 2, 'units' => [$a->id => 1, $b->id => 1]]);
    $report = fn () => $this->actingAs($this->owner)->get('/reports/sales')->inertiaProps();
    expect($report()['bundles'][0])->toMatchArray(['name' => 'Combo', 'qty' => 1, 'revenue' => 53000]);

    PaymentService::pay($order->bill->fresh(), $order->lines()->whereNull('payment_id')->pluck('id')->all(), [], null, 500000, (string) Str::uuid(), $this->kasir, ['guest' => 2, 'parts' => 2]);
    expect($report()['bundles'])->toHaveCount(1)
        ->and($report()['bundles'][0])->toMatchArray(['name' => 'Combo', 'qty' => 3, 'revenue' => 159000])
        ->and(collect($report()['top_items']['qty'])->pluck('qty', 'name')->all())->toBe(['Burger' => 3, 'Iced Tea' => 3]);
    expect($this->get('/reports/sales/export')->streamedContent())->toContain("Bundles\n")->toContain('Combo,3,159000');
});

it('refuses a bundle without choices that was saved between cart and send, also when only the price changed', function () {
    $b = makeBundle(['name' => 'Plain'], false);
    $b->items()->create(['menu_item_id' => $this->burger->id, 'qty' => 1]);
    $req = ['bundle_id' => $b->id, 'qty' => 1, 'picks' => ['groups' => [], 'choices' => fixedPicks($b)]];
    $save = fn (array $over) => $this->actingAs($this->owner)->put("/bundles/{$b->id}", bundleForm(['name' => 'Plain', 'days' => [1, 2, 3, 4, 5, 6, 7], 'groups' => [], 'items' => [['menu_item_id' => $this->burger->id, 'qty' => 1]], ...$over]))->assertSessionHasNoErrors();
    $refused = function (array $r) {
        $errors = [];
        try {
            bundleOrder([comboReq(), $r]);
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        expect($errors['bundles.1'] ?? null)->toBe(['Plain has changed'])->and(OrderLine::count())->toBe(0);
    };

    $save(['price' => 60000]); // only the price
    $refused($req);
    $fresh = ['picks' => ['choices' => fixedPicks($b)]] + $req;
    $save(['price' => 60000, 'items' => [['menu_item_id' => $this->colaItem->id, 'qty' => 1]]]);
    $refused($fresh);
    $refused(['picks' => []] + $req); // a fixed item left out

    expect(bundleOrder([['picks' => ['choices' => fixedPicks($b)]] + $req])->lines->sum('unit_price'))->toBe(60000);
});

it('names the bundle when an item inside is sold out at send time', function () {
    $this->burger->update(['is_available' => false]);
    try {
        bundleOrder([comboReq()]);
        $errors = [];
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toBe(['bundles.0' => ['Combo: Burger is sold out']]);
});

it('looks for bundles in order history for the Menu List only', function () {
    expect(Bundles::sellable('pos')[0])->not->toHaveKey('referenced')->and(Bundles::listing()[0]['referenced'])->toBeFalse();
});

it('copies the takeaway flag of a bundle to all its units, and a toggle takes the whole bundle', function () {
    $order = bundleOrder([comboReq(over: ['takeaway' => true])]);

    expect($order->lines->count())->toBeGreaterThan(1)->and($order->lines->every->takeaway)->toBeTrue();
    OrderService::setTakeaway($order, [$order->lines[0]->id], false, $this->kasir);
    expect($order->lines()->where('takeaway', true)->exists())->toBeFalse();
});

/** Game Night for 2 at 99.000: a pizza and fries, pick 2 drinks; the pizza takes an optional Extra cheese (+5.000) made of one cheese. */
function cheesyGameNight(): array
{
    $t = test();
    $cheese = stocked('Cheese', 10);
    $cheese->forceFill(['avg_cost' => 2000])->save();
    $dough = stocked('Dough', 10);
    $dough->forceFill(['avg_cost' => 6000])->save();
    $pizza = dish('Margherita Pizza', [$dough->id => 1]);
    $fries = dish('French Fries', [$t->bun->id => 1]);
    $extra = $pizza->optionGroups()->create(['name' => 'Extras', 'min_select' => 0, 'max_select' => 2, 'sort' => 0])
        ->choices()->create(['name' => 'Extra cheese', 'price_delta' => 5000, 'sort' => 0, 'is_active' => true]);
    $extra->recipeLines()->create(['ingredient_id' => $cheese->id, 'base_qty' => 1]);
    $b = Bundle::create(['name' => 'Game Night for 2', 'price' => 99000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $fixed = $b->items()->create(['menu_item_id' => $pizza->id, 'qty' => 1]);
    $b->items()->create(['menu_item_id' => $fries->id, 'qty' => 1]);
    $g = $b->groups()->create(['name' => 'Drinks', 'pick' => 2, 'sort' => 0]);
    $o = $g->options()->create(['menu_item_id' => $t->colaItem->id, 'upcharge' => 0, 'sort' => 0]);
    $req = ['bundle_id' => $b->id, 'qty' => 1, 'picks' => ['groups' => [$g->id => [['option_id' => $o->id], ['option_id' => $o->id]]], 'choices' => fixedPicks($b->fresh())]];
    $req['picks']['choices'][$fixed->id] = [$extra->id];

    return [$b->fresh(), $req, $pizza, $extra, $cheese];
}

it('adds an optional extra inside a bundle', function () {
    [$b, $req, $pizza, $extra, $cheese] = cheesyGameNight();
    expect(collect(Bundles::sellable('pos'))->firstWhere('id', $b->id)['items'][0]['option_groups'][0]['choices'][0])->toMatchArray(['name' => 'Extra cheese', 'price_delta' => 5000, 'disabled' => false]);

    $order = bundleOrder([$req]);
    $line = $order->lines->firstWhere('menu_item_id', $pizza->id);

    expect($order->lines->sum('unit_price'))->toBe(99000 + 5000)
        ->and($line->choice_ids)->toBe([$extra->id])
        ->and($line->options)->toEqual([['group' => 'Extras', 'choice' => 'Extra cheese', 'delta' => 5000]])
        ->and($line->unit_cost)->toBe(6000 + 2000)
        ->and(stockLeft($cheese))->toBe(9.0);
    // The kitchen ticket and the receipt read the line's options.
    expect(collect($this->actingAs($this->owner)->get('/kitchen')->inertiaProps('orders.0.lines'))->firstWhere('name', 'Margherita Pizza')['options'])->toContain('Extra cheese');
    $payment = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    expect(json_encode($this->get("/payments/{$payment->id}/receipt")->inertiaProps('receipt.lines')))->toContain('Extra cheese')
        ->and($payment->fresh()->subtotal)->toBe(104000);
    $history = collect($this->actingAs($this->owner)->get('/orders')->inertiaProps('orders.data.0.detail.lines'))->firstWhere('name', 'Margherita Pizza');
    expect(json_encode($history))->toContain('Extra cheese');
});

it('disables and refuses a bundle extra whose ingredient is out of stock', function () {
    [$b, $req, , $extra, $cheese] = cheesyGameNight();
    $cheese->forceFill(['stock_qty' => 0])->save();

    expect(collect(Bundles::sellable('qr'))->firstWhere('id', $b->id)['items'][0]['option_groups'][0]['choices'][0]['disabled'])->toBeTrue();
    alwaysOpen();
    $this->postJson("/t/{$this->table->qr_token}/orders", ['idempotency_key' => (string) Str::uuid(), 'guest_name' => 'Rina', 'bundles' => [$req]])
        ->assertStatus(422)->assertJsonPath('errors', ['bundles.0' => ['Game Night for 2: Extra cheese is not available']]);
    $this->actingAs($this->kasir)->postJson('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'bundles' => [$req]])->assertStatus(422);
    expect(OrderLine::count())->toBe(0);
    $extra->update(['is_active' => false]);
    $cheese->forceFill(['stock_qty' => 10])->save();
    expect(fn () => bundleOrder([$req]))->toThrow(ValidationException::class, 'Extra cheese is not available');
});

it('adds an extra to one of two identical picks, priced and deducted once', function () {
    [$b, $req] = cheesyGameNight();
    $lemon = stocked('Lemon', 10);
    $slice = $this->colaItem->optionGroups()->create(['name' => 'Add-ons', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Lemon slice', 'price_delta' => 2000, 'sort' => 0, 'is_active' => true]);
    $slice->recipeLines()->create(['ingredient_id' => $lemon->id, 'base_qty' => 1]);
    $group = $b->groups->first();
    $req['picks']['choices'] = fixedPicks($b); // no cheese this time
    $req['picks']['groups'][$group->id][0]['choice_ids'] = [$slice->id];

    $order = bundleOrder([$req]);
    $colas = $order->lines->where('menu_item_id', $this->colaItem->id)->values();

    expect($order->lines->sum('unit_price'))->toBe(99000 + 2000)
        ->and($colas)->toHaveCount(2)
        ->and($colas->pluck('choice_ids')->all())->toEqualCanonicalizing([[$slice->id], []])
        ->and(stockLeft($lemon))->toBe(9.0)
        ->and(stockLeft($this->cola))->toBe(8.0);
});
