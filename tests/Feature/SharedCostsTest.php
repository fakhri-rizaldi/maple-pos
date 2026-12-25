<?php

use App\Models\Ingredient;
use App\Models\Order;
use App\Models\SharedReplacement;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\Unit;
use App\Models\User;
use App\Services\Availability;
use App\Services\LineCost;
use App\Services\OrderService;
use App\Services\SharedCosts;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->user = fn (string $role) => tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
    $this->dapur = ($this->user)('Dapur');
    $this->owner = ($this->user)('Owner');
    $this->oil = Ingredient::create(['name' => 'Frying oil', 'base_unit_id' => Unit::where('symbol', 'ml')->value('id'), 'yield_pct' => 100, 'shared_batch_qty' => 5000]);
    $this->oil->forceFill(['stock_qty' => 100000, 'avg_cost' => 20])->save();
    $this->fries = dish('Fries', []);
    $this->oil->sharedMenuItems()->attach($this->fries->id);
    Carbon::setTestNow('2026-12-10 08:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** One more completed cycle: 8 hours long, with the given sold orders in it (starts a first replacement when none is live). */
function cycle(array $lines, ?Closure $between = null): void
{
    SharedReplacement::whereNull('undone_at')->exists() || SharedCosts::replace(test()->oil, test()->dapur);
    Carbon::setTestNow(now()->addHours(2));
    $between && $between();
    foreach ($lines as $qty) {
        soldOrder(now()->toDateTimeString(), [test()->fries->id => $qty]);
    }
    Carbon::setTestNow(now()->addHours(6));
    SharedCosts::replace(test()->oil, test()->dapur);
}

it('replaces: batch out of stock at average cost, snapshot on the row', function () {
    $r = SharedCosts::replace($this->oil, $this->dapur);

    $m = StockMovement::where('type', 'shared_replace')->sole();
    expect($m->qty_change)->toBe(-5000.0)->and($m->unit_cost)->toBe(20.0)->and($this->oil->fresh()->stock_qty)->toBe(95000.0)
        ->and($r->unit_cost)->toBe(100000)->and($r->batch_qty)->toBe(5000.0)->and($r->stock_movement_id)->toBe($m->id);
});

it('replaces even when stock falls below zero and warns; a non-shared ingredient is refused', function () {
    $this->oil->forceFill(['stock_qty' => 4000])->save();
    $this->actingAs($this->dapur)->post('/shared-replacements', ['ingredient_id' => $this->oil->id])->assertRedirect();

    expect($this->oil->fresh()->stock_qty)->toBe(-1000.0)->and(session('inertia.flash_data.toast'))
        ->toBe(['type' => 'warning', 'message' => 'Stock for Frying oil is now below zero. Record the purchase in Goods receipts.']);
    $plain = stocked('Salt', 10);
    expect(fn () => SharedCosts::replace($plain, $this->dapur))->toThrow(ValidationException::class);
});

it('lets the Owner remove the latest replacement: completed cycles stay, stock comes back once', function () {
    cycle([10]);
    cycle([20]);
    $third = SharedReplacement::latest('id')->first();
    Carbon::setTestNow(now()->addMinutes(11));
    $this->actingAs($this->owner)->get('/operating-costs/shared')->assertInertia(fn (Assert $p) => $p->where('ingredients.0.current.id', $third->id));
    $this->actingAs($this->owner)->delete("/shared-replacements/{$third->id}")->assertRedirect();
    $this->actingAs($this->owner)->delete("/shared-replacements/{$third->id}")->assertRedirect();

    expect($this->oil->fresh()->stock_qty)->toBe(100000.0 - 10000)->and(SharedCosts::cycles($this->oil))->toHaveCount(1)
        ->and(SharedCosts::current($this->oil)['id'])->not->toBe($third->id);
});

it('builds a cycle with portions, cost and per portion; voided, refunded and unlinked lines stay out', function () {
    cycle([10, 5], function () {
        $void = soldOrder(now()->toDateTimeString(), [$this->fries->id => 3]);
        DB::table('order_lines')->where('order_id', $void)->update(['voided_at' => now()]);
        soldOrder(now()->toDateTimeString(), [$this->fries->id => 4], refunded: true);
        soldOrder(now()->toDateTimeString(), [dish('Tea', [])->id => 9]);
    });

    $c = SharedCosts::cycles($this->oil)->sole();
    expect($c['portions'])->toBe(15)->and($c['cost'])->toBe(100000)->and($c['per_portion'])->toBe(6666)->and($c['by'])->toBe($this->dapur->name);
});

it('counts a bundle component line like any other', function () {
    cycle([2], function () {
        $o = soldOrder(now()->toDateTimeString(), [$this->fries->id => 1]);
        DB::table('order_lines')->where('order_id', $o)->update(['bundle_name' => 'Combo', 'bundle_group' => (string) Str::uuid()]);
    });

    expect(SharedCosts::cycles($this->oil)->sole()['portions'])->toBe(3);
});

it('undo restores stock once and merges the cycles; a second undo does nothing', function () {
    $r = SharedCosts::replace($this->oil, $this->dapur);
    SharedCosts::undo($r, $this->dapur);
    SharedCosts::undo($r->fresh(), $this->dapur);

    expect($this->oil->fresh()->stock_qty)->toBe(100000.0)->and(StockMovement::where('type', 'shared_replace')->count())->toBe(2)
        ->and($r->fresh()->undone_at)->not->toBeNull();
    SharedCosts::replace($this->oil, $this->dapur);
    expect(SharedCosts::cycles($this->oil))->toBeEmpty();
});

it('undo after 10 minutes: Dapur 403, Owner ok; another Dapur user 403 even inside the window', function () {
    $r = SharedCosts::replace($this->oil, $this->dapur);
    $this->actingAs(($this->user)('Dapur'))->post("/shared-replacements/{$r->id}/undo")->assertForbidden();
    Carbon::setTestNow(now()->addMinutes(11));
    $this->actingAs($this->dapur)->post("/shared-replacements/{$r->id}/undo")->assertForbidden();
    $this->actingAs($this->owner)->post("/shared-replacements/{$r->id}/undo")->assertRedirect();

    expect($r->fresh()->undone_at)->not->toBeNull();
});

it('Dapur replaces over HTTP and the toast data is flashed; Kasir cannot', function () {
    $this->actingAs($this->dapur)->post('/shared-replacements', ['ingredient_id' => $this->oil->id])->assertRedirect();
    expect(session('inertia.flash_data.replacement.name'))->toBe('Frying oil');
    $this->actingAs(($this->user)('Kasir'))->post('/shared-replacements', ['ingredient_id' => $this->oil->id])->assertForbidden();
    expect(SharedReplacement::count())->toBe(1);
});

it('gives the kitchen its shared ingredients', function () {
    $this->actingAs($this->dapur)->get('/kitchen')->assertInertia(fn (Assert $p) => $p->where('shared.0.name', 'Frying oil'));
});

it('shows the cycle history to the Owner only', function () {
    cycle([4]);
    $this->actingAs($this->owner)->get('/operating-costs/shared')->assertInertia(fn (Assert $p) => $p->component('costs/shared')->where('ingredients.0.cycles.0.portions', 4)->where('ingredients.0.per_portion', ['amount' => 25000, 'cycles' => 1]));
    $this->actingAs($this->dapur)->get('/operating-costs/shared')->assertForbidden();
});

it('averages the last three cycles and ignores zero-portion ones', function () {
    expect(SharedCosts::perPortion($this->oil))->toBe(['amount' => 0, 'cycles' => 0]);
    cycle([10]); // 10000 each
    expect(SharedCosts::perPortion($this->oil))->toBe(['amount' => 10000, 'cycles' => 1]);
    cycle([20]); // 5000
    expect(SharedCosts::perPortion($this->oil))->toBe(['amount' => 7500, 'cycles' => 2]);
    cycle([]); // zero portions: not counted
    cycle([50]); // 2000
    cycle([100]); // 1000
    // last three with sales: 5000, 2000, 1000
    expect(SharedCosts::perPortion($this->oil))->toBe(['amount' => 2667, 'cycles' => 3]);
});

it('flags a cycle much shorter than the others as early', function () {
    cycle([1]);
    cycle([1]);
    Carbon::setTestNow(now()->addHour()); // a 1 hour cycle against 8 hour ones
    SharedCosts::replace($this->oil, $this->dapur);

    $early = SharedCosts::cycles($this->oil)->pluck('early')->all();
    expect($early)->toBe([true, false, false]);
});

it('lets a shared ingredient be used per portion and deducts both ways', function () {
    $ml = Unit::where('symbol', 'ml')->value('id');
    $this->oil->forceFill(['stock_qty' => 25000])->save();
    $nasi = dish('Nasi Goreng', []);

    $this->actingAs($this->owner)->put("/menu/{$nasi->id}", [
        'menu_category_id' => $nasi->menu_category_id, 'name' => 'Nasi Goreng', 'price' => 35000, 'is_available' => true, 'show_in_qr' => true, 'allow_notes' => false,
        'recipe' => [['ingredient_id' => $this->oil->id, 'qty' => 15, 'unit_id' => $ml]],
    ])->assertSessionHasNoErrors();
    expect(LineCost::of($nasi->fresh(), []))->toBe(15 * 20);

    openShift($this->owner);
    OrderService::place(['type' => 'dine_in', 'table_id' => Table::create(['name' => 'T1', 'area' => 'Indoor', 'seats' => 2])->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $nasi->id, 'qty' => 40, 'choice_ids' => []]]], $this->owner, (string) Str::uuid());
    expect($this->oil->fresh()->stock_qty)->toBe(24400.0);

    SharedCosts::replace($this->oil, $this->dapur);
    expect($this->oil->fresh()->stock_qty)->toBe(19400.0);

    // Voiding before the kitchen starts gives the per-portion amount back.
    $order = Order::sole();
    OrderService::voidLines($order, [$order->lines()->value('id')], 'Guest left', $this->owner);
    expect($this->oil->fresh()->stock_qty)->toBe(20000.0);

    $this->oil->forceFill(['stock_qty' => 10])->save();
    expect(Availability::soldOutItemIds())->toContain($nasi->id)->not->toContain($this->fries->id);
});
