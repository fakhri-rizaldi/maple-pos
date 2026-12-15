<?php

use App\Models\Order;
use App\Models\StockMovement;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')); // may see Order History, not export
    ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->n = 0;
});

/** A paid dine-in order (2 × burger = 70.000, Rp 77.000 with tax). */
function csvOrder(string $guest = 'Rafi', bool $pay = true): Order
{
    $table = Table::create(['name' => 'Table '.++test()->n, 'area' => 'Main', 'seats' => 4]);
    $o = OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => $guest, 'guest_phone' => '081234567890', 'lines' => [
        ['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []],
    ]], test()->kasir, (string) Str::uuid());
    $pay && PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 200000, (string) Str::uuid(), test()->kasir);

    return $o;
}

/** The streamed body, and its rows parsed back. */
function csvBody($response): string
{
    $response->assertOk();

    return $response->streamedContent();
}

function csvRows(string $body): array
{
    return array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", substr($body, 3)), fn ($l) => $l !== ''));
}

it('exports order history as UTF-8 with a BOM, headers, integer money and no phone numbers', function () {
    csvOrder('Rafi');
    $res = $this->actingAs($this->owner)->get('/orders/export');
    $body = csvBody($res);

    expect($body)->toStartWith("\xEF\xBB\xBF")
        ->and($res->headers->get('content-disposition'))->toContain('order-history-2026-12-10_2026-12-10.csv')
        ->and($body)->not->toContain('081234567890');
    $rows = csvRows($body);
    expect($rows[0])->toBe(['Order', 'Bill', 'Business date', 'Time', 'Type', 'Table / pickup', 'Customer', 'Items', 'Status', 'Payment method', 'Total (Rp)'])
        ->and($rows[1][2])->toBe('2026-12-10')->and($rows[1][3])->toBe('08:00')->and($rows[1][5])->toBe('Table 1')
        ->and($rows[1][8])->toBe('completed')->and($rows[1][10])->toBe('77000');
});

it('respects the order history filters', function () {
    csvOrder('Rafi');
    csvOrder('Dimas', false);
    Carbon::setTestNow('2026-12-09 12:00:00 Asia/Jakarta');
    csvOrder('Yesterday');
    Carbon::setTestNow('2026-12-10 08:00:00 Asia/Jakarta');

    $names = fn (array $q) => array_column(array_slice(csvRows(csvBody($this->actingAs($this->owner)->get('/orders/export?'.http_build_query($q)))), 1), 6);
    expect($names([]))->toEqualCanonicalizing(['Rafi', 'Dimas'])
        ->and($names(['status' => 'open']))->toBe(['Dimas'])
        ->and($names(['q' => 'rafi']))->toBe(['Rafi'])
        ->and($names(['date' => 'yesterday']))->toBe(['Yesterday'])
        ->and($names(['date' => 'last7']))->toHaveCount(3);
});

it('quotes commas, quotes and newlines, and neutralises formulas in text only', function () {
    $o = csvOrder('Rafi');
    $o->bill->update(['guest_name' => "Budi, \"the\" boss\nline two"]);
    $f = csvOrder('=SUM(A1)');
    $body = csvBody($this->actingAs($this->owner)->get('/orders/export'));

    expect($body)->toContain("\"Budi, \"\"the\"\" boss\nline two\"")->and($body)->toContain("'=SUM(A1)");
    $ledger = StockMovement::forceCreate(['ingredient_id' => stocked('-Beef', 10)->id, 'type' => 'adjustment', 'qty_change' => -200, 'balance_after' => 10, 'unit_cost' => 120, 'note' => '@x']);
    $line = csvRows(csvBody($this->actingAs($this->owner)->get('/stock-history/export')))[1];
    expect($line[2])->toBe("'-Beef")->and($line[6])->toBe('-200')->and($line[8])->toBe('-24000'); // quantity and value stay numeric
});

it('exports stock history with the type and ingredient filters', function () {
    $beef = stocked('Beef', 10);
    $egg = stocked('Egg', 10);
    StockMovement::forceCreate(['ingredient_id' => $beef->id, 'type' => 'goods_receipt', 'qty_change' => 5, 'balance_after' => 15, 'unit_cost' => 100]);
    StockMovement::forceCreate(['ingredient_id' => $egg->id, 'type' => 'waste_void', 'qty_change' => -1, 'balance_after' => 9, 'unit_cost' => 100]);
    $res = $this->actingAs($this->owner)->get('/stock-history/export');
    $rows = csvRows(csvBody($res));

    expect($rows[0])->toBe(['Date', 'Time', 'Ingredient', 'Unit', 'Type', 'Reference', 'Qty change', 'Balance after', 'Value (Rp)', 'User'])
        ->and($res->streamedContent())->toStartWith("\xEF\xBB\xBF")->and($rows)->toHaveCount(3)
        ->and(csvRows(csvBody($this->actingAs($this->owner)->get('/stock-history/export?type=waste')))[1][2])->toBe('Egg')
        ->and(csvRows(csvBody($this->actingAs($this->owner)->get('/stock-history/export?ingredient_id='.$beef->id)))[1][2])->toBe('Beef');
});

it('exports the sales report in sections for the selected range', function () {
    csvOrder();
    $body = csvBody($this->actingAs($this->owner)->get('/reports/sales/export?range=today'));
    $rows = csvRows($body);
    $find = fn (string $k) => collect($rows)->firstWhere(0, $k);

    expect($body)->toStartWith("\xEF\xBB\xBF")->and($body)->toContain("\n\n\"By day\"\n")->and($body)->toContain("\n\n\"By hour\"\n")->and($body)->toContain("\n\n\"Top items by quantity\"\n")
        ->and($find('Total')[1])->toBe('77000')->and($find('Orders')[1])->toBe('1')->and($find('Cheese Burger'))->toBe(['Cheese Burger', '2', '70000']);
    $this->actingAs($this->owner)->get('/reports/sales/export?range=custom&from=2026-12-01&to=2026-12-09')->assertOk();
    expect($this->actingAs($this->owner)->get('/reports/sales/export?range=custom&from=2026-12-09&to=2026-12-01'))->assertSessionHasErrors('to');
});

it('forbids export without the reports.export permission', function () {
    foreach (['/orders/export', '/reports/sales/export', '/stock-history/export'] as $url) {
        $this->actingAs($this->kasir)->get($url)->assertForbidden();
    }
    $nobody = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    $this->actingAs($nobody)->get('/stock-history/export')->assertForbidden();
});

it('streams a larger ledger completely', function () {
    $i = stocked('Flour', 0);
    StockMovement::insert(array_map(fn ($n) => ['ingredient_id' => $i->id, 'type' => 'adjustment', 'qty_change' => 1, 'balance_after' => $n, 'unit_cost' => 10, 'created_at' => now()], range(1, 1200)));
    $res = $this->actingAs($this->owner)->get('/stock-history/export');

    expect($res->baseResponse)->toBeInstanceOf(StreamedResponse::class)
        ->and(csvRows(csvBody($res)))->toHaveCount(1201);
});

it('writes tiny stock quantities as plain decimals and labels a multi-day hour section', function () {
    StockMovement::forceCreate(['ingredient_id' => stocked('Salt', 1)->id, 'type' => 'adjustment', 'qty_change' => -0.001, 'balance_after' => 0.5, 'unit_cost' => 1]);
    $line = csvRows(csvBody($this->actingAs($this->owner)->get('/stock-history/export')))[1];
    $hours = fn (string $q) => collect(csvRows(csvBody($this->actingAs($this->owner)->get("/reports/sales/export?$q"))))->pluck(0)->filter(fn ($c) => str_starts_with($c, 'By hour'))->values()->all();

    expect($line[6])->toBe('-0.001')->and($line[7])->toBe('0.5')
        ->and($hours('range=today'))->toBe(['By hour'])->and($hours('range=month'))->toBe(['By hour (all days combined)']);
});
