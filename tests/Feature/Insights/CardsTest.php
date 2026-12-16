<?php

use App\Models\Bundle;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Insights\Cards;
use App\Services\Insights\Forecast;
use App\Services\Insights\Params;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Collection;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 05:00', 'Asia/Jakarta')); // Monday
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->today = CarbonImmutable::parse('2026-12-14', 'Asia/Jakarta');
    openShift(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
    MenuItem::creating(fn ($i) => $i->created_at = '2026-01-01'); // on the menu for long
});

/** $days days of one order a day with these quantities. */
function daily(int $days, array $lines): void
{
    for ($i = 1; $i <= $days; $i++) {
        soldOrder(test()->today->subDays($i)->toDateString().' 12:00', $lines);
    }
}

/** @return Collection the built cards of one type */
function cards(string $type, array $params = [])
{
    $f = new Forecast(new Params(array_replace_recursive(['cards' => ['max' => 8]], $params)), test()->today);

    return collect(Cards::build($f, $f->items()))->where('type', $type)->values();
}

function movement(Ingredient $i, string $at, string $type, float $qty, float $balance, float $cost): void
{
    StockMovement::forceCreate(['ingredient_id' => $i->id, 'type' => $type, 'qty_change' => $qty, 'balance_after' => $balance, 'unit_cost' => $cost, 'created_at' => $at]);
}

it('counts the days until the stock is used up', function () {
    expect(Cards::daysLeft(18, [9, 9, 9]))->toBe(2.0) // the third day cannot be served
        ->and(Cards::daysLeft(20, [8, 0, 24, 24]))->toBe(2.5) // 20 − 8 − 0 = 12 of 24 on day 3
        ->and(Cards::daysLeft(0, [0, 5]))->toBe(1.0)
        ->and(Cards::daysLeft(-3, [5]))->toBe(0.0)
        ->and(Cards::daysLeft(10, [5, 5]))->toBeNull()
        ->and(Cards::daysLeft(10, [0, 0]))->toBeNull(); // not used at all
});

it('keeps the best card per type first, then the highest scores', function () {
    $c = fn (string $type, int $score) => ['type' => $type, 'score' => $score];
    $cards = [$c('risk', 90), $c('risk', 80), $c('info', 10), $c('warning', 50), $c('risk', 70)];

    expect(Cards::select($cards, 4))->toBe([$c('risk', 90), $c('warning', 50), $c('info', 10), $c('risk', 80)])->and(Cards::select($cards, 2))->toBe([$c('risk', 90), $c('warning', 50)])->and(Cards::select([], 4))->toBe([]);
});

it('finds two items often ordered together', function () {
    $burger = tap(dish('Burger', []))->update(['price' => 35000]);
    $orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    daily(30, [$orange->id => 1]);
    daily(18, [$burger->id => 1, $orange->id => 2]);
    daily(12, [$burger->id => 1]);

    $card = cards('opportunity')->sole();
    // Orange in 18 of 30 burger orders = 60%; burger in 18 of 48 orange orders = 37.5%, below 50%.
    // Score: 0.4 × 30 orders ÷ (30/7 weeks; capped at the 4 whole weeks of history) × 25.000 × 0.2 = 0.4 × 7.5 × 5.000 = 15.000.
    expect($card['payload'])->toBe(['template' => 'opportunity', 'facts' => ['menu_a' => 'Burger', 'menu_b' => 'Iced Orange', 'attach_pct' => 60, 'days' => 30],
        'money' => ['price_a' => 35000, 'price_b' => 25000, 'price_together' => 60000], 'numbers' => ['orders_a' => 30], 'ids' => ['menu_a' => $burger->id, 'menu_b' => $orange->id]])
        ->and($card['score'])->toBe(15000)->and($card['confidence'])->toBe('medium')
        ->and($card['title'])->toBe('60% of Burger orders also take Iced Orange')->and($card['body'])->toContain('30 orders')->toContain('Rp 60.000')->not->toContain(':');

    expect(cards('opportunity', ['cards' => ['attach_rate_min' => 0.61]]))->toBeEmpty()->and(cards('opportunity', ['cards' => ['attach_min_orders' => 31]]))->toBeEmpty()
        ->and(cards('opportunity', ['cards' => ['attach_min_orders' => 15]])[0]['confidence'])->toBe('high');

    // Already together in a bundle, one fixed and one as an option. An inactive or ended bundle does not count.
    $bundle = Bundle::create(['name' => 'B', 'price' => 1, 'days' => [1], 'is_active' => true]);
    $bundle->items()->create(['menu_item_id' => $burger->id, 'qty' => 1]);
    $bundle->groups()->create(['name' => 'Drink', 'pick' => 1])->options()->create(['menu_item_id' => $orange->id]);
    expect(cards('opportunity'))->toBeEmpty();
    $bundle->update(['ends_on' => '2026-12-13']);
    expect(cards('opportunity'))->toHaveCount(1);
});

it('warns about an ingredient that runs out, not about one nobody uses', function () {
    $cheese = stocked('Cheese', 15);
    $plenty = stocked('Bun', 500);
    stocked('Saffron', 0);
    $burger = tap(dish('Burger', [$cheese->id => 2, $plenty->id => 1]))->update(['price' => 10000]);
    Ingredient::whereKey($cheese->id)->update(['yield_pct' => 80, 'lead_time_days' => 1]);
    daily(28, [$burger->id => 4]);

    $card = cards('warning')->sole();
    // 4 burgers × 2 ÷ 80% = 10 a day; 15 lasts 1.5 days. This week (7 days from today) sells 4 × 10.000 a day: half of Tuesday and the 5 days after are lost = 5.5 × 40.000.
    expect($card['score'])->toBe(220000)->and($card['payload']['facts'])->toMatchArray(['ingredient' => 'Cheese', 'when' => 'tomorrow', 'runs_out_on' => '2026-12-15', 'days_left' => 1.5, 'order_by_date' => '2026-12-14'])
        ->and($card['payload']['numbers'])->toEqual(['daily_usage' => 10, 'stock' => 15])->and($card['confidence'])->toBe('low')->and($card['title'])->toBe('Cheese runs out tomorrow')
        ->and(cards('warning', ['stock' => ['danger_days' => 1]]))->toBeEmpty();

    // Four burgers already sold today: nothing more is expected today, so the stock starts with tomorrow.
    soldOrder('2026-12-14 04:30', [$burger->id => 4]);
    expect(cards('warning', ['stock' => ['danger_days' => 3]])->sole()['payload']['facts']['days_left'])->toBe(2.5);
});

it('warns when a margin fell, from the cost and price of 30 days ago', function () {
    $beef = stocked('Beef', 1000);
    $beef->forceFill(['avg_cost' => 6000])->save();
    $burger = tap(dish('Burger', [$beef->id => 1]))->update(['price' => 10000]);
    daily(42, [$burger->id => 2]);
    movement($beef, '2026-11-10 10:00', 'sale', -1, 9, 3000);
    movement($beef, '2026-11-11 10:00', 'goods_receipt', 9, 18, 5000); // average (9×3.000 + 9×5.000) ÷ 18 = 4.000
    movement($beef, '2026-11-12 10:00', 'return_void', 1, 19, 1); // repeats an old cost: ignored
    movement($beef, '2026-12-01 10:00', 'sale', -1, 18, 9999); // after the compared day

    $card = cards('risk')->sole();
    // 60% → 40%: a third less. Rp 2.000 a portion × 14 portions a week.
    expect($card['payload'])->toBe(['template' => 'risk_cost', 'facts' => ['menu' => 'Burger', 'margin_before_pct' => 60, 'margin_after_pct' => 40, 'margin_drop_pct' => 33, 'days' => 30, 'cause' => 'Beef', 'cause_pct' => 50],
        'money' => ['price_before' => 10000, 'price_after' => 10000, 'cost_before' => 4000, 'cost_after' => 6000], 'numbers' => [], 'ids' => ['menu' => $burger->id]])
        ->and($card['score'])->toBe(28000)->and($card['body'])->toContain('Rp 6.000')->not->toContain(':')
        ->and(cards('risk', ['cards' => ['margin_drop_pct' => 34]]))->toBeEmpty();
});

it('reads an old price without its options, and skips a margin it cannot derive', function () {
    $beef = stocked('Beef', 1000);
    $beef->forceFill(['avg_cost' => 4000])->save();
    $burger = tap(dish('Burger', [$beef->id => 1]))->update(['price' => 10000]);
    daily(42, [$burger->id => 2]);
    expect(cards('risk'))->toBeEmpty();
    $burger->update(['price' => 6000]); // 60% → 33%
    expect(cards('risk'))->toBeEmpty(); // no cost on record that long ago

    movement($beef, '2026-11-10 10:00', 'adjustment', 0, 10, 4000);
    DB::table('order_lines')->update(['unit_price' => 12000, 'options' => json_encode([['group' => 'G', 'choice' => 'C', 'delta' => 2000]])]);
    $card = cards('risk')->sole();
    expect($card['payload']['template'])->toBe('risk_price')->and($card['payload']['money']['price_before'])->toBe(10000)->and($card['payload']['facts'])->not->toHaveKey('cause');
});

it('derives a past cost from receipts alone when the first one found an empty store', function () {
    [$a, $b] = [stocked('A', 1), stocked('B', 1)];
    movement($a, '2026-11-01 10:00', 'goods_receipt', 10, 10, 100);
    movement($a, '2026-11-02 10:00', 'goods_receipt', 10, 20, 200);
    movement($b, '2026-11-01 10:00', 'goods_receipt', 10, 15, 100); // 5 were there at an unknown cost

    expect(Cards::costsAt(CarbonImmutable::parse('2026-11-14 04:00'), [$a->id, $b->id]))->toBe([$a->id => 150.0]);
});

it('tells the busiest day and a week far from its forecast', function () {
    $tea = tap(dish('Tea', []))->update(['price' => 1000]);
    for ($i = 1; $i <= 28; $i++) {
        $day = $this->today->subDays($i);
        soldOrder($day->toDateString().' 12:00', [$tea->id => $day->dayOfWeekIso === 6 ? 24 : 10]);
    }
    pastRun('2026-12-06', array_fill_keys(['2026-12-08', '2026-12-09'], 8000));
    [$week, $deviation] = cards('info')->sortByDesc('score')->values();

    // Average (6×10 + 24) ÷ 7 = 12.000; Saturday 24.000 is 100% above, Rp 12.000 more. Last week: 20.000 against 16.000 = +25%.
    expect($week['payload']['facts'])->toBe(['day' => 'Saturday', 'date' => '2026-12-19', 'above_pct' => 100])->and($week['score'])->toBe(12000)->and($week['body'])->toContain('Rp 24.000')
        ->and($deviation['payload'])->toMatchArray(['template' => 'above', 'facts' => ['diff_pct' => 25], 'money' => ['actual' => 20000, 'forecast' => 16000]])->and($deviation['score'])->toBe(4000)
        ->and(cards('info', ['cards' => ['deviation_pct' => 25]]))->toHaveCount(1);
});

it('keeps forecast cards back without enough history and never divides by zero', function () {
    expect(cards('info'))->toBeEmpty();
    $cheese = stocked('Cheese', 0);
    $burger = dish('Burger', [$cheese->id => 1]);
    daily(21, [$burger->id => 1, dish('Cola', [])->id => 1]);

    expect(cards('warning'))->toBeEmpty()->and(cards('info'))->toBeEmpty()->and(cards('opportunity', ['cards' => ['attach_min_orders' => 20]]))->toHaveCount(1);
});
