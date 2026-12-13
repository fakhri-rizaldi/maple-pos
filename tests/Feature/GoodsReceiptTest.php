<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class]);
    $this->actingAs($this->dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));
    $this->supplier = Supplier::create(['name' => 'Pasar Induk', 'lead_time_days' => 1]);
    $this->beef = Ingredient::create(['name' => 'Ground beef', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
    $this->beef->forceFill(['stock_qty' => 2050, 'avg_cost' => 130])->save();
    $this->kg = $this->beef->purchaseUnits()->create(['name' => 'Kg', 'contains_qty' => 1000]);
    $this->kg->forceFill(['last_price' => 129500])->save();
});

function draftReceipt(): GoodsReceipt
{
    test()->post('/goods-receipts')->assertRedirect();

    return GoodsReceipt::latest('id')->firstOrFail();
}

function receiptPayload(array $over = []): array
{
    return $over + [
        'supplier_id' => test()->supplier->id,
        'received_on' => '2026-12-12',
        'supplier_note_no' => 'PD-1212-07',
        'lines' => [['ingredient_id' => test()->beef->id, 'purchase_unit_id' => test()->kg->id, 'qty' => 3, 'price' => 145000]],
    ];
}

it('recalculates weighted average cost on receipt', function () {
    $gr = draftReceipt();
    expect($gr->number)->toBe('GR-0001')->and($gr->status)->toBe('draft');

    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]))->assertSessionHasNoErrors();

    $beef = $this->beef->fresh();
    expect($beef->avg_cost)->toBe(138.9109)
        ->and($beef->stock_qty)->toBe(5050.0)
        ->and($this->kg->fresh()->last_price)->toBe(145000)
        ->and($gr->fresh())->status->toBe('posted')->total->toBe(435000)
        ->and((float) $gr->lines()->first()->base_qty)->toBe(3000.0);

    $m = StockMovement::sole();
    expect($m->type)->toBe('goods_receipt')->and((float) $m->balance_after)->toBe(5050.0)
        ->and($m->reference_id)->toBe($gr->id)->and($m->user_id)->toBe($this->dapur->id);
});

it('uses the purchase price when stock was zero or negative', function () {
    $this->beef->forceFill(['stock_qty' => -20, 'avg_cost' => 0])->save();
    $gr = draftReceipt();

    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload([
        'idempotency_key' => (string) Str::uuid(),
        'lines' => [['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 1, 'price' => 16000]],
    ]))->assertSessionHasNoErrors();

    expect($this->beef->fresh())->avg_cost->toBe(16.0)->stock_qty->toBe(980.0);
});

it('posts a receipt once even when submitted twice with the same key', function () {
    $gr = draftReceipt();
    $payload = receiptPayload(['idempotency_key' => $key = (string) Str::uuid()]);

    $this->post("/goods-receipts/{$gr->id}/post", $payload)->assertRedirect("/goods-receipts/{$gr->id}");
    $this->post("/goods-receipts/{$gr->id}/post", $payload)->assertRedirect("/goods-receipts/{$gr->id}")->assertSessionHasNoErrors();

    expect(StockMovement::count())->toBe(1)
        ->and($this->beef->fresh()->stock_qty)->toBe(5050.0)
        ->and($gr->fresh()->idempotency_key)->toBe($key);

    // Another key on an already posted receipt never adds stock again.
    $this->postJson("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]))->assertStatus(422);
    expect(StockMovement::count())->toBe(1)->and($this->beef->fresh()->stock_qty)->toBe(5050.0);
});

it('does not edit a posted receipt', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));

    $this->putJson("/goods-receipts/{$gr->id}", receiptPayload(['supplier_note_no' => 'X']))
        ->assertStatus(422)->assertJsonValidationErrors(['receipt' => 'Posted receipts cannot be changed']);
    expect($gr->fresh()->supplier_note_no)->toBe('PD-1212-07');
});

it('saves a draft with server-computed totals and rejects a purchase unit of another ingredient', function () {
    $gr = draftReceipt();
    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['lines' => [
        ['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 1.5, 'price' => 145000, 'line_total' => 1],
    ]]))->assertSessionHasNoErrors();
    expect($gr->fresh()->total)->toBe(217500)->and(StockMovement::count())->toBe(0);

    $other = Ingredient::create(['name' => 'Lettuce', 'base_unit_id' => $this->beef->base_unit_id]);
    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['lines' => [
        ['ingredient_id' => $other->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 1, 'price' => 1000],
    ]]))->assertSessionHasErrors('lines.0.purchase_unit_id');
});

it('flags a price above the last purchase', function () {
    $gr = draftReceipt();
    $this->put("/goods-receipts/{$gr->id}", receiptPayload());

    $this->get("/goods-receipts/{$gr->id}")->assertOk()->assertInertia(fn ($p) => $p
        ->component('goods-receipts/edit')
        ->where('lines.0.price_change_pct', 12)
        ->where('lines.0.last_price', 129500)
        ->where('lines.0.avg_after', 138.9109));
});

it('lists stock history read-only with type, reference, change, balance', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));

    $this->get('/stock-history')->assertOk()->assertInertia(fn ($p) => $p
        ->component('stock/history')
        ->where('movements.data.0.type', 'goods_receipt')
        ->where('movements.data.0.reference', 'GR-0001 · Pasar Induk')
        ->where('movements.data.0.qty_change', 3000)
        ->where('movements.data.0.balance_after', 5050)
        ->where('movements.data.0.unit', 'g'));

    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->actingAs($kasir)->get('/stock-history')->assertForbidden();
    $this->actingAs($kasir)->get('/goods-receipts')->assertForbidden();
    $this->actingAs($kasir)->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]))->assertForbidden();
});

it('rejects a line whose quantity rounds to nothing in the base unit', function () {
    $gr = draftReceipt();
    $pinch = $this->beef->purchaseUnits()->create(['name' => 'Pinch', 'contains_qty' => 0.1]);

    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload([
        'idempotency_key' => (string) Str::uuid(),
        'lines' => [
            ['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 0.0004, 'price' => 145000],
            ['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $pinch->id, 'qty' => 0.001, 'price' => 1000],
        ],
    ]))->assertSessionHasErrors(['lines.0.qty' => 'Quantity is too small.', 'lines.1.qty' => 'Quantity is too small.']);

    expect(StockMovement::count())->toBe(0)->and($gr->fresh()->status)->toBe('draft')
        ->and($this->beef->fresh())->stock_qty->toBe(2050.0)->avg_cost->toBe(130.0);
});

it('values a goods receipt movement at its purchase price', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));

    expect(StockMovement::sole()->unit_cost)->toBe(145.0);
    $this->get('/stock-history')->assertInertia(fn ($p) => $p
        ->where('movements.data.0.value', 435000)
        ->where('stats.goods_receipt.value', 435000)
        ->where('stats.goods_receipt.refs', 1));
});

it('lists receipts newest number first with the time they were posted or started', function () {
    $first = draftReceipt();
    $this->post("/goods-receipts/{$first->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));
    $second = draftReceipt();

    $this->get('/goods-receipts')->assertOk()->assertInertia(fn ($p) => $p
        ->where('receipts.0.number', $second->number)
        ->where('receipts.0.at', $second->created_at->toIso8601String())
        ->where('receipts.1.at', $first->fresh()->posted_at->toIso8601String())
        ->has('today'));
});

it('pages stock history by 8 and names the latest adjustment', function () {
    foreach (range(1, 9) as $n) {
        StockMovement::forceCreate(['ingredient_id' => $this->beef->id, 'type' => 'adjustment', 'qty_change' => -$n, 'balance_after' => 100, 'unit_cost' => 10, 'note' => "SO-{$n}"]);
    }

    $this->get('/stock-history')->assertInertia(fn ($p) => $p
        ->has('movements.data', 8)->where('movements.total', 9)->where('movements.last_page', 2)
        ->where('stats.adjustment.latest.note', 'SO-9')->where('stats.sale.value', 0)->has('today'));
});
