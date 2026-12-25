<?php

use App\Http\Controllers\CustomerController;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\Customers;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta'); // Thursday, business day 10 Dec
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    alwaysOpen();
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->shift = ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->table = Table::create(['name' => 'T4', 'area' => 'Main hall', 'seats' => 4]);
});

function custQr(?string $phone, string $name = 'Budi', ?Table $table = null, ?string $device = null): Order
{
    $table ??= Table::create(['name' => 'T'.Str::random(5), 'area' => 'Main hall', 'seats' => 2]);

    return OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => $name, 'guest_phone' => $phone, 'device_id' => $device, 'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
}

function custTakeaway(string $name, ?string $phone = null): Order
{
    return OrderService::place(['type' => 'takeaway', 'guest_name' => $name, 'guest_phone' => $phone, 'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 2, 'choice_ids' => []]]], test()->kasir, (string) Str::uuid());
}

function custMake(string $name, string $phone, string $since = '2026-12-01 10:00'): Customer
{
    return Customer::forceCreate(['name' => $name, 'phone' => $phone, 'first_seen_at' => CarbonImmutable::parse($since, 'Asia/Jakarta')]);
}

/** A bill of the customer on a business day; paid ones have a payment row (refunded when asked), others stay open. */
function custVisit(Customer $c, string $date, int $total = 50000, string $status = 'paid', bool $refunded = false, string $time = '12:00'): Bill
{
    $bill = Bill::forceCreate(['number' => 'CB-'.Str::random(8), 'type' => 'takeaway', 'guest_name' => $c->name, 'guest_phone' => $c->phone ? '0'.substr($c->phone, 2) : null, 'status' => $status, 'business_date' => $date,
        'opened_at' => CarbonImmutable::parse("$date $time", 'Asia/Jakarta'), 'customer_id' => $c->id]);
    $status === 'paid' && DB::table('payments')->insert(['bill_id' => $bill->id, 'shift_id' => test()->shift->id, 'payment_method_id' => 1, 'user_id' => test()->kasir->id, 'idempotency_key' => (string) Str::uuid(),
        'subtotal' => $total, 'total' => $total, 'received' => $total, 'created_at' => CarbonImmutable::parse("$date 12:05", 'Asia/Jakarta'), 'refunded_at' => $refunded ? now() : null]);

    return $bill;
}

function custRows(?User $as = null, array $query = []): array
{
    return test()->actingAs($as ?? test()->owner)->get('/customers?'.http_build_query($query))->viewData('page')['props']['customers']['data'];
}

it('reads one phone number in every format', function (?string $raw, ?string $normal) {
    expect(Customers::normalizePhone($raw))->toBe($normal);
})->with([
    ['0812 3456 7890', '6281234567890'],
    ['0812-3456-7890', '6281234567890'],
    ['+62 812-3456-7890', '6281234567890'],
    ['+6281234567890', '6281234567890'],
    ['+62 0812 3456 7890', '6281234567890'],
    ['62 0812-3456-7890', '6281234567890'],
    ['6281234567890', '6281234567890'],
    ['+62 812 345 6789', '628123456789'],
    ['081234567', '6281234567'],
    ['(0812) 3456 7890', '6281234567890'],
    ['12', null],
    ['', null],
    [null, null],
]);

it('formats a stored number the way the design shows it, and masks it to the last four digits', function () {
    expect(Customers::format('6281277889900'))->toBe('0812 7788 9900')->and(Customers::mask('6281277889900'))->toBe('•••• 9900')->and(Customers::mask(null))->toBeNull();
});

it('creates a customer from a QR order with a phone and reuses it for the same number in any format', function () {
    $a = custQr('0812 3456 7890', 'Budi');
    $b = custQr('+6281234567890', 'Budi S.');
    $c = custQr('081234567891', 'Someone else');

    expect(Customer::count())->toBe(2)
        ->and($a->bill->fresh()->customer_id)->toBe($b->bill->fresh()->customer_id)->not->toBe($c->bill->fresh()->customer_id)
        ->and(Customer::firstWhere('phone', '6281234567890'))->name->toBe('Budi'); // the first name stays
});

it('never creates a customer from a name alone', function () {
    $q = custQr(null, 'Melati');
    $t = custTakeaway('Dimas');
    $bad = custTakeaway('Rina', '12');

    expect(Customer::count())->toBe(0)->and($q->bill->fresh()->customer_id)->toBeNull()->and($t->bill->customer_id)->toBeNull()->and($bad->bill->customer_id)->toBeNull();
});

it('creates a customer from a takeaway name with a phone at the cashier', function () {
    $o = custTakeaway('Dimas', '0857 1122 3344');

    expect(Customer::firstWhere('phone', '6285711223344'))->name->toBe('Dimas')->and($o->bill->fresh()->customer_id)->not->toBeNull();
});

it('keeps the phone unique in the database', function () {
    custMake('A', '6281234567890');
    Customer::forceCreate(['name' => 'Removed guest', 'phone' => null, 'first_seen_at' => now()]);
    Customer::forceCreate(['name' => 'Removed guest', 'phone' => null, 'first_seen_at' => now()]); // many removed rows are fine
    expect(Customer::count())->toBe(3);

    expect(fn () => custMake('B', '6281234567890'))->toThrow(UniqueConstraintViolationException::class);
});

it('backfills customers from existing bills and is safe to run again', function () {
    $bill = fn (string $phone, string $name, string $day) => Bill::forceCreate(['number' => 'OLD-'.Str::random(6), 'type' => 'takeaway', 'guest_name' => $name, 'guest_phone' => $phone, 'status' => 'paid', 'business_date' => $day, 'opened_at' => "$day 11:00:00"]);
    $late = $bill('0812-3456-7890', 'Budi', '2026-12-05');
    $early = $bill('+62 812 3456 7890', 'Budi', '2026-11-20');
    $other = $bill('0857 1122 3344', 'Dimas', '2026-12-01');
    $none = Bill::forceCreate(['number' => 'OLD-NONE', 'type' => 'takeaway', 'guest_name' => 'Melati', 'status' => 'paid', 'business_date' => '2026-12-02', 'opened_at' => '2026-12-02 11:00:00']);

    Customers::backfill();
    Customers::backfill();

    expect(Customer::count())->toBe(2)
        ->and($late->fresh()->customer_id)->toBe($early->fresh()->customer_id)->not->toBe($other->fresh()->customer_id)
        ->and($none->fresh()->customer_id)->toBeNull()
        ->and(Customer::firstWhere('phone', '6281234567890')->first_seen_at->format('Y-m-d'))->toBe('2026-11-20')
        ->and(Bill::whereNotNull('customer_id')->count())->toBe(3);
});

it('counts visits as business days with a paid bill, and spent as payments minus refunds', function () {
    $c = custMake('Arif Hasan', '6281277889900');
    custVisit($c, '2026-12-10', 49500);
    custVisit($c, '2026-12-10', 10000);              // same day: one visit, both paid
    custVisit($c, '2026-12-06', 172700);
    custVisit($c, '2026-12-05', 99000, refunded: true);   // a visit, but the money went back
    custVisit($c, '2026-12-04', 77000, status: 'open');   // unpaid: not a visit
    custVisit($c, '2026-12-03', 30000, status: 'cancelled');

    $row = custRows()[0];

    expect($row)->toMatchArray(['visits' => 3, 'spent' => 49500 + 10000 + 172700, 'per_visit' => (int) round(232200 / 3), 'last_day' => 'Today', 'regular' => false]);
});

it('marks a customer Regular from N visits in the last D days, with the boundaries counted as stated', function () {
    // 8 visits within 90 days; the 90-day window is today and the 89 days before it (10 Dec back to 12 Sep).
    $eight = custMake('Eight', '6281111111111');
    $seven = custMake('Seven', '6281111111112');
    $old = custMake('Old', '6281111111113');
    $edge = custMake('Edge', '6281111111114');
    foreach (range(0, 7) as $i) {
        custVisit($eight, CarbonImmutable::parse('2026-12-10')->subDays($i * 10)->toDateString());
    }
    foreach (range(0, 6) as $i) {
        custVisit($seven, CarbonImmutable::parse('2026-12-10')->subDays($i * 10)->toDateString());
    }
    foreach (range(0, 6) as $i) {
        custVisit($old, CarbonImmutable::parse('2026-12-10')->subDays($i * 10)->toDateString());
    }
    custVisit($old, '2026-09-11');  // 90 days ago: outside the window
    foreach (range(0, 6) as $i) {
        custVisit($edge, CarbonImmutable::parse('2026-12-10')->subDays($i * 10)->toDateString());
    }
    custVisit($edge, '2026-09-12');  // 89 days ago: inside, the 8th visit

    $by = collect(custRows())->keyBy('name');

    expect($by['Eight']['regular'])->toBeTrue()->and($by['Seven']['regular'])->toBeFalse()->and($by['Old']['regular'])->toBeFalse()->and($by['Old']['visits'])->toBe(8)->and($by['Edge']['regular'])->toBeTrue();
});

it('takes the Regular rule from the settings', function () {
    $c = custMake('Few', '6281111111111');
    custVisit($c, '2026-12-10');
    custVisit($c, '2026-12-09');
    expect(custRows()[0]['regular'])->toBeFalse();

    Setting::put('customer_regular_visits', 2);
    expect(custRows()[0]['regular'])->toBeTrue();

    Setting::put('customer_regular_days', 1);
    expect(custRows()[0]['regular'])->toBeFalse();
});

it('summarises customers, new this month, regulars and the repeat rate', function () {
    $a = custMake('A', '6281111111111', '2026-12-02 10:00');
    $b = custMake('B', '6281111111112', '2026-11-20 10:00');
    custMake('C', '6281111111113', '2026-12-09 10:00'); // never paid
    custVisit($a, '2026-11-02');
    custVisit($a, '2026-12-09'); // 37 days later: too late to count as coming back
    custVisit($b, '2026-11-20');
    custVisit($b, '2026-12-10'); // 20 days later: came back

    $s = $this->actingAs($this->owner)->get('/customers')->viewData('page')['props']['summary'];

    expect($s)->toMatchArray(['customers' => 3, 'new_month' => 0, 'regulars' => 0, 'month_name' => 'December', 'repeat_rate' => 50]);
});

it('counts as new this month the customers whose first paid bill falls in the month', function () {
    custVisit(custMake('Old', '6281111111121', '2026-12-02 10:00'), '2026-11-15'); // first seen this month, first paid last month
    custVisit(custMake('Fresh', '6281111111122', '2026-11-20 10:00'), '2026-12-05'); // first paid this month
    custMake('Never', '6281111111123', '2026-12-03 10:00');

    expect($this->actingAs($this->owner)->get('/customers')->viewData('page')['props']['summary']['new_month'])->toBe(1);
});

it('searches a phone typed as +62 0812', function () {
    custVisit(custMake('Dimas Putra', '6285711223344'), '2026-12-10');

    expect(collect(custRows(query: ['q' => '+62 0857 1122']))->pluck('name')->all())->toBe(['Dimas Putra']);
});

it('filters by regulars, last visit and a search on name or phone in any format', function () {
    $reg = custMake('Kevin Tan', '6287855667788');
    $new = custMake('Dimas Putra', '6285711223344');
    foreach (range(0, 7) as $i) {
        custVisit($reg, CarbonImmutable::parse('2026-12-10')->subDays($i)->toDateString());
    }
    custVisit($new, '2026-10-01');

    expect(collect(custRows(query: ['tab' => 'regulars']))->pluck('name')->all())->toBe(['Kevin Tan'])
        ->and(collect(custRows(query: ['seen' => '30']))->pluck('name')->all())->toBe(['Kevin Tan'])
        ->and(collect(custRows(query: ['seen' => '90']))->pluck('name')->all())->toBe(['Kevin Tan', 'Dimas Putra'])
        ->and(collect(custRows(query: ['q' => 'dimas']))->pluck('name')->all())->toBe(['Dimas Putra'])
        ->and(collect(custRows(query: ['q' => '0857 1122']))->pluck('name')->all())->toBe(['Dimas Putra'])
        ->and(collect(custRows(query: ['q' => '+62857']))->pluck('name')->all())->toBe(['Dimas Putra'])
        ->and(custRows(query: ['q' => 'nobody']))->toBe([]);
});

it('shows favourite items and recent visits of paid bills only', function () {
    $c = custMake('Arif', '6281277889900');
    $bill = custVisit($c, '2026-12-10', 49500);
    $order = Order::forceCreate(['bill_id' => $bill->id, 'number' => '#C1', 'source' => 'cashier', 'status' => 'served']);
    $order->lines()->forceCreate(['menu_item_id' => $this->burger->id, 'name' => 'Cheese Burger', 'qty' => 3, 'unit_price' => 35000, 'options' => [], 'choice_ids' => []]);
    $order->lines()->forceCreate(['menu_item_id' => $this->burger->id, 'name' => 'Iced Orange', 'qty' => 1, 'unit_price' => 25000, 'options' => [], 'choice_ids' => []]);
    $order->lines()->forceCreate(['menu_item_id' => $this->burger->id, 'name' => 'Voided', 'qty' => 9, 'unit_price' => 1, 'options' => [], 'choice_ids' => [], 'voided_at' => now()]);

    $row = custRows()[0];

    expect($row['favourites'])->toBe([['name' => 'Cheese Burger', 'qty' => 3], ['name' => 'Iced Orange', 'qty' => 1]])
        ->and($row['recent_visits'])->toBe([['when' => 'Today, 12:00', 'where' => 'Takeaway', 'items' => '3x Cheese Burger, 1x Iced Orange', 'total' => 49500]])
        ->and($row['phone'])->toBe('0812 7788 9900');
});

it('does not run a query per customer on the list', function () {
    $count = function (int $n) {
        DB::table('bills')->update(['customer_id' => null]);
        Customer::query()->delete();
        foreach (range(1, $n) as $i) {
            $c = custMake("Guest $i", '62812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT));
            $bill = custVisit($c, '2026-12-10');
            $o = Order::forceCreate(['bill_id' => $bill->id, 'number' => "#N$n-$i", 'source' => 'cashier', 'status' => 'served']);
            $o->lines()->forceCreate(['menu_item_id' => $this->burger->id, 'name' => 'Cheese Burger', 'qty' => 1, 'unit_price' => 35000, 'options' => [], 'choice_ids' => []]);
        }
        $this->actingAs($this->owner)->get('/customers'); // warms the settings and permission caches
        $this->actingAs($this->owner)->get('/customers');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $res = $this->actingAs($this->owner)->get('/customers')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect($res->viewData('page')['props']['customers']['data'])->toHaveCount($n);

        return $queries;
    };

    $few = $count(2);
    $many = $count(20);

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(20);
});

it('removes personal data for good: customer and orders scrubbed, sales untouched, audited', function () {
    $order = custTakeaway('Arif Hasan', '0812 7788 9900');
    $paid = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    $customer = Customer::firstWhere('phone', '6281277889900');
    $customer->forceFill(['note' => 'Likes the window table'])->save();
    $sales = fn () => $this->actingAs($this->owner)->get('/reports/sales')->viewData('page')['props']['kpis'];
    $before = $sales();
    Illuminate\Support\Facades\DB::table('payments')->where('id', $paid->id)->update(['guest_name' => 'Arif']); // a split guest's name

    $this->actingAs($this->owner)->post("/customers/{$customer->id}/remove-data", ['confirm' => 'REMOVE'])->assertRedirect();

    $customer->refresh();
    $bill = $order->bill->fresh();
    expect($customer)->name->toBe('Removed guest')->phone->toBeNull()->note->toBeNull()->and($customer->anonymised_at)->not->toBeNull()
        ->and($bill)->guest_name->toBe('Removed guest')->guest_phone->toBeNull()->customer_id->toBe($customer->id)
        ->and($sales())->toBe($before)
        ->and($paid->fresh())->total->toBe($paid->total)->guest_name->toBeNull();
    $log = AuditLog::firstWhere('action', 'customer.personal_data_removed');
    expect($log)->user_id->toBe($this->owner->id)->subject_id->toBe($customer->id)
        ->and(json_encode($log->data))->not->toContain('Arif')->not->toContain('812');
    // The visit and the money stay on the record.
    expect(custRows()[0])->toMatchArray(['name' => 'Removed guest', 'phone' => null, 'removed' => true, 'visits' => 0 + 1, 'spent' => $paid->total]);
});

it('cannot remove personal data twice, nor without typing REMOVE', function () {
    $c = custMake('Arif', '6281277889900');
    $this->actingAs($this->owner);

    $this->post("/customers/{$c->id}/remove-data", ['confirm' => 'remove'])->assertSessionHasErrors('confirm');
    $this->post("/customers/{$c->id}/remove-data")->assertSessionHasErrors('confirm');
    expect($c->fresh()->name)->toBe('Arif');

    $this->post("/customers/{$c->id}/remove-data", ['confirm' => 'REMOVE'])->assertRedirect();
    $this->post("/customers/{$c->id}/remove-data", ['confirm' => 'REMOVE'])->assertStatus(422);
    $this->put("/customers/{$c->id}", ['name' => 'Back again', 'phone' => '0812 7788 9900'])->assertStatus(422); // no way back
    expect($c->fresh())->name->toBe('Removed guest')->phone->toBeNull()->and(AuditLog::where('action', 'customer.personal_data_removed')->count())->toBe(1);
});

it('does not match a removed customer by phone: the next order is a new customer', function () {
    $old = custTakeaway('Arif', '0812 7788 9900')->bill->customer_id;
    $this->actingAs($this->owner)->post("/customers/$old/remove-data", ['confirm' => 'REMOVE']);

    $new = custTakeaway('Arif', '0812 7788 9900')->bill->fresh();

    expect($new->customer_id)->not->toBe($old)->and(Customer::count())->toBe(2)->and(Customer::find($old)->phone)->toBeNull();
});

it('edits name, phone and note, with a normalised unique phone', function () {
    $a = custMake('Arif', '6281277889900');
    custMake('Joko', '6281322446688');
    $this->actingAs($this->owner);

    $this->put("/customers/{$a->id}", ['name' => 'Arif H.', 'phone' => '0813 2244 6688'])->assertSessionHasErrors('phone');
    $this->put("/customers/{$a->id}", ['name' => 'Arif H.', 'phone' => 'abc'])->assertSessionHasErrors('phone');
    $this->put("/customers/{$a->id}", ['name' => '', 'phone' => '0812 7788 9900'])->assertSessionHasErrors('name');
    $this->put("/customers/{$a->id}", ['name' => 'Arif H.', 'phone' => '+62 812 7788 9911', 'note' => 'No onion'])->assertRedirect();

    expect($a->fresh())->name->toBe('Arif H.')->phone->toBe('6281277889911')->note->toBe('No onion')
        ->and(json_encode(AuditLog::firstWhere('action', 'customer.updated')->data))->not->toContain('Arif');
});

it('keeps customers behind master.customers', function (string $role, int $status) {
    $c = custMake('Arif', '6281277889900');
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));

    $this->get('/customers')->assertStatus($status);
    $this->put("/customers/{$c->id}", ['name' => 'X', 'phone' => '0812 7788 9900'])->assertStatus($status === 200 ? 302 : $status);
    $this->post("/customers/{$c->id}/remove-data", ['confirm' => 'REMOVE'])->assertStatus($status === 200 ? 302 : $status);
    expect($status === 200 || $c->fresh()->name === 'Arif')->toBeTrue();
})->with([['Owner', 200], ['Kasir', 403], ['Dapur', 403]]);

it('grants the Customers permission to the Owner and Admin roles that already exist', function () {
    Role::findOrCreate('Admin', 'web')->syncPermissions(['pos.order']);
    $other = Role::findOrCreate('Supervisor', 'web')->syncPermissions(['pos.order']);
    Role::findByName('Owner')->revokePermissionTo('master.customers');

    (require database_path('migrations/2026_12_17_000003_grant_master_customers.php'))->up();

    expect(Role::findByName('Admin')->hasPermissionTo('master.customers'))->toBeTrue()
        ->and(Role::findByName('Owner')->hasPermissionTo('master.customers'))->toBeTrue()
        ->and($other->fresh()->hasPermissionTo('master.customers'))->toBeFalse();
});

it('shows the Customers item under Master Data to holders only', function () {
    $leaf = fn (User $u) => collect($this->actingAs($u)->get('/dashboard')->viewData('page')['props']['nav'])->firstWhere('title', 'Master Data')['children'] ?? [];
    $titles = fn (User $u) => collect($leaf($u))->pluck('title')->all();

    expect($titles($this->owner))->toContain('Customers')->and(array_search('Customers', $titles($this->owner)))->toBe(array_search('Users', $titles($this->owner)) + 1)
        ->and($titles($this->kasir))->not->toContain('Customers');
});

it('shows a phone elsewhere in full only to master.customers holders', function () {
    Role::findOrCreate('History viewer', 'web')->syncPermissions(['reports.orders']);
    $viewer = tap(User::factory()->create(), fn ($u) => $u->assignRole('History viewer'));
    $order = custTakeaway('Arif', '0812 7788 9900');
    PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 500000, (string) Str::uuid(), $this->kasir);
    $phone = fn (User $u) => $this->actingAs($u)->get('/orders')->viewData('page')['props']['orders']['data'][0]['phone'];

    expect($phone($viewer))->toBe('•••• 9900')->and($phone($this->kasir))->toBe('•••• 9900')->and($phone($this->owner))->toBe('0812 7788 9900');
});

it('counts a new customer on the first paid visit in the window, against yesterday in the same window', function () {
    $paid = fn (string $name, string $phone, string $day, string $time, string $status = 'paid') => custVisit(custMake($name, $phone), $day, status: $status, time: $time);
    $paid('T1', '6281111111111', '2026-12-10', '09:00');
    $paid('T2', '6281111111112', '2026-12-10', '04:00');
    $paid('T3', '6281111111113', '2026-12-10', '11:00');
    $paid('Late last night', '6281111111114', '2026-12-10', '03:59');   // the previous business day
    $paid('Unpaid', '6281111111118', '2026-12-10', '10:00', 'open');     // an unpaid first order does not count
    $paid('Rejected', '6281111111119', '2026-12-10', '10:00', 'cancelled');
    $returning = custMake('Returning', '6281111111120');
    custVisit($returning, '2026-12-05');
    custVisit($returning, '2026-12-10', time: '10:00');                  // first paid visit was earlier
    $paid('Y1', '6281111111115', '2026-12-09', '05:00');
    $paid('Y2', '6281111111116', '2026-12-09', '11:59');
    $paid('Y after the window', '6281111111117', '2026-12-09', '13:00');

    $stat = fn () => $this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['stats']['customers'];

    expect($stat())->toBe(['value' => 3, 'change_pct' => null, 'change' => 1]); // under 5 yesterday: a plain difference. Yesterday 04:00 to 12:00: Y1 and Y2, and 'Late last night' (03:59 is still day 9)
});

it('leaves a removed customer removed when an edit arrives late', function () {
    $c = custMake('Arif', '6281277889900');
    $stale = Customer::find($c->id);
    $this->actingAs($this->owner)->post("/customers/{$c->id}/remove-data", ['confirm' => 'REMOVE']);

    $request = Request::create('/customers/'.$c->id, 'PUT', ['name' => 'Arif', 'phone' => '0812 7788 9900']);
    $request->setUserResolver(fn () => $this->owner);

    expect(fn () => app(CustomerController::class)->update($request, $stale))->toThrow(HttpException::class);
    expect($c->fresh())->name->toBe('Removed guest')->phone->toBeNull();
});

it('makes a new customer when the phone belonged to one that was removed', function () {
    $old = custTakeaway('Arif', '0812 7788 9900')->bill->customer_id;
    $this->actingAs($this->owner)->post("/customers/$old/remove-data", ['confirm' => 'REMOVE']);

    $bill = custTakeaway('Arif', '0812 7788 9900')->bill->fresh();
    Customers::link($bill); // linking again never reaches the removed row

    expect($bill->customer_id)->not->toBe($old)->and(Customer::find($bill->customer_id)->anonymised_at)->toBeNull()
        ->and(Bill::whereIn('customer_id', Customer::whereNotNull('anonymised_at')->pluck('id'))->where('id', $bill->id)->exists())->toBeFalse();
});

it('rejects letters and other junk in the edit phone with 422', function (string $phone) {
    $c = custMake('Arif', '6281277889900');

    $this->actingAs($this->owner)->putJson("/customers/{$c->id}", ['name' => 'Arif', 'phone' => $phone])->assertStatus(422)->assertJsonValidationErrors('phone');
    expect($c->fresh()->phone)->toBe('6281277889900');
})->with(['0812abc7788', 'abc', '12345', '+1 415 555 0100', '0812 7788']);

it('agrees with the guest QR phone field: whatever the form accepts becomes a customer', function (string $phone, bool $ok) {
    $c = custMake('Arif', '6281277889900');
    $form = $this->actingAs($this->owner)->putJson("/customers/{$c->id}", ['name' => 'Arif', 'phone' => $phone]);
    $qr = preg_match(Customers::PHONE_RULE, $phone) === 1;

    expect($qr)->toBe($ok);
    $ok ? $form->assertRedirect() : $form->assertStatus(422);
    $ok && expect(Customers::normalizePhone($phone))->not->toBeNull()->and($c->fresh()->phone)->toBe(Customers::normalizePhone($phone));
})->with([
    ['+627654321', true],        // +62 and 7 digits: the shortest
    ['+6276543210123', true],
    ['+6276543210123456', false],  // 14 digits after +62
    ['0812345678', true],        // 08 and 7 more... shortest after 08 is 7 digits (9 in all)
    ['081234567', true],
    ['08123456', false],
    ['08'.'1234567890123', true], // 08 and 13 digits: the longest
    ['08'.'12345678901234', false],
]);

/** A dine-in order entered at the cashier, through the POS route. */
function custDineIn(string $name, ?string $phone, Table $table)
{
    return test()->actingAs(test()->kasir)->post('/orders', ['idempotency_key' => (string) Str::uuid(), 'type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => $name, 'guest_phone' => $phone,
        'lines' => [['menu_item_id' => test()->burger->id, 'qty' => 1, 'choice_ids' => []]]]);
}

it('creates a customer from a dine-in order at the cashier when a phone is given, and none without', function () {
    custDineIn('Fakhri', '081277889900', $this->table)->assertSessionHasNoErrors();
    custDineIn('Budi', null, Table::create(['name' => 'T5', 'area' => 'Main hall', 'seats' => 2]))->assertSessionHasNoErrors();
    custDineIn('Ayu', '12345', Table::create(['name' => 'T6', 'area' => 'Main hall', 'seats' => 2]))->assertSessionHasErrors('guest_phone');

    expect(Customer::sole()->only('name', 'phone'))->toBe(['name' => 'Fakhri', 'phone' => '6281277889900'])
        ->and(Bill::firstWhere('table_id', $this->table->id)->customer_id)->toBe(Customer::sole()->id);
});

it('links an open bill to a customer when its guest gives a phone later, at the cashier or by QR from the phone that ordered', function (string $via) {
    $via === 'cashier' ? custDineIn('Fakhri', null, $this->table) : custQr(null, 'Fakhri', $this->table, 'fakhri-phone');
    expect(Customer::count())->toBe(0);

    $via === 'cashier' ? custDineIn('Fakhri', '081277889900', $this->table)->assertSessionHasNoErrors() : custQr('081277889900', ' fakhri ', $this->table, 'fakhri-phone');

    $bill = Bill::sole();
    expect($bill->guest_phone)->toBe('081277889900')->and($bill->customer_id)->toBe(Customer::sole()->id)->and($bill->orders()->count())->toBe(2);
})->with(['cashier', 'qr']);

it('never puts a friend\'s phone on the bill guest, nor replaces a phone already given', function () {
    custDineIn('Fakhri', null, $this->table);
    custQr('081200000001', 'Rafi', $this->table); // a friend at the same table
    expect(Customer::count())->toBe(0)->and(Bill::sole()->guest_phone)->toBeNull();

    // Typing the bill's name (shown to anyone at the table) on another phone attaches nothing.
    custQr('081299999999', 'Fakhri', $this->table, 'stranger-phone');
    expect(Customer::count())->toBe(0)->and(Bill::sole()->guest_phone)->toBeNull();

    custDineIn('Fakhri', '081277889900', $this->table);
    custQr('081200000002', 'Fakhri', $this->table);
    expect(Customer::sole()->phone)->toBe('6281277889900')->and(Bill::sole()->guest_phone)->toBe('081277889900');
});

it('shows the POS the phone on a table\'s open bill, masked for a cashier', function () {
    custDineIn('Fakhri', '081277889900', $this->table);

    $this->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.guest', 'Fakhri')->where('tables.0.phone', '•••• 9900'));
    $this->actingAs($this->owner)->get('/pos')->assertInertia(fn ($p) => $p->where('tables.0.phone', '081277889900'));
});
