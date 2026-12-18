<?php

use App\Http\Requests\PayRequest;
use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuCategory;
use App\Models\Opname;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, UnitSeeder::class, MenuCategorySeeder::class]);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

function menuPayload(array $over = []): array
{
    return $over + [
        'menu_category_id' => MenuCategory::value('id'), 'name' => 'Latte', 'price' => 20000,
        'is_available' => true, 'show_in_qr' => true, 'allow_notes' => true,
    ];
}

/** No error message may look like a raw key such as "options.0.name". */
function expectNoRawKeys($response): void
{
    $messages = collect($response->json('errors'))->flatten();
    expect($messages)->not->toBeEmpty();
    $messages->each(fn ($m) => expect($m)->not->toMatch('/\w+\.\d+\./'));
}

it('names the option and choice position for a nameless choice', function () {
    $choice = fn ($n) => ['name' => $n, 'price_delta' => 0];
    $this->postJson('/menu', menuPayload(['option_groups' => [
        ['name' => 'Milk', 'min_select' => 0, 'max_select' => 1, 'choices' => [$choice('Oat'), $choice('Soy'), $choice('')]],
    ]]))->assertJsonValidationErrors(['option_groups.0.choices.2.name' => 'Choice 3 in option 1 needs a name.']);
});

it('says which recipe row of which choice lacks an ingredient', function () {
    $res = $this->postJson('/menu', menuPayload(['option_groups' => [
        ['name' => 'Milk', 'min_select' => 0, 'max_select' => 1, 'choices' => [
            ['name' => 'Oat', 'price_delta' => 0, 'recipe' => [['qty' => 5, 'unit_id' => Unit::value('id')]]],
        ]],
    ]]));
    $errors = collect($res->json('errors'))->flatten()->implode(' | ');
    expect($errors)->toContain('Choice 1 in option 1, row 1: pick an ingredient.');
});

it('names the purchase unit position in the ingredient sheet', function () {
    $this->postJson('/ingredients', ['name' => 'Beef', 'base_unit_id' => Unit::value('id'), 'yield_pct' => 100, 'min_stock' => 0, 'is_active' => true,
        'purchase_units' => [['name' => 'Bag', 'contains_qty' => 1, 'unit_id' => Unit::value('id')], ['name' => '', 'contains_qty' => 0]]])
        ->assertJsonValidationErrors([
            'purchase_units.1.name' => 'Purchase unit 2 needs a name.',
            'purchase_units.1.contains_qty' => 'Purchase unit 2: enter how much it holds, above 0.',
            'purchase_units.1.unit_id' => 'Purchase unit 2: pick a unit.',
        ]);
});

it('keeps raw keys out of every nested validation message', function () {
    $bad = [
        ['/menu', menuPayload(['recipe' => [['qty' => 0], ['ingredient_id' => 99999, 'qty' => 'y']], 'option_groups' => [
            ['name' => '', 'min_select' => 'a', 'max_select' => 0, 'choices' => []],
            ['name' => 'B', 'min_select' => 3, 'max_select' => 1, 'choices' => [['name' => '', 'price_delta' => 'x', 'recipe' => [['qty' => 0]]]]],
        ]])],
        ['/bundles', ['name' => 'Combo', 'price' => 1, 'days' => ['x'], 'items' => [['qty' => 0]], 'groups' => [['pick' => 0, 'options' => [['upcharge' => 'z']]]]]],
    ];
    foreach ($bad as [$url, $payload]) {
        expectNoRawKeys($this->postJson($url, $payload));
    }

    $this->post('/goods-receipts')->assertRedirect();
    $id = GoodsReceipt::latest('id')->value('id');
    expectNoRawKeys($this->postJson("/goods-receipts/$id/post", [
        'received_on' => '2026-12-12', 'idempotency_key' => (string) Str::uuid(), 'supplier_id' => null,
        'lines' => [['ingredient_id' => 'x', 'qty' => 0, 'price' => 'p']],
    ]));

    expectNoRawKeys($this->postJson('/stock-opname', ['scope' => 'items', 'ingredient_ids' => ['x']]));
    Ingredient::create(['name' => 'Beef', 'base_unit_id' => Unit::value('id')]);
    $this->post('/stock-opname', ['scope' => 'all'])->assertRedirect();
    $oid = Opname::latest('id')->value('id');
    expectNoRawKeys($this->putJson("/stock-opname/$oid", ['lines' => [['counted_qty' => -1]]]));

    $r = PayRequest::create('/', 'POST', ['line_ids' => ['x'], 'line_discounts' => [['value' => -1]], 'split' => ['parts' => 2, 'guest' => 1, 'units' => ['a']]]);
    $v = Validator::make($r->all(), $r->rules(), $r->messages());
    expect($v->fails())->toBeTrue();
    collect($v->errors()->all())->each(fn ($m) => expect($m)->not->toMatch('/\w+\.\d+\./'));
});
