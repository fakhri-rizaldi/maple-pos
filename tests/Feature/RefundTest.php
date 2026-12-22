<?php

use App\Events\OrderUpdated;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo('pos.approve_refund')));
    $this->shift = ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->bun = stocked('Bun', 20);
    $this->burger = tap(dish('Cheese Burger', [$this->bun->id => 1]))->update(['price' => 35000]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
});

/** 2 × burger + 1 × orange takeaway, paid: 95.000 + 10% tax = Rp 104.500. */
function paidTakeaway(string $type = 'takeaway'): Payment
{
    $order = OrderService::place([
        'type' => $type, 'table_id' => $type === 'dine_in' ? Table::create(['name' => 'T9', 'area' => 'Main', 'seats' => 2])->id : null, 'guest_name' => 'Sari',
        'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []], ['menu_item_id' => test()->orange->id, 'qty' => 1, 'choice_ids' => []]],
    ], test()->kasir, (string) Str::uuid());

    return PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 110000, (string) Str::uuid(), test()->kasir);
}

function refundPost(Payment $p, array $over = [], ?User $as = null)
{
    return test()->actingAs($as ?? test()->kasir)->postJson("/payments/{$p->id}/refund", [
        'reason' => 'Guest changed their mind',
        'approver_username' => test()->manager->username,
        'approver_pin' => '123456',
        ...$over,
    ]);
}

it('cancels a paid takeaway while pending with an approver PIN and returns stock', function () {
    $p = paidTakeaway();
    expect($p->total)->toBe(104500)->and((float) $this->bun->fresh()->stock_qty)->toBe(18.0);
    Event::fake([OrderUpdated::class]);

    refundPost($p)->assertRedirect();

    $p->refresh();
    expect($p->refunded_at)->not->toBeNull()
        ->and($p->only('refund_shift_id', 'refunded_by', 'refund_approved_by', 'refund_reason'))
        ->toBe(['refund_shift_id' => $this->shift->id, 'refunded_by' => $this->kasir->id, 'refund_approved_by' => $this->manager->id, 'refund_reason' => 'Guest changed their mind'])
        ->and($p->bill->fresh()->status)->toBe('cancelled')
        ->and($p->lines()->whereNull('voided_at')->count())->toBe(0)
        ->and($p->bill->orders()->first()->status)->toBe('voided')
        ->and((float) $this->bun->fresh()->stock_qty)->toBe(20.0)
        ->and(StockMovement::where('type', 'return_void')->count())->toBe(1)
        ->and(AuditLog::where('action', 'payment.refunded')->sole()->data)->toMatchArray(['total' => 104500, 'approved_by' => $this->manager->id]);
    // The TV drops the pickup number: the queue copy goes out with the order voided.
    Event::assertDispatched(OrderUpdated::class, fn ($e) => $e->forQueue && $e->order->status === 'voided' && $e->order->bill->pickup_number === 'T-001');
});

it('refuses a second refund of the same payment and writes nothing', function () {
    $p = paidTakeaway();
    refundPost($p)->assertRedirect();
    $state = [AuditLog::count(), StockMovement::count(), Payment::sole()->refunded_at->toIso8601String()];

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['payment' => 'Already refunded']);

    expect([AuditLog::count(), StockMovement::count(), Payment::sole()->refunded_at->toIso8601String()])->toBe($state)
        ->and((float) $this->bun->fresh()->stock_qty)->toBe(20.0);
});

it('refuses to cancel once the kitchen started cooking', function () {
    $p = paidTakeaway();
    OrderService::advance($p->bill->orders()->first(), 'cooking', $this->kasir);

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['order' => 'The kitchen already started this order']);

    expect($p->fresh()->refunded_at)->toBeNull()->and($p->bill->fresh()->status)->toBe('paid')
        ->and((float) $this->bun->fresh()->stock_qty)->toBe(18.0);
});

it('lowers expected cash by the refund', function () {
    $p = paidTakeaway();
    expect(ShiftService::expectedCash($this->shift))->toBe(104500);

    refundPost($p)->assertRedirect();
    expect(ShiftService::expectedCash($this->shift))->toBe(0);

    // A refund of a payment taken in an earlier shift comes out of the drawer open now.
    $p2 = paidTakeaway();
    ShiftService::close($this->shift, $this->kasir, 104500, null);
    $next = ShiftService::open($this->kasir, 200000, (string) Str::uuid());
    refundPost($p2)->assertRedirect();

    expect($p2->fresh()->refund_shift_id)->toBe($next->id)
        ->and(ShiftService::expectedCash($next))->toBe(200000 - 104500)
        ->and($this->shift->fresh()->expected_cash)->toBe(104500);
});

it('needs an open shift', function () {
    $p = paidTakeaway();
    ShiftService::close($this->shift, $this->kasir, 104500, null);

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['shift' => 'Open a shift first']);
    expect($p->fresh()->refunded_at)->toBeNull();
});

it('refuses a refund approver who still has a temporary PIN', function () {
    $p = paidTakeaway();
    $this->manager->forceFill(['must_change_pin' => true])->save();

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors('approver_pin');
    expect($p->fresh()->refunded_at)->toBeNull();

    $this->manager->forceFill(['must_change_pin' => false])->save();
    refundPost($p)->assertRedirect();
});

it('needs a correct PIN from a user who can approve refunds', function () {
    $p = paidTakeaway();

    refundPost($p, ['approver_pin' => '000000'])->assertStatus(422)->assertJsonValidationErrors(['approver_pin' => 'Approver PIN is incorrect.']);
    // The approver field has its own budget: it never counts toward (or locks) the approver's sign-in.
    expect($this->manager->fresh()->failed_pin_attempts)->toBe(0)->and($p->fresh()->refunded_at)->toBeNull();

    refundPost($p, ['approver_username' => $this->kasir->username])->assertForbidden();
    refundPost($p, [], User::factory()->create())->assertForbidden(); // no pos.order
    expect($p->fresh()->refunded_at)->toBeNull()->and(AuditLog::where('action', 'payment.refunded')->count())->toBe(0);

    // The service checks the approver too.
    expect(fn () => PaymentService::cancelTakeaway($p, 'x', $this->kasir, $this->kasir, true))->toThrow(AuthorizationException::class);
});

it('cancels only a takeaway', function () {
    $p = paidTakeaway('dine_in');

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['payment' => 'Only a paid takeaway can be cancelled']);
    expect($p->fresh()->refunded_at)->toBeNull()->and(Bill::sole()->status)->toBe('paid');
});

/** A takeaway paid by QRIS: 104.500 in QRIS sales, none in the drawer. */
function paidQrisTakeaway(): Payment
{
    return tap(paidTakeaway(), fn ($p) => $p->forceFill(['payment_method_id' => DB::table('payment_methods')->where('name', 'QRIS')->value('id')])->save());
}

it('needs a refund method for a QRIS payment', function () {
    $p = paidQrisTakeaway();

    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['refund_method' => 'Choose how to pay it back']);
    refundPost($p, ['refund_method' => 'cheque'])->assertStatus(422)->assertJsonValidationErrors('refund_method');
    expect($p->fresh()->refunded_at)->toBeNull();
});

it('refunds QRIS by transfer: the drawer is untouched, the QRIS total drops', function () {
    $p = paidQrisTakeaway();
    expect(ShiftService::qrisSales($this->shift))->toBe(104500);

    refundPost($p, ['refund_method' => 'transfer'])->assertRedirect();

    expect($p->fresh()->refund_cash)->toBeFalse()->and(ShiftService::expectedCash($this->shift))->toBe(0)->and(ShiftService::qrisSales($this->shift))->toBe(0);
});

it('refunds QRIS in cash: the drawer drops, the QRIS total stays', function () {
    $p = paidQrisTakeaway();

    refundPost($p, ['refund_method' => 'cash'])->assertRedirect();

    expect($p->fresh()->refund_cash)->toBeTrue()->and(ShiftService::expectedCash($this->shift))->toBe(-104500)->and(ShiftService::qrisSales($this->shift))->toBe(104500);
});

it('always refunds a cash payment in cash, whatever the request says', function () {
    $p = paidTakeaway();

    refundPost($p, ['refund_method' => 'transfer'])->assertRedirect();

    expect($p->fresh()->refund_cash)->toBeTrue()->and(ShiftService::expectedCash($this->shift))->toBe(0);
});

it('stops approver PIN guessing after 5 tries without locking the approver out of sign-in', function () {
    $p = paidTakeaway();
    foreach (range(1, 5) as $_) {
        refundPost($p, ['approver_pin' => '000000'])->assertStatus(422);
    }
    // Even the right PIN waits now: guessing is capped per name and client.
    refundPost($p)->assertStatus(422)->assertJsonValidationErrors(['approver_pin' => 'Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.']);
    expect($this->manager->fresh()->isLocked())->toBeFalse()->and($p->fresh()->refunded_at)->toBeNull();
    auth()->logout();
    $this->post('/login', ['username' => $this->manager->username, 'pin' => '123456'])->assertRedirect('/dashboard');

    $this->travel(16)->minutes();
    refundPost($p)->assertRedirect();
});
