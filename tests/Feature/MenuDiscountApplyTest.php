<?php

use App\Models\Bundle;
use App\Models\MenuDiscount;
use App\Models\OrderLine;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta'); // a Thursday
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->actingAs($this->kasir);
    openShift($this->kasir);
    $this->tea = stocked('Tea', 100);
    $this->icedTea = tap(dish('Iced Tea', [$this->tea->id => 1]))->update(['price' => 12000]);
    $this->cheap = tap(dish('Cheap', [$this->tea->id => 1]))->update(['price' => 4000]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
});

function promoFor($items, string $type, int $value, array $over = []): MenuDiscount
{
    $d = MenuDiscount::create($over + ['name' => 'Promo', 'type' => $type, 'value' => $value, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $d->items()->attach(collect($items)->map->id);

    return $d;
}

function promoOrder($item, int $qty = 1, array $choiceIds = [], ?User $by = null): OrderLine
{
    $data = ['type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $item->id, 'qty' => $qty, 'choice_ids' => $choiceIds]]];

    return OrderService::place($data, $by ?? test()->kasir, (string) Str::uuid())->lines->first();
}

it('gives a 0-priced item no promo', function () {
    $free = tap(dish('Free', [$this->tea->id => 1]))->update(['price' => 0]);
    promoFor([$free], 'percent', 20);

    expect(promoOrder($free))->menu_discount_id->toBeNull()->discount_amount->toBe(0)->discount_type->toBeNull();
});

it('stores a percent promo on the line', function () {
    $d = promoFor([$this->icedTea], 'percent', 20);
    $l = promoOrder($this->icedTea, 2);

    expect($l)->discount_type->toBe('percent')->discount_value->toBe(20)->discount_amount->toBe(4800)->menu_discount_id->toBe($d->id);
});

it('takes an Rp promo per unit, capped at the unit price', function () {
    promoFor([$this->cheap], 'amount', 5000);

    expect(promoOrder($this->cheap, 3))->discount_type->toBe('amount')->discount_amount->toBe(12000)->discount_value->toBe(12000);
});

it('applies the promo to price plus option deltas', function () {
    $c = $this->icedTea->optionGroups()->create(['name' => 'Size', 'min_select' => 0, 'max_select' => 1, 'sort' => 0])
        ->choices()->create(['name' => 'Large', 'price_delta' => 3000, 'sort' => 0, 'is_active' => true]);
    promoFor([$this->icedTea], 'percent', 10);

    expect(promoOrder($this->icedTea, 1, [$c->id]))->discount_amount->toBe(1500);
});

it('picks the largest rupiah on overlap, the lowest id on a tie', function () {
    $this->cheap->update(['price' => 25000]);
    $pct = promoFor([$this->cheap], 'percent', 10);
    $rp = promoFor([$this->cheap], 'amount', 3000);
    expect(promoOrder($this->cheap))->menu_discount_id->toBe($rp->id)->discount_amount->toBe(3000);

    $this->cheap->update(['price' => 40000]);
    expect(promoOrder($this->cheap))->menu_discount_id->toBe($pct->id)->discount_amount->toBe(4000);

    $this->cheap->update(['price' => 30000]); // 10% = 3.000 = Rp 3.000
    expect(promoOrder($this->cheap))->menu_discount_id->toBe($pct->id);
});

it('gives bundle lines no promo', function () {
    promoFor([$this->icedTea], 'percent', 20);
    $b = Bundle::create(['name' => 'Combo', 'price' => 9000, 'days' => [1, 2, 3, 4, 5, 6, 7]]);
    $b->items()->create(['menu_item_id' => $this->icedTea->id, 'qty' => 1]);
    $b->groups()->create(['name' => 'Drink', 'pick' => 1, 'sort' => 0])->options()->create(['menu_item_id' => $this->cheap->id, 'upcharge' => 0, 'sort' => 0]);
    $picks = ['groups' => [$b->groups()->first()->id => [['option_id' => $b->groups()->first()->options()->first()->id]]], 'choices' => [$b->items()->first()->id => []]];
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'bundles' => [['bundle_id' => $b->id, 'qty' => 1, 'picks' => $picks]]], $this->kasir, (string) Str::uuid());

    expect($order->lines->pluck('menu_discount_id')->filter())->toBeEmpty()->and($order->lines->sum('discount_amount'))->toBe(0);
});

it('ignores a promo outside its window or inactive', function () {
    promoFor([$this->icedTea], 'percent', 20, ['starts_at' => '18:00', 'ends_at' => '20:00']);
    promoFor([$this->icedTea], 'percent', 50, ['is_active' => false]);

    expect(promoOrder($this->icedTea))->menu_discount_id->toBeNull()->discount_amount->toBe(0);
});

it('keeps a QR order promo when it is accepted after the window ends', function () {
    promoFor([$this->icedTea], 'percent', 20, ['starts_at' => '11:00', 'ends_at' => '13:00']);
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Budi', 'lines' => [['menu_item_id' => $this->icedTea->id, 'qty' => 1]]], null, (string) Str::uuid());
    Carbon::setTestNow('2026-12-10 14:00:00 Asia/Jakarta');
    OrderService::accept($order, $this->kasir);

    expect($order->lines()->first())->discount_amount->toBe(2400);
});

it('leaves an earlier line unchanged when a promo is created later', function () {
    $l = promoOrder($this->icedTea);
    promoFor([$this->icedTea], 'percent', 20);

    expect($l->fresh())->menu_discount_id->toBeNull()->discount_amount->toBe(0);
});

it('splits a promo with the remainder so the parts add up', function () {
    $l = promoOrder($this->icedTea, 3);
    $l->forceFill(['discount_type' => 'percent', 'discount_value' => 8, 'discount_amount' => 4800])->save();
    $copy = OrderService::splitLine($l, 1);
    expect($copy->discount_amount)->toBe(1600)->and($l->fresh()->discount_amount)->toBe(3200)->and($copy->split_from_id)->toBe($l->id)->and($copy->discount_value)->toBe(8);

    $l2 = promoOrder($this->icedTea, 3);
    $l2->forceFill(['discount_type' => 'amount', 'discount_value' => 1000, 'discount_amount' => 1000])->save();
    $c2 = OrderService::splitLine($l2, 1);
    expect($c2->discount_amount)->toBe(333)->and($c2->discount_value)->toBe(333)->and($l2->fresh())->discount_amount->toBe(667)->discount_value->toBe(667);
});
