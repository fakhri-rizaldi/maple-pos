<?php

use App\Models\Bill;
use App\Models\Customer;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Table;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\Notify;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 13:00', 'Asia/Jakarta'));
    $this->seed(DemoSeeder::class);
    $this->tazrin = User::firstWhere('username', 'tazrin');
    $this->host = parse_url(config('app.url'), PHP_URL_HOST);
    $this->sell = function (string $table, int $qty = 2, ?string $phone = null, bool $pay = true) {
        $o = OrderService::place(['type' => 'dine_in', 'table_id' => Table::firstWhere('name', $table)->id, 'guest_name' => 'Real Guest', 'guest_phone' => $phone,
            'lines' => [['menu_item_id' => MenuItem::firstWhere('name', 'Cheese Burger')->id, 'qty' => $qty, 'choice_ids' => []]]], $this->tazrin, (string) Str::uuid());
        $pay && PaymentService::pay($o->bill, $o->lines->modelKeys(), [], null, 1_000_000, (string) Str::uuid(), $this->tazrin);

        return $o;
    };
    $this->run = fn (?string $answer = null) => $this->artisan('maple:demo-today')->expectsQuestion("Type {$this->host} to delete them and fill today with demo sales", $answer ?? $this->host);
    // Every row of the tables that must not change.
    $this->rest = fn () => collect(['menu_items', 'menu_categories', 'option_groups', 'option_choices', 'recipe_lines', 'tables', 'customers', 'attendances', 'users', 'model_has_roles', 'role_has_permissions', 'settings', 'suppliers', 'goods_receipts', 'goods_receipt_lines', 'opnames', 'user_schedules', 'notifications'])
        // Notices about the deleted orders go with them; every other one stays.
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->when($t === 'notifications', fn ($q) => $q->where(fn ($q) => $q->whereNull('subject')->orWhere('subject', 'not like', 'order:%')))->get()->map(fn ($r) => json_encode($r))->sort()->values()->all()])->all();
    $this->stock = fn () => DB::table('ingredients')->orderBy('id')->get(['id', 'stock_qty', 'avg_cost'])->map(fn ($r) => (array) $r)->all();
});

afterEach(fn () => Carbon::setTestNow());

it('replaces today\'s sales, keeps yesterday\'s, and touches nothing else', function () {
    // Yesterday: a paid order that must survive.
    $s = ShiftService::open($this->tazrin, 100_000, (string) Str::uuid());
    $yesterday = ($this->sell)('T1', 1);
    ShiftService::close($s, $this->tazrin, ShiftService::expectedCash($s), null);
    AttendanceService::clockOut($this->tazrin);
    $stockBefore = ($this->stock)();

    // Today: the user's own trials, one paid (a customer with a phone) and one still open, in an open shift.
    Carbon::setTestNow(Carbon::parse('2026-12-16 22:20', 'Asia/Jakarta'));
    ShiftService::open($this->tazrin, 0, (string) Str::uuid());
    $mine = [($this->sell)('T2', 3, '081277889900'), ($this->sell)('T3', 2, pay: false)];
    Notify::event('daily_summary', ['title' => 'Real notice'], 'x');
    $rest = ($this->rest)();
    expect(($this->stock)())->not->toEqual($stockBefore);

    ($this->run)()->assertSuccessful();

    expect(Order::whereKey(collect($mine)->pluck('id'))->count())->toBe(0)
        ->and($yesterday->fresh())->not->toBeNull()->and($yesterday->bill->fresh()->status)->toBe('paid')->and(Shift::find($s->id))->not->toBeNull()
        ->and(($this->rest)())->toEqual($rest)                    // the customer, attendance, menu, notices...
        ->and(($this->stock)())->toEqual($stockBefore)            // ...and what the deleted orders took is back
        ->and(Customer::count())->toBe(1);

    $today = Bill::where('business_date', '2026-12-16');
    expect($today->count())->toBeGreaterThan(25)
        ->and((clone $today)->where('status', 'open')->count())->toBe(0)
        ->and(ShiftService::current())->toBeNull()
        ->and(Payment::where('created_at', '>', now())->count())->toBe(0)
        ->and(Order::where('created_at', '<', Carbon::parse('2026-12-16 10:00', 'Asia/Jakarta'))->where('id', '!=', $yesterday->id)->count())->toBe(0);
    // The menu is the one in the database, at its own prices.
    $prices = MenuItem::pluck('price', 'name');
    OrderLine::whereHas('order.bill', fn ($q) => $q->where('business_date', '2026-12-16'))->get()
        ->each(fn ($l) => expect($l->unit_price - collect($l->options)->sum('delta'))->toBe((int) $prices[$l->name]));

    // Every screen agrees on the day's money.
    $paid = (int) Payment::whereIn('bill_id', (clone $today)->pluck('id'))->whereNull('refunded_at')->sum('total');
    $this->actingAs(User::role('Owner')->first())->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('stats.revenue.value', $paid));
    $this->get('/reports/sales?range=today')->assertInertia(fn (Assert $p) => $p->where('breakdown.net', $paid));
    expect(Shift::where('opened_at', '>=', '2026-12-16')->get()->every(fn ($s) => $s->difference === 0))->toBeTrue();
});

it('can run again: the day is replaced, not doubled', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 21:00', 'Asia/Jakarta'));
    $stock = ($this->stock)();
    ($this->run)()->assertSuccessful();
    $first = Order::count();
    ($this->run)()->assertSuccessful();

    expect(Order::count())->toBe($first)->and(($this->stock)())->toEqual($stock);
});

it('changes nothing without the typed confirmation, with --check, or when it fails half way', function () {
    ShiftService::open($this->tazrin, 0, (string) Str::uuid());
    $o = ($this->sell)('T2');
    $all = fn () => [Order::count(), OrderLine::count(), Payment::count(), Shift::count(), Bill::count(), DB::table('stock_movements')->count(), ($this->stock)(), ($this->rest)()];
    Carbon::setTestNow(now()->setTime(20, 0));
    $before = $all();

    ($this->run)('yes')->assertFailed();
    $this->artisan('maple:demo-today', ['--check' => true])->assertSuccessful();
    expect($all())->toEqual($before);

    Table::query()->update(['is_active' => false]); // nothing to seat guests at: fails after the delete
    $before = $all();
    ($this->run)()->assertFailed();
    expect($all())->toEqual($before)->and($o->fresh())->not->toBeNull();
});

it('refuses before there is a day to show, and while a shift of an earlier day is open', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 10:40', 'Asia/Jakarta'));
    ($this->run)()->assertFailed();

    Carbon::setTestNow(Carbon::parse('2026-12-15 20:00', 'Asia/Jakarta'));
    ShiftService::open($this->tazrin, 0, (string) Str::uuid());
    Carbon::setTestNow(Carbon::parse('2026-12-16 20:00', 'Asia/Jakarta'));
    ($this->run)()->assertFailed();
    expect(Order::count())->toBe(0)->and(Shift::whereNull('closed_at')->count())->toBe(1);
});

it('leaves a table alone that still has a bill from an earlier day, sells only what is on the menu, and works with another tax', function () {
    Setting::put('tax_rate', 11);
    Setting::put('service_rate', 10);
    $s = ShiftService::open($this->tazrin, 0, (string) Str::uuid());
    $old = ($this->sell)('T1', 1, pay: false);
    ShiftService::close($s, $this->tazrin, 0, null);
    MenuItem::where('name', 'Cheese Burger')->update(['archived_at' => now()]);
    MenuItem::where('name', 'Garden Salad')->update(['is_available' => false]);

    Carbon::setTestNow(Carbon::parse('2026-12-16 18:00', 'Asia/Jakarta'));
    ($this->run)()->assertSuccessful();

    expect($old->bill->fresh())->status->toBe('open')->and($old->bill->orders()->count())->toBe(1)
        ->and(OrderLine::whereIn('name', ['Cheese Burger', 'Garden Salad'])->where('order_id', '!=', $old->id)->count())->toBe(0);
});

it('does not stop the demo history from being built, nor replay its orders', function () {
    config(['maple.demo_data' => true]);
    Carbon::setTestNow(Carbon::parse('2026-12-16 21:00', 'Asia/Jakarta'));
    ($this->run)()->assertSuccessful();
    $today = Order::count();
    $this->artisan('maple:demo-history', ['--days' => 1])->assertSuccessful();

    expect(Order::count())->toBeGreaterThan($today + 20)->and(DB::table('attendances')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
});

it('fills the day up to a later time when asked', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 10:15', 'Asia/Jakarta'));
    $ask = fn (string $until) => $this->artisan('maple:demo-today', ['--until' => $until]);

    $ask('4 sore')->assertFailed();
    $ask('16:00')->expectsQuestion("Type {$this->host} to delete them and fill today with demo sales", $this->host)->assertSuccessful();

    $paid = Payment::whereHas('bill', fn ($q) => $q->where('business_date', '2026-12-16'));
    expect((clone $paid)->where('created_at', '>', Carbon::parse('2026-12-16 14:00', 'Asia/Jakarta'))->exists())->toBeTrue()
        ->and((clone $paid)->where('created_at', '>', Carbon::parse('2026-12-16 16:00', 'Asia/Jakarta'))->exists())->toBeFalse()
        ->and(ShiftService::current())->toBeNull();
    // The cashier can still work today: the fake shift must not block a real one.
    ShiftService::open($this->tazrin, 0, (string) Str::uuid());
    expect(($this->sell)('T1')->exists)->toBeTrue();
});

it('runs on the next day too, keeping the demo sales of the day before', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 22:20', 'Asia/Jakarta'));
    ($this->run)()->assertSuccessful();
    $yesterday = Bill::where('business_date', '2026-12-16')->count();

    Carbon::setTestNow(Carbon::parse('2026-12-17 10:30', 'Asia/Jakarta'));
    $this->artisan('maple:demo-today', ['--until' => '16:00'])->expectsQuestion("Type {$this->host} to delete them and fill today with demo sales", $this->host)->assertSuccessful();

    expect(Bill::where('business_date', '2026-12-16')->count())->toBe($yesterday)
        ->and(Bill::where('business_date', '2026-12-17')->count())->toBeGreaterThan(10);
});
