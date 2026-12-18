<?php

use App\Events\NotificationPushed;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use App\Services\Notify;
use App\Services\NotifyEvents;
use App\Services\OrderService;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->user = fn (string $role = 'Kasir', array $extra = []) => tap(User::factory()->create($extra), fn ($u) => $role && $u->assignRole($role));
    $this->owner = ($this->user)('Owner');
    $this->kasir = ($this->user)('Kasir');
    $this->dapur = ($this->user)('Dapur');
    $this->rows = fn (?User $u = null, ?string $event = null) => DB::table('notifications')->when($u, fn ($q) => $q->where('notifiable_id', $u->id))->when($event, fn ($q) => $q->where('event', $event))->get();
});

const PAYLOAD = ['title' => 'Stock opname waiting for approval', 'detail' => 'SO-0012 · counted by Budi', 'subject' => 'opname:12', 'action' => ['label' => 'Review', 'url' => '/stock-opname/12']];

it('sends an event to ticked roles, permission holders and the Owner for Bell events, once each', function () {
    Notify::event('qr_order_waiting', ['title' => 'New QR order']);
    expect(($this->rows)()->pluck('notifiable_id')->all())->toBe([$this->kasir->id]); // Popup events: ticked role only, the Owner is not added

    DB::table('notifications')->delete();
    $approver = ($this->user)('Dapur');
    $approver->givePermissionTo('stock.opname_approve'); // no role tick, but the acting permission
    Notify::event('opname_waiting', PAYLOAD);
    expect(($this->rows)()->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->owner->id, $approver->id])->sort()->values()->all())
        ->and(($this->rows)($this->dapur))->toHaveCount(0)
        ->and(($this->rows)($this->kasir))->toHaveCount(0);
});

it('does not send twice to a person who qualifies two ways, and skips inactive users', function () {
    $both = ($this->user)('Owner'); // Owner role + holds every permission + Bell
    ($this->user)('Owner', ['is_active' => false]);
    Notify::event('opname_waiting', PAYLOAD);

    expect(($this->rows)($both))->toHaveCount(1)->and(($this->rows)())->toHaveCount(2);
});

it('gives a new custom role no ticks and follows the saved matrix afterwards', function () {
    $barista = ($this->user)('', []);
    Role::create(['name' => 'Barista']);
    $barista->assignRole('Barista');
    $this->actingAs($this->owner)->put('/settings/notifications', matrixPayload(['qr_order_waiting' => ['Kasir']]))->assertRedirect();

    Notify::event('qr_order_waiting', ['title' => 'x']);
    expect(($this->rows)($barista))->toHaveCount(0)->and(($this->rows)($this->kasir))->toHaveCount(1);

    $this->put('/settings/notifications', matrixPayload(['qr_order_waiting' => ['Barista']]))->assertRedirect();
    Notify::event('qr_order_waiting', ['title' => 'y'], 'second');
    expect(($this->rows)($barista))->toHaveCount(1)->and(($this->rows)($this->kasir))->toHaveCount(1);
});

it('dedupes per recipient and key in the database', function () {
    Notify::event('opname_waiting', PAYLOAD, 'opname:12');
    Notify::event('opname_waiting', PAYLOAD, 'opname:12');
    Notify::event('opname_waiting', PAYLOAD, 'opname:13');
    expect(($this->rows)($this->owner))->toHaveCount(2);

    // Two processes racing past the application check still cannot both insert.
    $row = (array) ($this->rows)($this->owner)->first();
    expect(DB::table('notifications')->insertOrIgnore([[...$row, 'id' => (string) Str::uuid()]]))->toBe(0);
    expect(fn () => DB::table('notifications')->insert([[...$row, 'id' => (string) Str::uuid()]]))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

it('never breaks the caller, and reports the failure', function () {
    Exceptions::fake();
    Notify::event('no_such_event', ['title' => 'x']);
    Exceptions::assertReported(InvalidArgumentException::class);

    // A broken delivery inside a business transaction does not undo it.
    Event::listen(NotificationPushed::class, fn () => throw new RuntimeException('socket down'));
    DB::transaction(function () {
        Notify::event('opname_waiting', PAYLOAD);
        DB::table('settings')->insert(['key' => 'probe', 'value' => '1']);
    });
    expect(DB::table('settings')->where('key', 'probe')->exists())->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
});

it('waits for the commit and drops everything on rollback', function () {
    try {
        DB::transaction(function () {
            Notify::event('opname_waiting', PAYLOAD);
            expect(($this->rows)())->toHaveCount(0);
            throw new LogicException('rollback');
        });
    } catch (LogicException) {
    }
    expect(($this->rows)())->toHaveCount(0);

    DB::transaction(fn () => Notify::event('opname_waiting', PAYLOAD));
    expect(($this->rows)())->toHaveCount(1);
});

it('does not tell the person who did it where that is noise, and does where it is not', function () {
    $this->actingAs($this->owner);
    Notify::event('refund_done', ['title' => 'Refund']);   // skip_actor
    Notify::event('daily_summary', ['title' => 'Summary']); // not skipped
    expect(($this->rows)($this->owner)->pluck('event')->all())->toBe(['daily_summary']);
});

it('keeps only title, detail, subject and an internal link; strips what must not be stored', function () {
    Notify::event('opname_waiting', [...PAYLOAD, 'phone' => '0812345', 'pin' => '123456', 'detail' => 'ok', 'action' => ['label' => 'Go', 'url' => 'https://evil.example/x'], 'extra' => ['guest_phone' => '0811']]);
    Notify::event('opname_waiting', [...PAYLOAD, 'action' => ['label' => 'Go', 'url' => '//evil.example/x']], 'b');
    $rows = ($this->rows)($this->owner);
    expect($rows)->toHaveCount(2);
    foreach ($rows as $r) {
        expect($r->data)->not->toContain('0812345')->not->toContain('123456')->not->toContain('0811')->not->toContain('evil');
        expect(json_decode($r->data, true)['action'])->toBeNull()->and((bool) $r->needs_action)->toBeFalse();
    }
});

it('shows a link only to someone allowed to open the page', function () {
    $counter = ($this->user)('Dapur');
    $counter->givePermissionTo('stock.opname_approve'); // receives it...
    $counter->revokePermissionTo('stock.opname_approve');
    $counter->givePermissionTo('stock.opname');          // ...holds only the count permission, which may open the page
    Role::create(['name' => 'Peek'])->givePermissionTo(['reports.orders', 'pos.approve_refund']); // may open Orders, and is an approver (refund_done's acting permission)
    $peek = ($this->user)('Peek');
    Notify::event('opname_waiting', PAYLOAD);
    Notify::event('refund_done', ['title' => 'Refund', 'action' => ['label' => 'View', 'url' => '/orders']]);

    expect(json_decode(($this->rows)($this->owner, 'opname_waiting')->first()->data, true)['action']['url'])->toBe('/stock-opname/12');
    expect(json_decode(($this->rows)($peek, 'refund_done')->first()->data, true)['action'])->not->toBeNull();
    Setting::put('notify_matrix', array_map(fn () => ['Peek'], NotifyEvents::EVENTS));
    DB::table('notifications')->delete();
    Notify::event('opname_waiting', PAYLOAD, 'again');
    expect(json_decode(($this->rows)($peek, 'opname_waiting')->first()->data, true)['action'])->toBeNull(); // ticked role, no page permission: no link
});

it('closes "needs action" for everyone when the action is done', function () {
    Notify::event('opname_waiting', PAYLOAD);
    expect((bool) ($this->rows)($this->owner)->first()->needs_action)->toBeTrue();

    Event::fake([NotificationPushed::class]);
    Notify::done('opname:12');
    expect((bool) ($this->rows)($this->owner)->first()->needs_action)->toBeFalse();
    Event::assertDispatched(NotificationPushed::class, fn ($e) => $e->userId === $this->owner->id && $e->item === null);
});

it('lists, counts and marks only the signed-in user\'s own items', function () {
    Notify::event('opname_waiting', PAYLOAD);
    Notify::event('daily_summary', ['title' => 'Summary']);
    $mine = ($this->rows)($this->owner)->first();
    $theirs = ($this->rows)($this->kasir, 'qr_order_waiting');
    Notify::event('qr_order_waiting', ['title' => 'QR']);
    $theirs = ($this->rows)($this->kasir)->first();

    $this->actingAs($this->owner)->getJson('/notifications')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('unread', 2)->assertJsonPath('needs_action', 1);
    $this->postJson("/notifications/{$theirs->id}/read")->assertOk(); // someone else's: silently nothing
    expect(DB::table('notifications')->find($theirs->id)->read_at)->toBeNull();
    $this->postJson("/notifications/{$mine->id}/read")->assertOk()->assertJsonPath('unread', 1);
    $this->postJson('/notifications/read-all')->assertOk()->assertJsonPath('unread', 0)->assertJsonPath('needs_action', 1); // read does not close an action
    expect(DB::table('notifications')->find($theirs->id)->read_at)->toBeNull();

    $this->actingAs($this->kasir)->getJson('/notifications')->assertJsonCount(0, 'items'); // sound/popup-only items stay out of the bell list
    $this->getJson('/notifications?after='.urlencode(Carbon::now()->subMinute()->toIso8601String()))->assertJsonCount(1, "items")->assertJsonPath("items.0.popup", true);
    $this->getJson('/notifications')->assertOk();
    auth()->logout();
    $this->getJson('/notifications')->assertUnauthorized();
});

it('never replays old items to a device that wakes up: only fresh ones come back for sound and popups, the rest stays in the count', function () {
    foreach ([['old', Carbon::now()->subHours(2)], ['fresh', Carbon::now()->subSeconds(20)]] as [$k, $at]) {
        Notify::event('menu_sold_out', ['title' => "Sold out $k"], $k);
        DB::table('notifications')->where('dedupe_key', "menu_sold_out:$k")->update(['created_at' => $at]);
    }
    $long = urlencode(Carbon::now()->subHours(3)->toIso8601String());

    $r = $this->actingAs($this->kasir)->getJson("/notifications?after=$long")->assertOk();
    expect(collect($r->json('items'))->pluck('title')->all())->toBe(['Sold out fresh']);
    $r->assertJsonPath('unread', 2)->assertJsonStructure(['now']); // the server's clock is the next cursor; the old item is still counted (Kasir has it in the bell)
    // Asking from a later cursor never returns older things either.
    $this->getJson('/notifications?after='.urlencode(Carbon::now()->subSeconds(5)->toIso8601String()))->assertJsonCount(0, 'items');
});

it('keeps delivering to the others when a broadcast fails for one person, in events and in done()', function () {
    Exceptions::fake();
    $seen = [];
    Event::listen(NotificationPushed::class, function ($e) use (&$seen) {
        $seen[] = $e->userId;
        if ($e->userId === $this->kasir->id) {
            throw new RuntimeException('socket down');
        }
    });
    $second = ($this->user)('Kasir');
    foreach ([$this->kasir, $this->dapur, $second] as $u) {
        $u->givePermissionTo('stock.receive'); // may open the link, so the item is "needs action" for them
    }
    Notify::event('menu_sold_out', ['title' => 'Sold out', 'subject' => 's:1', 'action' => ['label' => 'Go', 'url' => '/stock/receive']]);

    expect(($this->rows)())->toHaveCount(4) // every row is saved
        ->and(collect($seen)->unique()->sort()->values()->all())->toBe(collect([$this->owner->id, $this->kasir->id, $this->dapur->id, $second->id])->sort()->values()->all());

    $seen = [];
    Notify::done('s:1');
    expect(collect($seen)->unique()->count())->toBe(4);
    Exceptions::assertReported(RuntimeException::class);
});

it('ignores items older than 30 days when reading, and prunes them', function () {
    Notify::event('opname_waiting', PAYLOAD);
    DB::table('notifications')->update(['created_at' => Carbon::now()->subDays(31)]);
    Notify::event('daily_summary', ['title' => 'Fresh']);

    $this->actingAs($this->owner)->getJson('/notifications')->assertJsonCount(1, 'items')->assertJsonPath('unread', 1);
    expect(($this->rows)())->toHaveCount(2);
    $this->artisan('notifications:prune')->assertSuccessful();
    expect(($this->rows)())->toHaveCount(1);
});

it('puts the counts on a full page load in one small query, and not on partial reloads', function () {
    Notify::event('opname_waiting', PAYLOAD);
    $this->actingAs($this->owner);
    DB::enableQueryLog();
    $this->get('/dashboard')->assertInertia(fn ($p) => $p->where('notifications.unread', 1)->where('notifications.needs_action', 1)->has('notifications.now'));
    expect(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "notifications"'))->count())->toBe(1);

    DB::flushQueryLog();
    $this->get('/pos', ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'pos/index', 'X-Inertia-Partial-Data' => 'incoming', 'X-Inertia-Version' => inertia()->getVersion()]);
    expect(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "notifications"'))->count())->toBe(0);
});

it('lets a user join only their own private channel', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => 'a']);
    app()->forgetInstance(Illuminate\Broadcasting\BroadcastManager::class);
    require base_path('routes/channels.php'); // the channels belong to the driver that was active when they were declared
    $this->actingAs($this->kasir);
    $auth = fn (int $id) => $this->post('/broadcasting/auth', ['channel_name' => "private-users.$id", 'socket_id' => '123.456']);

    $auth($this->kasir->id)->assertOk();
    $auth($this->owner->id)->assertForbidden();
});

it('fires the QR, ready and new-order events through the matrix', function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class]);
    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    $table = Table::create(['name' => 'T6', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
    $line = ['menu_item_id' => $burger->id, 'qty' => 2];

    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Rina', 'lines' => [$line]], null, (string) Str::uuid());
    $qr = ($this->rows)($this->kasir, 'qr_order_waiting')->first();
    expect($qr->in_bell)->toBeFalse()->and(json_decode($qr->data, true))->toMatchArray(['title' => 'New QR order · T6', 'sound' => true, 'popup' => true]);
    expect(json_decode($qr->data, true)['popup_actions'])->toHaveCount(2)->and($qr->data)->not->toContain('phone');
    expect(($this->rows)($this->dapur, 'qr_order_waiting'))->toHaveCount(0);

    OrderService::accept($order, $this->kasir);
    expect(($this->rows)($this->dapur, 'new_order_to_cook'))->toHaveCount(1)->and(($this->rows)($this->kasir, 'new_order_to_cook'))->toHaveCount(0);
    $this->actingAs($this->dapur);
    OrderService::advance($order, 'cooking', $this->dapur);
    OrderService::advance($order, 'ready', $this->dapur);
    expect(json_decode(($this->rows)($this->kasir, 'order_ready')->first()->data, true)['popup_actions'][0])->toMatchArray(['label' => 'Mark served', 'method' => 'post', 'data' => ['to' => 'served']]);
    expect(($this->rows)($this->dapur, 'order_ready'))->toHaveCount(0);

    // Unticked: nobody is told any more.
    $this->actingAs($this->owner)->put('/settings/notifications', matrixPayload(['qr_order_waiting' => [], 'new_order_to_cook' => [], 'order_ready' => [], 'bill_opened' => [], 'bill_items_added' => []]))->assertRedirect();
    DB::table('notifications')->delete();
    $again = OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Rina', 'lines' => [$line]], null, (string) Str::uuid());
    OrderService::accept($again, $this->kasir);
    expect(($this->rows)())->toHaveCount(0);
});

it('shares which sound/popup events the signed-in user receives (matrix, not a hard-coded role)', function () {
    $this->actingAs($this->kasir)->get('/dashboard')->assertInertia(fn ($p) => $p->where('notifications.receives', fn ($r) => collect($r)->contains('qr_order_waiting') && ! collect($r)->contains('new_order_to_cook')));
    $this->put('/settings/notifications', matrixPayload())->assertForbidden();
    $this->actingAs($this->owner)->put('/settings/notifications', matrixPayload(['new_order_to_cook' => ['Kasir']]));
    $this->actingAs($this->kasir)->get('/dashboard')->assertInertia(fn ($p) => $p->where('notifications.receives', fn ($r) => collect($r)->contains('new_order_to_cook')));
});

/** The whole matrix as the page sends it, starting from the design's defaults with overrides. */
function matrixPayload(array $override = [], array $limits = []): array
{
    return ['matrix' => [...collect(NotifyEvents::EVENTS)->map(fn ($e) => $e['roles'])->all(), ...$override], 'kitchen_late_minutes' => 12, 'notify_cash_difference' => 20000, 'notify_price_increase' => 10, 'notify_voids_per_shift' => 3, ...$limits];
}

it('saves the matrix and limits in one request, validated against the registry and roles', function () {
    $this->actingAs($this->owner);
    $this->put('/settings/notifications', matrixPayload([], ['kitchen_late_minutes' => 15, 'notify_cash_difference' => 50000, 'notify_price_increase' => 7, 'notify_voids_per_shift' => 5]))->assertRedirect()->assertSessionHasNoErrors();
    expect(Setting::get('kitchen_late_minutes'))->toBe(15)->and(NotifyEvents::limit('notify_cash_difference'))->toBe(50000)->and(NotifyEvents::limit('notify_price_increase'))->toBe(7)->and(NotifyEvents::limit('notify_voids_per_shift'))->toBe(5);
    $this->assertDatabaseHas('audit_logs', ['action' => 'settings.notifications_changed']);

    $this->put('/settings/notifications', matrixPayload(['nope' => ['Kasir']]))->assertSessionHasErrors('matrix');
    $this->put('/settings/notifications', matrixPayload(['order_late' => ['Ghost']]))->assertSessionHasErrors('matrix.order_late.0');
    $this->put('/settings/notifications', matrixPayload([], ['notify_voids_per_shift' => 0]))->assertSessionHasErrors('notify_voids_per_shift');
    $this->put('/settings/notifications', matrixPayload([], ['kitchen_late_minutes' => 999]))->assertSessionHasErrors('kitchen_late_minutes');
    expect(Setting::get('kitchen_late_minutes'))->toBe(15);

    // The settings page hands the matrix, every role (custom too) and the limits to permitted users only.
    Role::create(['name' => 'Barista']);
    $this->get('/settings')->assertInertia(fn ($p) => $p->where('can.notifications', true)->where('notifications.roles', ['Owner', 'Kasir', 'Dapur', 'Barista'])->where('notifications.limits.kitchen_late_minutes', 15)
        ->has('notifications.events', 20)->where('notifications.matrix.order_late', ['Kasir', 'Dapur']));
    $this->actingAs($this->kasir)->get('/settings')->assertInertia(fn ($p) => $p->where('can.notifications', false)->where('notifications', null));
});

it('never lets a failure while building the notice undo an order', function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class]);
    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    $table = Table::create(['name' => 'T6', 'area' => 'Main hall', 'seats' => 4]);
    openShift($this->kasir);
    Exceptions::fake();
    // Loading the lines for the text fails (nothing else reads them before the notice is built).
    Event::listen('eloquent.retrieved: '.App\Models\OrderLine::class, fn () => throw new RuntimeException('boom'));
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $table->id, 'guest_name' => 'Rina', 'lines' => [['menu_item_id' => $burger->id, 'qty' => 1]]], null, (string) Str::uuid());
    expect($order->exists)->toBeTrue()->and(App\Models\Order::count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});
