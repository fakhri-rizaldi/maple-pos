<?php

use App\Models\AuditLog;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    // 10:00 Jakarta on Tue 15 Dec 2026, well after the business-day start.
    Carbon::setTestNow($now = CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Jakarta'));
    CarbonImmutable::setTestNow($now);
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    $this->actingAs($this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

/** A posted receipt of a supplier on a term; due date and paid state set directly. */
function payable(Supplier $s, string $due, int $total = 100_000, ?string $paid = null): GoodsReceipt
{
    static $n = 0;

    return GoodsReceipt::forceCreate(['number' => 'GR-'.++$n, 'supplier_id' => $s->id, 'received_on' => '2026-12-01', 'due_on' => $due, 'status' => 'posted', 'total' => $total,
        'posted_at' => now(), 'paid_at' => $paid, 'user_id' => test()->owner->id]);
}

it('reads term days from the name when a term is created and stores them', function () {
    expect(ParameterValue::termDays('Cash'))->toBe(0)->and(ParameterValue::termDays('Transfer · 14 days'))->toBe(14)->and(ParameterValue::termDays('Net 1 day'))->toBe(1)->and(ParameterValue::termDays('Transfer'))->toBe(0);
    ParameterValue::ensure('payment_term', 'Transfer · 30 days');
    expect(ParameterValue::paymentDays('Transfer · 30 days'))->toBe(30)->and(ParameterValue::paymentDays(null))->toBe(0)->and(ParameterValue::paymentDays('Unknown'))->toBe(0);

    $this->post('/parameters/payment_term', ['name' => 'Transfer · 21 days', 'is_active' => true])->assertRedirect();
    expect(ParameterValue::paymentDays('Transfer · 21 days'))->toBe(21);
});

it('backfills term days and the due date of posted receipts in the migration', function () {
    $s = Supplier::create(['name' => 'S', 'payment_terms' => 'Transfer · 14 days', 'lead_time_days' => 1]);
    ParameterValue::where('name', 'Transfer · 14 days')->update(['meta' => null]);
    $posted = payable($s, '2026-12-01');
    $draft = GoodsReceipt::forceCreate(['number' => 'GR-D', 'supplier_id' => $s->id, 'received_on' => '2026-12-01', 'user_id' => $this->owner->id]);
    DB::table('goods_receipts')->update(['due_on' => null]);

    $oldPaid = payable($s, '2026-12-01');
    DB::table('goods_receipts')->where('id', $oldPaid->id)->update(['posted_at' => '2026-12-02 09:00', 'due_on' => null]);

    (require database_path('migrations/2026_12_16_000007_add_payment_due_to_goods_receipts.php'))->backfill();

    // Receipts posted before this migration are history, not debt: marked paid when posted, by nobody.
    expect($oldPaid->fresh())->paid_at->not->toBeNull()->paid_by->toBeNull()->and($posted->fresh()->paid_at->toDateString())->toBe($posted->fresh()->posted_at->toDateString());

    expect(ParameterValue::paymentDays('Transfer · 14 days'))->toBe(14)->and(ParameterValue::paymentDays('Cash'))->toBe(0)
        ->and($posted->fresh()->due_on->toDateString())->toBe('2026-12-15')->and($draft->fresh()->due_on)->toBeNull();
});

it('snapshots the due date when a receipt is posted and keeps it when the term changes later', function () {
    $s = Supplier::create(['name' => 'S', 'payment_terms' => 'Transfer · 14 days', 'lead_time_days' => 1]);
    $i = Ingredient::create(['name' => 'Beef', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
    $u = $i->purchaseUnits()->create(['name' => 'Kg', 'contains_qty' => 1000]);
    $this->post('/goods-receipts');
    $gr = GoodsReceipt::latest('id')->firstOrFail();
    $this->post("/goods-receipts/{$gr->id}/post", ['supplier_id' => $s->id, 'received_on' => '2026-12-10', 'idempotency_key' => (string) Str::uuid(),
        'lines' => [['ingredient_id' => $i->id, 'purchase_unit_id' => $u->id, 'qty' => 1, 'price' => 50000]]])->assertSessionHasNoErrors();
    expect($gr->fresh()->due_on->toDateString())->toBe('2026-12-24')->and($gr->fresh()->paid_at)->toBeNull();

    $s->update(['payment_terms' => 'Cash']);
    expect($gr->fresh()->due_on->toDateString())->toBe('2026-12-24');
});

it('marks a receipt paid and undoes it, with audit, and only for posted receipts', function () {
    $s = Supplier::create(['name' => 'S', 'payment_terms' => 'Cash', 'lead_time_days' => 1]);
    $gr = payable($s, '2026-12-20');

    $this->post("/supplier-payables/{$gr->id}/paid")->assertRedirect();
    expect($gr->fresh())->paid_at->not->toBeNull()->paid_by->toBe($this->owner->id)
        ->and(AuditLog::where('action', 'goods_receipt.paid')->count())->toBe(1);
    $this->post("/supplier-payables/{$gr->id}/paid")->assertRedirect(); // again: no second audit entry
    expect(AuditLog::where('action', 'goods_receipt.paid')->count())->toBe(1);

    $this->delete("/supplier-payables/{$gr->id}/paid")->assertRedirect();
    expect($gr->fresh())->paid_at->toBeNull()->paid_by->toBeNull();

    $old = payable($s, '2026-12-01', paid: '2026-12-01 10:00'); // paid more than 7 days ago: the UI no longer offers undo
    $this->delete("/supplier-payables/{$old->id}/paid")->assertStatus(422);
    expect($old->fresh()->paid_at)->not->toBeNull();

    $draft = GoodsReceipt::forceCreate(['number' => 'GR-X', 'supplier_id' => $s->id, 'received_on' => '2026-12-01', 'user_id' => $this->owner->id]);
    $this->post("/supplier-payables/{$draft->id}/paid")->assertStatus(422);
    $this->delete("/supplier-payables/{$draft->id}/paid")->assertStatus(422);
});

it('needs master.suppliers to mark paid or undo', function () {
    $s = Supplier::create(['name' => 'S', 'lead_time_days' => 1]);
    $gr = payable($s, '2026-12-20', paid: '2026-12-14 10:00');
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')));

    $this->post("/supplier-payables/{$gr->id}/paid")->assertForbidden();
    $this->delete("/supplier-payables/{$gr->id}/paid")->assertForbidden();
    expect($gr->fresh()->paid_at)->not->toBeNull();
});

it('totals the Payment due card with overdue and due within 7 days at the boundaries', function () {
    $a = Supplier::create(['name' => 'A', 'lead_time_days' => 1]);
    payable($a, '2026-12-14', 10_000);               // yesterday: overdue
    payable($a, '2026-12-15', 20_000);               // today: not overdue, due soon
    payable($a, '2026-12-22', 40_000);               // today + 7: due soon
    payable($a, '2026-12-23', 80_000);               // today + 8: later
    payable($a, '2026-12-01', 160_000, '2026-12-10 09:00'); // paid: ignored
    GoodsReceipt::forceCreate(['number' => 'GR-DRAFT', 'supplier_id' => $a->id, 'received_on' => '2026-12-01', 'total' => 999, 'due_on' => '2026-12-01', 'user_id' => $this->owner->id]); // draft: ignored

    $this->get('/suppliers')->assertInertia(fn ($p) => $p
        ->where('payment_due.total', 150_000)
        ->where('payment_due.overdue', ['count' => 1, 'amount' => 10_000])
        ->where('payment_due.soon', ['count' => 2, 'amount' => 60_000])
        ->where('payment_due.next', ['supplier' => 'A', 'due_on' => '2026-12-14']));
});

it('keeps a Cash receipt unpaid until it is marked paid, due on its receipt date', function () {
    $s = Supplier::create(['name' => 'S', 'payment_terms' => 'Cash', 'lead_time_days' => 1]);
    $gr = payable($s, '2026-12-01');
    $this->get('/suppliers')->assertInertia(fn ($p) => $p->where('payment_due.total', 100_000)->where('payment_due.overdue.count', 1));
    $this->post("/supplier-payables/{$gr->id}/paid");
    $this->get('/suppliers')->assertInertia(fn ($p) => $p->where('payment_due.total', 0)->where('payment_due.next', null)
        ->where('suppliers.0.payables.0.paid_at', fn ($v) => $v !== null)); // still listed for 7 days, so it can be undone
});

it('lists a supplier\'s payables, hiding receipts paid more than 7 days ago', function () {
    $s = Supplier::create(['name' => 'S', 'lead_time_days' => 1]);
    $open = payable($s, '2026-12-20');
    payable($s, '2026-12-05', paid: '2026-12-07 10:00');
    $recent = payable($s, '2026-12-10', paid: '2026-12-12 10:00');

    $this->get('/suppliers')->assertInertia(fn ($p) => $p->has('suppliers.0.payables', 2)->where('suppliers.0.payables.0.id', $recent->id)->where('suppliers.0.payables.1.id', $open->id));
});

it('loads the suppliers list in a constant number of queries', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/suppliers')->assertOk();

        // The settings cache refills on its own schedule; it is not what scales with suppliers.
        return collect(DB::getQueryLog())->reject(fn ($q) => str_contains($q['query'], '"settings"'))->count();
    };
    $s = Supplier::create(['name' => 'S0', 'payment_terms' => 'Cash', 'lead_time_days' => 1]);
    payable($s, '2026-12-20');
    $count(); // warms the permission caches
    $one = $count();
    foreach (range(1, 5) as $k) {
        payable($t = Supplier::create(['name' => "S$k", 'lead_time_days' => 1]), '2026-12-1'.$k);
        payable($t, '2026-12-21', paid: '2026-12-14 10:00');
    }
    expect($count())->toBe($one);
});
