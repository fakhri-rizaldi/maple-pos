<?php

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockLedger;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        // The kitchen has no stock.history: the average cost would give the stock away.
        ->where('lines.0.avg_before', null)->where('lines.0.avg_after', null));
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->get("/goods-receipts/{$gr->id}")->assertInertia(fn ($p) => $p->where('lines.0.avg_after', 138.9109));
});

it('lists stock history read-only with type, reference, change, balance', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));

    $this->get('/stock-history')->assertForbidden(); // Dapur: a blind opname count must not see balances
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    $this->get('/stock-history')->assertOk()->assertInertia(fn ($p) => $p
        ->component('stock/history')
        ->where('movements.data.0.type', 'goods_receipt')
        ->where('movements.data.0.reference', 'GR-0001')
        ->where('movements.data.0.reference_url', "/goods-receipts/{$gr->id}")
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
    ]))->assertSessionHasErrors(['lines.0.qty' => 'Line 1: quantity is too small.', 'lines.1.qty' => 'Line 2: quantity is too small.']);

    expect(StockMovement::count())->toBe(0)->and($gr->fresh()->status)->toBe('draft')
        ->and($this->beef->fresh())->stock_qty->toBe(2050.0)->avg_cost->toBe(130.0);
});

it('values a goods receipt movement at its purchase price', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['idempotency_key' => (string) Str::uuid()]));

    expect(StockMovement::sole()->unit_cost)->toBe(145.0);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->get('/stock-history')->assertInertia(fn ($p) => $p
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

    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->get('/stock-history')->assertInertia(fn ($p) => $p
        ->has('movements.data', 8)->where('movements.total', 9)->where('movements.last_page', 2)
        ->where('stats.adjustment.latest.note', 'SO-9')->where('stats.sale.value', 0)->has('today'));
});

function postReceipt(GoodsReceipt $gr, array $over = [])
{
    return test()->post("/goods-receipts/{$gr->id}/post", receiptPayload($over + ['idempotency_key' => (string) Str::uuid()]));
}

it('spreads a discount over lines so the shares add up exactly', function (array $totals, int $discount, array $expected) {
    $shares = StockLedger::spreadDiscount($totals, $discount);
    expect($shares)->toBe($expected)->and(array_sum($shares))->toBe($discount);
})->with([
    'odd remainder' => [[100, 100, 100], 100, [34, 33, 33]],
    'ties keep line order' => [[1, 1, 1], 2, [1, 1, 0]],
    'largest remainder wins' => [[333, 667], 10, [3, 7]],
    'whole subtotal' => [[7, 11], 18, [7, 11]],
    'none' => [[50, 50], 0, [0, 0]],
]);

it('books the discounted cost basis and last price, and stores each line share', function () {
    $gr = draftReceipt();
    postReceipt($gr, ['discount' => 35000])->assertSessionHasNoErrors();

    // (2050 x 130 + 400.000) / 5050
    expect($this->beef->fresh()->avg_cost)->toBe(131.9802)
        ->and($this->kg->fresh()->last_price)->toBe(133333)
        ->and($gr->fresh())->total->toBe(400000)->discount->toBe(35000)
        ->and($gr->lines()->sole())->line_total->toBe(435000)->discount->toBe(35000)
        ->and((float) StockMovement::sole()->unit_cost)->toBe(133.3333);
});

it('splits the discount across two lines before averaging', function () {
    $milk = Ingredient::create(['name' => 'Milk', 'base_unit_id' => Unit::where('symbol', 'g')->value('id')]);
    $ltr = $milk->purchaseUnits()->create(['name' => 'Ltr', 'contains_qty' => 1000]);
    $gr = draftReceipt();
    postReceipt($gr, ['discount' => 100001, 'lines' => [
        ['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 1, 'price' => 300000],
        ['ingredient_id' => $milk->id, 'purchase_unit_id' => $ltr->id, 'qty' => 1, 'price' => 100000],
    ]])->assertSessionHasNoErrors();

    expect($gr->lines()->orderBy('id')->pluck('discount')->all())->toBe([75001, 25000])
        ->and($gr->fresh()->total)->toBe(299999)
        ->and($milk->fresh()->avg_cost)->toBe(75.0);
});

it('rejects a discount above the subtotal or below zero', function () {
    $gr = draftReceipt();
    postReceipt($gr, ['discount' => 435001])->assertSessionHasErrors('discount');
    postReceipt($gr, ['discount' => -1])->assertSessionHasErrors('discount');
    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['discount' => 999999999]))->assertSessionHasErrors('discount');
    postReceipt($gr, ['discount' => 435000])->assertSessionHasNoErrors();

    expect($gr->fresh())->total->toBe(0)->status->toBe('posted');
});

it('saves a draft discount and shows the discounted average cost and price change in the preview', function () {
    $gr = draftReceipt();
    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['discount' => 10000]))->assertSessionHasNoErrors();
    expect($gr->fresh())->total->toBe(425000)->discount->toBe(10000);

    $line = ['ingredient_id' => $this->beef->id, 'purchase_unit_id' => $this->kg->id, 'qty' => 3, 'price' => 145000];
    // 145.000 less 35.000 / 3 = 133.333 against a last price of 129.500: +3%, not +12%.
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')))->get("/goods-receipts/{$gr->id}?".http_build_query(['lines' => [$line], 'discount' => 35000]))
        ->assertInertia(fn ($p) => $p->where('lines.0.price_change_pct', 3)->where('lines.0.avg_after', 131.9802));
});

it('does not let a posted receipt change its discount', function () {
    $gr = draftReceipt();
    postReceipt($gr, ['discount' => 1000])->assertSessionHasNoErrors();

    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['discount' => 5000]))->assertSessionHasErrors('receipt');
    postReceipt($gr, ['discount' => 5000])->assertSessionHasErrors('receipt');
    expect($gr->fresh())->discount->toBe(1000)->total->toBe(434000);
});

it('uploads and replaces the photo of the note and deletes the old file', function () {
    Storage::fake('public');
    $gr = draftReceipt();

    $this->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')])->assertSessionHasNoErrors();
    $first = $gr->fresh()->photo_path;
    Storage::disk('public')->assertExists($first);

    $this->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->image('b.png')])->assertSessionHasNoErrors();
    $second = $gr->fresh()->photo_path;
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);

    $this->get("/goods-receipts/{$gr->id}")->assertInertia(fn ($p) => $p->where('receipt.photo_url', Storage::disk('public')->url($second)));
    $this->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->create('n.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photo');
    $this->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->image('big.jpg')->size(3000)])->assertSessionHasErrors('photo');
    expect($gr->fresh()->photo_path)->toBe($second);
});

it('attaches a photo to a posted receipt without changing any amount', function () {
    Storage::fake('public');
    $gr = draftReceipt();
    postReceipt($gr, ['discount' => 35000]);
    $before = [$gr->fresh()->only('total', 'discount', 'status', 'posted_at', 'due_on'), $gr->lines()->first()->only('line_total', 'discount'), $this->beef->fresh()->avg_cost];

    $this->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->image('late.webp')])->assertSessionHasNoErrors();

    expect($gr->fresh()->photo_path)->not->toBeNull()
        ->and([$gr->fresh()->only('total', 'discount', 'status', 'posted_at', 'due_on'), $gr->lines()->first()->only('line_total', 'discount'), $this->beef->fresh()->avg_cost])->toEqual($before);
});

it('keeps the photo endpoint behind stock.receive', function () {
    Storage::fake('public');
    $gr = draftReceipt();
    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));

    $this->actingAs($kasir)->post("/goods-receipts/{$gr->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();
    expect($gr->fresh()->photo_path)->toBeNull();
});

it('receives from another store: stock in, no supplier, paid at the shop, never a payable or the top supplier', function () {
    // Two registered-supplier receipts and then more other-store ones: the real top supplier must still win.
    foreach ([1, 2] as $n) {
        $gr = draftReceipt();
        $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['received_on' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid()]))->assertSessionHasNoErrors();
    }
    foreach ([1, 2, 3] as $n) {
        $other = draftReceipt();
        $this->post("/goods-receipts/{$other->id}/post", receiptPayload(['supplier_id' => 'other', 'store_name' => '  Toko Sinar ', 'received_on' => today()->toDateString(), 'idempotency_key' => (string) Str::uuid()]))->assertSessionHasNoErrors();
    }
    $other = GoodsReceipt::latest('id')->first();

    expect($other->fresh())->status->toBe('posted')->supplier_id->toBeNull()->store_name->toBe('Toko Sinar')->paid_at->not->toBeNull()->paid_by->toBe($this->dapur->id)
        ->and((float) $this->beef->fresh()->stock_qty)->toBe(2050.0 + 5 * 3000);

    \App\Services\ScheduledNotices::run('suppliers', \Carbon\CarbonImmutable::now());
    expect(\Illuminate\Support\Facades\DB::table('notifications')->where('event', 'supplier_payment_due')->where('subject', "payable:{$other->id}")->count())->toBe(0);

    $this->get('/goods-receipts')->assertInertia(fn ($p) => $p
        ->where('receipts.0.supplier', null)->where('receipts.0.store_name', 'Toko Sinar')->where('stats.top_supplier', 'Pasar Induk'));
    $this->get("/goods-receipts/{$other->id}")->assertInertia(fn ($p) => $p->where('receipt.store_name', 'Toko Sinar')->where('receipt.supplier_id', null));
});

it('needs the store name to post an other-store receipt but not to save the draft', function () {
    $gr = draftReceipt();
    $this->post("/goods-receipts/{$gr->id}/post", receiptPayload(['supplier_id' => 'other', 'idempotency_key' => (string) Str::uuid()]))
        ->assertSessionHasErrors(['store_name' => 'Enter the store name.']);
    expect($gr->fresh()->status)->toBe('draft');

    $this->put("/goods-receipts/{$gr->id}", receiptPayload(['supplier_id' => 'other']))->assertSessionHasNoErrors();
    expect($gr->fresh())->supplier_id->toBeNull()->store_name->toBe('');
    $this->get("/goods-receipts/{$gr->id}")->assertInertia(fn ($p) => $p->where('receipt.supplier_id', null)->where('receipt.store_name', ''));
});
