<?php

use App\Models\BillFeedback;
use App\Models\ItemRating;
use App\Models\Table;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->dapur = tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur'));
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    ShiftService::open($this->kasir, 0, (string) Str::uuid());
    $this->burger = tap(dish('Cheese Burger', []))->update(['price' => 35000]);
    $this->orange = tap(dish('Iced Orange', []))->update(['price' => 25000]);
    $this->cake = tap(dish('Cake', []))->update(['price' => 28000]);
    $this->table = Table::create(['name' => 'Meja 4', 'area' => 'Main hall', 'seats' => 4]);
});

/** A dine-in bill: burger + orange (+ cake, which is voided), paid unless told not to. */
function feedbackBill(bool $pay = true): BillFeedback
{
    $order = OrderService::place([
        'type' => 'dine_in', 'table_id' => test()->table->id, 'guest_name' => 'Dimas', 'guest_phone' => '081234567890',
        'lines' => array_map(fn ($i) => ['menu_item_id' => $i->id, 'qty' => 1, 'choice_ids' => []], [test()->burger, test()->orange, test()->cake]),
    ], test()->kasir, (string) Str::uuid());
    $cake = $order->lines->firstWhere('menu_item_id', test()->cake->id);
    OrderService::voidLines($order, [$cake->id], 'Changed mind', test()->kasir);
    $order->load('lines');
    $pay && PaymentService::pay($order->bill, $order->lines->whereNull('voided_at')->modelKeys(), [], null, 100000, (string) Str::uuid(), test()->kasir);

    return BillFeedback::forBill($order->bill->fresh());
}

function rate(string $token, array $ratings)
{
    return test()->postJson("/f/{$token}", ['ratings' => $ratings]);
}

it('keeps each cashier favourites to themselves and needs pos.order', function () {
    $this->actingAs($this->kasir)->put("/favourites/{$this->burger->id}")->assertNoContent();
    $this->actingAs($this->kasir)->put("/favourites/{$this->burger->id}")->assertNoContent(); // idempotent
    $other = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->actingAs($other)->put("/favourites/{$this->orange->id}")->assertNoContent();

    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('favourite_ids', [$this->burger->id]));
    $this->actingAs($this->kasir)->delete("/favourites/{$this->burger->id}")->assertNoContent();
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('favourite_ids', []));
    $this->actingAs($other)->get('/pos')->assertInertia(fn ($p) => $p->where('favourite_ids', [$this->orange->id]));

    $this->actingAs($this->dapur)->put("/favourites/{$this->burger->id}")->assertForbidden();
    $this->actingAs($this->dapur)->delete("/favourites/{$this->burger->id}")->assertForbidden();
    auth()->logout();
    $this->put("/favourites/{$this->burger->id}")->assertRedirect('/login');
});

it('opens the feedback page for a paid bill with each bought item once and no guest or money details', function () {
    $fb = feedbackBill();
    expect(strlen($fb->token))->toBeGreaterThanOrEqual(32)->and(BillFeedback::forBill($fb->bill)->token)->toBe($fb->token);

    $this->get("/f/{$fb->token}")->assertOk()->assertInertia(fn ($p) => $p->component('guest/feedback')->where('state', 'open')
        ->where('items.0.name', 'Cheese Burger')->where('items.1.name', 'Iced Orange')->has('items', 2) // the voided cake is not offered
        ->missing('table')->missing('order')->missing('bill'));
    $html = $this->get("/f/{$fb->token}")->getContent();
    expect($html)->not->toContain('Dimas')->not->toContain('081234567890')->not->toContain('Meja 4')->not->toMatch('/Rp\s?\d/');
});

it('takes the ratings once, then thanks', function () {
    $fb = feedbackBill();
    rate($fb->token, [['menu_item_id' => $this->burger->id, 'stars' => 5, 'comment' => '  <b>Great</b>  '], ['menu_item_id' => $this->orange->id, 'stars' => 3]])->assertRedirect();

    expect(ItemRating::count())->toBe(2)->and(ItemRating::firstWhere('menu_item_id', $this->burger->id)->only('stars', 'comment'))->toBe(['stars' => 5, 'comment' => '<b>Great</b>'])
        ->and(ItemRating::firstWhere('menu_item_id', $this->orange->id)->comment)->toBeNull();
    $this->get("/f/{$fb->token}")->assertInertia(fn ($p) => $p->where('state', 'sent')->has('items', 0));

    rate($fb->token, [['menu_item_id' => $this->burger->id, 'stars' => 1]])->assertJsonValidationErrors('ratings'); // reused
    expect(ItemRating::count())->toBe(2);
});

it('refuses wrong ratings and writes nothing', function () {
    $fb = feedbackBill();
    $row = fn ($id, $stars = 4, $comment = null) => ['menu_item_id' => $id, 'stars' => $stars, 'comment' => $comment];

    rate($fb->token, [$row($this->cake->id)])->assertJsonValidationErrors('ratings'); // voided
    rate($fb->token, [$row(999999)])->assertJsonValidationErrors('ratings'); // not on the bill
    rate($fb->token, [$row($this->burger->id), $row($this->cake->id)])->assertJsonValidationErrors('ratings'); // one bad row spoils all
    rate($fb->token, [$row($this->burger->id, 6)])->assertJsonValidationErrors('ratings.0.stars');
    rate($fb->token, [$row($this->burger->id, 0)])->assertJsonValidationErrors('ratings.0.stars');
    rate($fb->token, [$row($this->burger->id, 4, str_repeat('x', 201))])->assertJsonValidationErrors('ratings.0.comment');
    rate($fb->token, [$row($this->burger->id), $row($this->burger->id)])->assertJsonValidationErrors('ratings.0.menu_item_id');
    rate($fb->token, [])->assertJsonValidationErrors('ratings');
    expect(ItemRating::count())->toBe(0)->and($fb->fresh()->sent_at)->toBeNull();

    rate($fb->token, [$row($this->burger->id, 4, str_repeat('x', 200))])->assertRedirect();
});

it('does not open an unpaid, refunded or unknown link', function () {
    $unpaid = feedbackBill(false);
    $this->get("/f/{$unpaid->token}")->assertInertia(fn ($p) => $p->where('state', 'unpaid')->has('items', 0));
    rate($unpaid->token, [['menu_item_id' => $this->burger->id, 'stars' => 5]])->assertJsonValidationErrors('ratings');

    $order = OrderService::place(['type' => 'takeaway', 'guest_name' => 'Sari', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], $this->kasir, (string) Str::uuid());
    $p = PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    $fb = BillFeedback::forBill($order->bill);
    $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole(Role::create(['name' => 'Supervisor'])->givePermissionTo('pos.approve_refund')));
    $this->actingAs($this->kasir)->postJson("/payments/{$p->id}/refund", ['reason' => 'No', 'approver_username' => $manager->username, 'approver_pin' => '123456'])->assertRedirect();
    expect($p->fresh()->refunded_at)->not->toBeNull();
    auth()->logout();

    $closed = fn ($r) => $r->assertOk()->assertInertia(fn ($p) => $p->where('state', 'closed')->has('items', 0));
    $closed($this->get("/f/{$fb->token}"));
    $closed($this->get('/f/'.Str::random(40))); // a guess looks the same as a refund
    rate($fb->token, [['menu_item_id' => $this->burger->id, 'stars' => 5]])->assertJsonValidationErrors('ratings');
    rate(Str::random(40), [['menu_item_id' => $this->burger->id, 'stars' => 5]])->assertNotFound();
    expect(ItemRating::count())->toBe(0);
});

it('throttles the public page like the other guest routes', function () {
    $fb = feedbackBill();
    foreach (range(1, 60) as $i) {
        $this->get("/f/{$fb->token}")->assertOk();
    }
    $this->get("/f/{$fb->token}")->assertStatus(429);
});

it('links to the feedback page from the guest status page once the bill is paid', function () {
    $order = OrderService::place(['type' => 'dine_in', 'table_id' => $this->table->id, 'guest_name' => 'Dimas', 'device_id' => 'dimas-phone', 'lines' => [['menu_item_id' => $this->burger->id, 'qty' => 1, 'choice_ids' => []]]], null, (string) Str::uuid());
    OrderService::accept($order, $this->kasir);
    $status = fn () => $this->withCookie('maple_guest_device', 'dimas-phone')->get("/t/{$this->table->qr_token}/orders/{$order->id}");

    $status()->assertInertia(fn ($p) => $p->where('order.feedback_url', null)->where('order.bill_closed', false));
    expect(BillFeedback::count())->toBe(0);
    PaymentService::pay($order->bill, $order->lines->modelKeys(), [], null, 100000, (string) Str::uuid(), $this->kasir);
    // Paid: the page offers the rating, no longer "Order more" (the guest has left; a new guest at this table has their own bill).
    $status()->assertInertia(fn ($p) => $p->where('order.feedback_url', url('/f/'.BillFeedback::sole()->token))->where('order.bill_closed', true)); // made on first need
});

it('keeps the status page (and its link) of an earlier business day away from the ordering phone too', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 20:00', 'Asia/Jakarta'));
    $fb = feedbackBill();
    $fb->bill->orders()->update(['device_id' => 'dimas-phone']);
    $url = "/t/{$this->table->qr_token}/orders/{$fb->bill->orders()->value('id')}";
    $this->withCookie('maple_guest_device', 'dimas-phone');

    $this->travelTo(CarbonImmutable::parse('2026-12-15 03:59', 'Asia/Jakarta')); // still the same business day
    $this->get($url)->assertInertia(fn ($p) => $p->where('order.feedback_url', $fb->url()));
    $this->travelTo(CarbonImmutable::parse('2026-12-15 04:00', 'Asia/Jakarta'));
    $this->get($url)->assertNotFound();
});

it('takes no new ratings 7 days after the bill was closed', function () {
    $this->freezeTime();
    [$late, $sent] = [feedbackBill(), feedbackBill()];
    $row = [['menu_item_id' => $this->burger->id, 'stars' => 5]];
    rate($sent->token, $row)->assertRedirect();

    $this->travel(7 * 86400 - 1)->seconds();
    $this->get("/f/{$late->token}")->assertInertia(fn ($p) => $p->where('state', 'open'));
    $this->travel(1)->seconds();
    $this->get("/f/{$late->token}")->assertOk()->assertInertia(fn ($p) => $p->where('state', 'closed')->has('items', 0));
    rate($late->token, $row)->assertJsonValidationErrors('ratings');
    $this->get("/f/{$sent->token}")->assertInertia(fn ($p) => $p->where('state', 'sent'));
    expect(ItemRating::count())->toBe(1);
});

it('shows an average on the POS card from 3 ratings and lists comments for master.menu only', function () {
    $fb = feedbackBill();
    $add = fn (int $stars, ?string $comment = null) => ItemRating::create(['bill_feedback_id' => $fb->id, 'menu_item_id' => $this->burger->id, 'stars' => $stars, 'comment' => $comment]);
    // unique per bill: use extra bills for more ratings
    $more = fn (int $stars, ?string $comment) => ItemRating::create(['bill_feedback_id' => feedbackBill()->id, 'menu_item_id' => $this->burger->id, 'stars' => $stars, 'comment' => $comment]);
    $add(5, 'Juicy');
    $more(4, null);
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('ratings', []));
    $more(4, 'Good <script>alert(1)</script>');
    $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('ratings', [$this->burger->id => ['avg' => 4.3, 'count' => 3]]));

    $this->actingAs($this->owner)->get('/menu')->assertInertia(function ($p) {
        $burger = collect($p->toArray()['props']['items'])->firstWhere('id', $this->burger->id);
        expect($burger['rating'])->toBe(['avg' => 4.3, 'count' => 3])
            ->and(collect($burger['comments'])->pluck('comment')->all())->toBe(['Good <script>alert(1)</script>', 'Juicy'])
            ->and($burger['comments'][0])->toHaveKeys(['stars', 'comment', 'date']);
    });
    $this->actingAs($this->kasir)->get('/menu')->assertForbidden();
    // The QR menu never carries ratings.
    $this->get("/t/{$this->table->qr_token}")->assertInertia(fn ($p) => $p->missing('ratings')->missing('categories.0.items.0.rating'));
});
