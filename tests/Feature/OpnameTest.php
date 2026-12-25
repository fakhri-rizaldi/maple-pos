<?php

use App\Models\Ingredient;
use App\Models\Opname;
use App\Models\ParameterValue;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\OpnameService;
use App\Services\StockLedger;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    ParameterValue::seedFromData();
    $this->dapur = tap(User::factory()->create(['name' => 'Budi']), fn ($u) => $u->assignRole('Dapur'));
    $this->owner = tap(User::factory()->create(['name' => 'Tony']), fn ($u) => $u->assignRole('Owner'));
    $this->beef = stocked('Beef patty', 240);
    $this->beef->forceFill(['avg_cost' => 7500, 'category' => 'Meat'])->save();
    $this->lettuce = stocked('Lettuce', 3200);
    $this->lettuce->forceFill(['avg_cost' => 16, 'category' => 'Vegetables'])->save();
    $this->actingAs($this->dapur);
});

function startCount(array $over = []): Opname
{
    test()->post('/stock-opname', $over + ['scope' => 'all', 'title' => 'Weekly count'])->assertSessionHasNoErrors()->assertRedirect();

    return Opname::latest('id')->firstOrFail();
}

/** Counter fills every line: [ingredient name => qty]. */
function fillCount(Opname $o, array $counted, string $path = 'submit')
{
    $lines = $o->lines()->with('ingredient')->get()->map(fn ($l) => ['id' => $l->id, 'counted_qty' => $counted[$l->ingredient->name] ?? null, 'note' => null])->all();

    return $path === 'submit' ? test()->post("/stock-opname/{$o->id}/submit", ['lines' => $lines]) : test()->put("/stock-opname/{$o->id}", ['lines' => $lines]);
}

function reasonsFor(Opname $o, string $reason = 'Counting error'): array
{
    return $o->lines->mapWithKeys(fn ($l) => [$l->id => $reason])->all();
}

// R3 #12: blind counting was removed on purpose (CEO decision), so the count page now carries the live system quantity.
it('sends each line\'s system quantity to the counter', function () {
    $o = startCount();
    DB::transaction(fn () => StockLedger::move($this->beef, -5, 'sale')); // moves after the snapshot: System is live

    $this->get("/stock-opname/{$o->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('stock-opname/count')->where('editable', true)
        ->has('lines', 2, fn (Assert $l) => $l->hasAll('id', 'ingredient', 'unit', 'hint', 'system', 'counted', 'note', 'reason'))
        ->where('lines.0.system', 235)->where('lines.1.system', 3200));

    fillCount($o, ['Beef patty' => 238, 'Lettuce' => 2900]);
    $this->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('stock-opname/count')->where('editable', false)->where('lines.0.system', 235));
    $this->get('/stock-opname')->assertInertia(fn (Assert $p) => $p->where('opnames.0.differences', null)->where('opnames.0.net', null));
});

it('snapshots stock at the start and adds sales made during the count', function () {
    $o = startCount();
    expect($o->lines()->where('ingredient_id', $this->beef->id)->first()->snapshot_qty)->toBe(240.0);

    // 2 sold, 1 wasted, 10 received while counting.
    DB::transaction(function () {
        StockLedger::move($this->beef, -2, 'sale');
        StockLedger::move($this->beef, -1, 'waste_void');
        StockLedger::move($this->beef, 10, 'goods_receipt');
    });
    // The counter shelf-counted 247 (= 240 - 3 + 10) and Lettuce matches.
    fillCount($o, ['Beef patty' => 247, 'Lettuce' => 3200])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('stock-opname/review')
        ->where('stats.differences', 0)->where('stats.net', 0)
        ->where('lines.0.system', 247)->where('lines.0.difference', 0));
});

it('posts the count so stock ends exactly at the counted quantity and leaves average cost alone', function () {
    $o = startCount();
    DB::transaction(fn () => StockLedger::move($this->beef, -2, 'sale')); // sold during the count: expected 238
    fillCount($o, ['Beef patty' => 236, 'Lettuce' => 3300]);
    $o->load('lines');

    $this->actingAs($this->owner)->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p
        ->where('stats.differences', 2)->where('stats.net', (-2 * 7500) + (100 * 16))
        ->where('lines.0.ingredient', 'Beef patty')->where('lines.0.system', 238)->where('lines.0.difference', -2));
    $before = StockMovement::count();

    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o, 'Spillage or breakage')])->assertSessionHasNoErrors()->assertRedirect("/stock-opname/{$o->id}");

    expect($this->beef->fresh())->stock_qty->toBe(236.0)->avg_cost->toBe(7500.0)
        ->and($this->lettuce->fresh())->stock_qty->toBe(3300.0)->avg_cost->toBe(16.0)
        ->and(StockMovement::count())->toBe($before + 2)
        ->and($o->fresh())->status->toBe('posted')->approved_by->toBe($this->owner->id);
    $m = StockMovement::where('type', 'adjustment')->where('ingredient_id', $this->beef->id)->sole();
    expect($m->qty_change)->toBe(-2.0)->and($m->balance_after)->toBe(236.0)->and($m->unit_cost)->toBe(7500.0)
        ->and($m->user_id)->toBe($this->owner->id)->and($m->reference_id)->toBe($o->id)->and($m->note)->toBe("{$o->number} · Spillage or breakage");
    expect($o->lines()->where('ingredient_id', $this->beef->id)->first())->expected_qty->toBe(238.0)->difference->toBe(-2.0)->reason->toBe('Spillage or breakage');

    // Stock History lists it as an Opname adjustment with sign, value and user.
    $this->get('/stock-history?type=adjustments&from=2020-01-01&to=2099-01-01')->assertInertia(fn (Assert $p) => $p->where('movements.data', fn ($d) => collect($d)->contains(fn ($r) => $r['type'] === 'adjustment' && $r['qty_change'] == -2 && $r['value'] == -15000 && $r['user'] === 'Tony' && $r['reference'] === $o->number && $r['reference_url'] === "/stock-opname/{$o->id}")));
});

it('writes nothing for lines that match, and posts only once however often it is approved', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 240, 'Lettuce' => 3000]);
    $o->load('lines');
    $this->actingAs($this->owner);

    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o)])->assertSessionHasNoErrors();
    $count = StockMovement::count();
    expect($count)->toBe(1)->and($this->lettuce->fresh()->stock_qty)->toBe(3000.0);

    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o)])->assertSessionHasNoErrors();
    expect(StockMovement::count())->toBe($count)->and($this->lettuce->fresh()->stock_qty)->toBe(3000.0);
});

it('refuses a stale or concurrent approve at the status guard under lock', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 230, 'Lettuce' => 3200]);
    $stale = Opname::find($o->id); // a second request that loaded the count while it was still "submitted"
    $reasons = reasonsFor($o->load('lines'));

    expect(OpnameService::approve($o, $this->owner, $reasons))->toBeTrue()
        ->and(OpnameService::approve($stale, $this->owner, $reasons))->toBeFalse();
    expect(StockMovement::where('type', 'adjustment')->count())->toBe(1)->and($this->beef->fresh()->stock_qty)->toBe(230.0);

    // A count that is not awaiting approval cannot be posted at all.
    $c = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    expect(fn () => OpnameService::approve($c, $this->owner, []))->toThrow(ValidationException::class);
    expect($this->beef->fresh()->stock_qty)->toBe(230.0);
});

it('requires a reason from Parameters for every line with a difference', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 238, 'Lettuce' => 3200]);
    $o->load('lines');
    $beefLine = $o->lines->firstWhere('ingredient_id', $this->beef->id);
    $this->actingAs($this->owner);

    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => []])->assertSessionHasErrors("reasons.{$beefLine->id}");
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => [$beefLine->id => 'Made up']])->assertSessionHasErrors("reasons.{$beefLine->id}");
    ParameterValue::where(['group' => 'opname_reason', 'name' => 'Spillage or breakage'])->update(['is_active' => false]);
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => [$beefLine->id => 'Spillage or breakage']])->assertSessionHasErrors("reasons.{$beefLine->id}");
    expect($o->fresh()->status)->toBe('submitted')->and($this->beef->fresh()->stock_qty)->toBe(240.0)->and(StockMovement::count())->toBe(0);

    // A matching line needs none.
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => [$beefLine->id => 'Counting error']])->assertSessionHasNoErrors();
    expect($o->fresh()->status)->toBe('posted')->and($this->beef->fresh()->stock_qty)->toBe(238.0);
});

it('refuses to delete a reason that a posted count used', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 238, 'Lettuce' => 3200]);
    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o->load('lines'), 'Theft or loss')]);

    expect(ParameterValue::usage('opname_reason'))->toBe(['Theft or loss' => 1]);
    $v = ParameterValue::where(['group' => 'opname_reason', 'name' => 'Theft or loss'])->first();
    $this->deleteJson("/parameters/opname_reason/{$v->id}")->assertStatus(409);
});

it('starts with every active ingredient by default, and a second start goes to the open count', function () {
    $this->post('/stock-opname')->assertSessionHasNoErrors();
    $o = Opname::sole();
    expect($o->scope)->toBe('All ingredients')->and($o->lines)->toHaveCount(2)
        ->and($o->title)->toBe('Opname '.now('Asia/Jakarta')->locale('id')->translatedFormat('j M Y'));

    $this->post('/stock-opname', ['scope' => 'all'])->assertRedirect("/stock-opname/{$o->id}");
    expect(Opname::count())->toBe(1)->and($o->lines()->count())->toBe(2);
    $this->get('/stock-opname')->assertInertia(fn (Assert $p) => $p->where('open_id', $o->id));
});

it('refuses a new count while one waits for approval, and again after it is posted', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 240, 'Lettuce' => 3200]);
    $this->post('/stock-opname', ['scope' => 'all'])->assertRedirect("/stock-opname/{$o->id}");
    expect(Opname::count())->toBe(1);

    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/cancel")->assertRedirect();
    $this->post('/stock-opname', ['scope' => 'all'])->assertSessionHasNoErrors();
    expect(Opname::count())->toBe(2);
});

it('keeps the overlap rule in the service for an ingredient that is already in an open count', function () {
    OpnameService::start($this->dapur, 'First', 'Chosen', [$this->beef->id]);
    expect(fn () => OpnameService::start($this->dapur, 'Second', 'Chosen', [$this->beef->id]))->toThrow(ValidationException::class);
    OpnameService::start($this->dapur, 'Other', 'Chosen', [$this->lettuce->id]); // a different ingredient is fine
});

it('starts counts by category and by chosen items', function () {
    $c = startCount(['scope' => 'category', 'category' => 'Vegetables']);
    expect($c->scope)->toBe('Vegetables')->and($c->lines)->toHaveCount(1)->and($c->lines->first()->ingredient_id)->toBe($this->lettuce->id);
    $c->forceFill(['status' => 'cancelled'])->save(); // one open count at a time
    $this->post('/stock-opname', ['scope' => 'items', 'ingredient_ids' => []])->assertSessionHasErrors('ingredient_ids');
    $this->post('/stock-opname', ['scope' => 'category', 'category' => 'Nothing'])->assertSessionHasErrors('ingredient_ids');
});

// R3 #12: submit used to refuse empty lines; now an empty line means "same as system" (changed by design).
it('lets empty lines through at submit as the system quantity, and Recount empties them again', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 238], 'draft')->assertSessionHasNoErrors();
    expect($o->lines()->whereNotNull('counted_qty')->count())->toBe(1);
    DB::transaction(fn () => StockLedger::move($this->lettuce, -100, 'sale')); // before submit: part of expected

    fillCount($o, ['Beef patty' => 238])->assertSessionHasNoErrors();
    $lettuce = fn () => $o->lines()->where('ingredient_id', $this->lettuce->id)->first();
    expect($o->fresh()->status)->toBe('submitted')->and($lettuce())->counted_qty->toBe(3100.0)->left_empty->toBeTrue()
        ->and($o->lines()->where('ingredient_id', $this->beef->id)->first()->left_empty)->toBeFalse();
    fillCount($o, ['Beef patty' => 1], 'draft')->assertSessionHasErrors('opname'); // locked once submitted

    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/reject")->assertRedirect('/stock-opname');
    expect($o->fresh()->status)->toBe('counting')->and($o->lines()->where('ingredient_id', $this->beef->id)->first()->counted_qty)->toBe(238.0)
        ->and($lettuce())->counted_qty->toBeNull()->left_empty->toBeFalse();
});

it('posts movements only for real differences when lines were left empty', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 236]); // Lettuce left empty
    $o->load('lines');

    $this->actingAs($this->owner)->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('stock-opname/review')
        ->where('stats.items', 2)->where('stats.left_empty', 1)->where('stats.differences', 1)
        ->where('lines.1.left_empty', true)->where('lines.1.difference', 0)->where('lines.0.left_empty', false));
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => [$o->lines->firstWhere('ingredient_id', $this->beef->id)->id => 'Counting error']])->assertSessionHasNoErrors();

    expect(StockMovement::where('type', 'adjustment')->count())->toBe(1)->and($this->beef->fresh()->stock_qty)->toBe(236.0)->and($this->lettuce->fresh()->stock_qty)->toBe(3200.0);
});

it('keeps a sale made after the start as no difference on a line left empty', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    DB::transaction(fn () => StockLedger::move($this->beef, -3, 'sale')); // after start, before submit
    fillCount($o, []);
    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/approve", ['reasons' => []])->assertSessionHasNoErrors();

    expect($o->lines()->first())->expected_qty->toBe(237.0)->counted_qty->toBe(237.0)->difference->toBe(0.0)
        ->and(StockMovement::where('type', 'adjustment')->count())->toBe(0)->and($this->beef->fresh()->stock_qty)->toBe(237.0);
});

it('keeps untouched rows as system even when stock moves before submit', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    fillCount($o, [], 'draft')->assertSessionHasNoErrors(); // untouched row is sent as null, never the prefilled 240
    DB::transaction(fn () => StockLedger::move($this->beef, -5, 'sale'));
    fillCount($o, [])->assertSessionHasNoErrors();

    expect($o->lines()->first())->left_empty->toBeTrue()->counted_qty->toBe(235.0);
});

it('rejects invalid counts and lines from another count', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    $other = Opname::create(['number' => 'SO-9999', 'title' => 'x', 'scope' => 'x', 'user_id' => $this->owner->id]);
    $foreign = $other->lines()->forceCreate(['ingredient_id' => $this->lettuce->id, 'snapshot_qty' => 1]);
    $mine = $o->lines()->first();

    $this->put("/stock-opname/{$o->id}", ['lines' => [['id' => $mine->id, 'counted_qty' => -1]]])->assertSessionHasErrors('lines.0.counted_qty');
    $this->put("/stock-opname/{$o->id}", ['lines' => [['id' => $mine->id, 'counted_qty' => 'abc']]])->assertSessionHasErrors('lines.0.counted_qty');
    $this->putJson("/stock-opname/{$o->id}", ['lines' => [['id' => $foreign->id, 'counted_qty' => 5]]])->assertStatus(422);
    expect($foreign->fresh()->counted_qty)->toBeNull();
});

it('splits the permissions: counters count, only the approver reviews and posts', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 230, 'Lettuce' => 3200]);

    // Dapur: no review screen data, no approve or reject.
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o->load('lines'))])->assertForbidden();
    $this->post("/stock-opname/{$o->id}/reject")->assertForbidden();
    $this->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('stock-opname/count'));
    expect($this->beef->fresh()->stock_qty)->toBe(240.0);

    // Approver only (no counting permission): reviews, cannot start or count.
    $approver = User::factory()->create();
    Role::findOrCreate('Auditor')->syncPermissions(['stock.opname_approve']);
    $approver->assignRole('Auditor');
    $this->actingAs($approver)->post('/stock-opname', ['scope' => 'all'])->assertForbidden();
    $this->put("/stock-opname/{$o->id}", ['lines' => []])->assertForbidden();
    $this->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->component('stock-opname/review')->where('stats.differences', 1));
    $this->get('/stock-opname')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can_start', false)->where('opnames.0.differences', 1));

    // Kasir has neither; guests are sent to login.
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')));
    $this->get('/stock-opname')->assertForbidden();
    $this->get("/stock-opname/{$o->id}")->assertForbidden();
    $this->post('/stock-opname', ['scope' => 'all'])->assertForbidden();
    auth()->logout();
    $this->get('/stock-opname')->assertRedirect('/login');
});

it('shows the list with its figures and keeps the query count flat', function () {
    $a = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    fillCount($a, ['Beef patty' => 238]);
    $this->actingAs($this->owner)->post("/stock-opname/{$a->id}/approve", ['reasons' => reasonsFor($a->load('lines'), 'Theft or loss')]);
    $this->actingAs($this->dapur);
    startCount(['scope' => 'items', 'ingredient_ids' => [$this->lettuce->id]]);

    DB::enableQueryLog();
    $this->actingAs($this->owner)->get('/stock-opname')->assertInertia(fn (Assert $p) => $p
        ->where('opnames.1.status', 'posted')->where('opnames.1.net', -15000)->where('opnames.1.differences', 1)
        ->where('opnames.0.status', 'counting')->where('opnames.0.counted', 0)
        ->where('stats.net', -15000)->where('stats.counts', 1)->where('stats.missed.name', 'Beef patty')->where('stats.missed.reason', 'Theft or loss')
        ->where('stats.accuracy', fn ($v) => $v > 98 && $v < 100));
    $small = count(DB::getQueryLog());

    foreach (range(1, 5) as $n) {
        $i = stocked("Extra $n", 10);
        $c = OpnameService::start($this->dapur, "Extra $n", 'Chosen', [$i->id]); // the store route allows one open count only
        fillCount($c, ["Extra $n" => 9]);
    }
    DB::flushQueryLog();
    $this->actingAs($this->owner)->get('/stock-opname')->assertOk();
    expect(count(DB::getQueryLog()) - $small)->toBeLessThan(5 * 4); // submitted counts add a few queries each, never one per line
});

it('keeps a sale made after submit: no phantom difference, stock = counted minus that sale', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    DB::transaction(fn () => StockLedger::move($this->beef, -3, 'sale')); // during the count: part of expected (237)
    fillCount($o, ['Beef patty' => 235]);
    DB::transaction(fn () => StockLedger::move($this->beef, -2, 'sale')); // after submit: not part of it

    $this->actingAs($this->owner)->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('lines.0.system', 237)->where('lines.0.difference', -2));
    $this->post("/stock-opname/{$o->id}/approve", ['reasons' => reasonsFor($o->load('lines'))])->assertSessionHasNoErrors();

    $m = StockMovement::where('type', 'adjustment')->sole();
    expect($m->qty_change)->toBe(-2.0)->and($this->beef->fresh()->stock_qty)->toBe(233.0) // 235 counted - 2 sold after
        ->and($o->lines()->first())->difference->toBe(-2.0)->expected_qty->toBe(237.0);
});

it('uses the new submit bound after a recount', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    fillCount($o, ['Beef patty' => 240]);
    DB::transaction(fn () => StockLedger::move($this->beef, -4, 'sale')); // between the first submit and the recount
    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/reject");
    $this->actingAs($this->dapur);
    fillCount($o, ['Beef patty' => 236]);

    $this->actingAs($this->owner)->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('lines.0.system', 236)->where('lines.0.difference', 0));
});

it('lets a counter cancel only their own running count', function () {
    $o = startCount();
    $other = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    $this->actingAs($other)->post("/stock-opname/{$o->id}/cancel")->assertForbidden();
    expect($o->fresh()->status)->toBe('counting');
    $this->actingAs($this->dapur)->post("/stock-opname/{$o->id}/cancel")->assertRedirect();
    expect($o->fresh()->status)->toBe('cancelled');
});

it('does not let a counter cancel a submitted count', function () {
    $o = startCount();
    fillCount($o, ['Beef patty' => 236]);
    $this->actingAs($this->dapur)->post("/stock-opname/{$o->id}/cancel")->assertForbidden();
    expect($o->fresh()->status)->not->toBe('cancelled');
});

it('saves a reason with the count and carries it to approval', function () {
    $beans = stocked('Beans', 5);
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$beans->id]]);
    $line = $o->lines()->first();
    $body = fn (float $qty, ?string $reason) => ['lines' => [['id' => $line->id, 'counted_qty' => $qty, 'note' => null]], 'reasons' => [$line->id => $reason]];
    ParameterValue::ensure('opname_reason', 'Spilled');

    $this->putJson("/stock-opname/{$o->id}", $body(4, 'Made up'))->assertStatus(422)->assertJsonValidationErrors("reasons.{$line->id}");
    expect($line->fresh()->counted_qty)->toBeNull();

    $this->put("/stock-opname/{$o->id}", $body(5, 'Spilled'))->assertSessionHasNoErrors(); // equal to system: no reason
    expect($line->fresh()->reason)->toBeNull();

    $this->put("/stock-opname/{$o->id}", $body(4, 'Spilled'))->assertSessionHasNoErrors();
    expect($line->fresh()->reason)->toBe('Spilled');
    $this->get("/stock-opname/{$o->id}")->assertInertia(fn (Assert $p) => $p->where('lines.0.reason', 'Spilled')->where('reasons', ParameterValue::options('opname_reason')));

    // A reason switched off after it was picked stays valid for the line that has it.
    ParameterValue::where(['group' => 'opname_reason', 'name' => 'Spilled'])->update(['is_active' => false]);
    $this->post("/stock-opname/{$o->id}/submit", $body(4, 'Spilled'))->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/approve", ['reasons' => []])->assertSessionHasNoErrors();
    expect(StockMovement::where('type', 'adjustment')->sole()->note)->toBe("{$o->number} · Spilled")->and($line->fresh()->reason)->toBe('Spilled');
});

it('keeps the saved reason when a save sends none, and ignores reasons for other line ids', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    $line = $o->lines()->first();
    $lines = [['id' => $line->id, 'counted_qty' => 238, 'note' => null]];
    $this->put("/stock-opname/{$o->id}", ['lines' => $lines, 'reasons' => [$line->id => 'Theft or loss']])->assertSessionHasNoErrors();

    $this->put("/stock-opname/{$o->id}", ['lines' => $lines])->assertSessionHasNoErrors();
    expect($line->fresh()->reason)->toBe('Theft or loss');

    DB::enableQueryLog();
    $this->put("/stock-opname/{$o->id}", ['lines' => $lines, 'reasons' => array_fill_keys(range($line->id + 1, $line->id + 50), 'Made up')])->assertSessionHasNoErrors();
    expect(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'parameter_values')))->toBeEmpty()
        ->and($line->fresh()->reason)->toBe('Theft or loss');
});

it('lets the approval reason beat a different saved one', function () {
    $o = startCount(['scope' => 'items', 'ingredient_ids' => [$this->beef->id]]);
    $line = $o->lines()->first();
    $this->post("/stock-opname/{$o->id}/submit", ['lines' => [['id' => $line->id, 'counted_qty' => 238, 'note' => null]], 'reasons' => [$line->id => 'Theft or loss']])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->post("/stock-opname/{$o->id}/approve", ['reasons' => [$line->id => 'Counting error']])->assertSessionHasNoErrors();
    expect($line->fresh()->reason)->toBe('Counting error')
        ->and(StockMovement::where('type', 'adjustment')->sole()->note)->toBe("{$o->number} · Counting error");
});

it('clears the reason at submit for a line that matches or was left empty', function () {
    $o = startCount();
    $lines = $o->lines()->with('ingredient')->get()->keyBy('ingredient.name');
    $beef = $lines['Beef patty'];
    $lettuce = $lines['Lettuce'];
    $body = fn (?float $b, ?float $l) => [['id' => $beef->id, 'counted_qty' => $b, 'note' => null], ['id' => $lettuce->id, 'counted_qty' => $l, 'note' => null]];
    $reasons = [$beef->id => 'Theft or loss', $lettuce->id => 'Theft or loss'];
    $this->put("/stock-opname/{$o->id}", ['lines' => $body(238, 3000), 'reasons' => $reasons])->assertSessionHasNoErrors();
    expect($o->lines()->whereNotNull('reason')->count())->toBe(2);

    $this->post("/stock-opname/{$o->id}/submit", ['lines' => $body(240, null), 'reasons' => $reasons])->assertSessionHasNoErrors();
    expect($beef->fresh()->reason)->toBeNull()->and($lettuce->fresh())->left_empty->toBeTrue()->reason->toBeNull();
});
