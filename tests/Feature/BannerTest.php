<?php

use App\Models\AuditLog;
use App\Models\BannerSlide;
use App\Models\Bundle;
use App\Models\MenuCategory;
use App\Models\MenuDiscount;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\MenuCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00 Asia/Jakarta');
    Storage::fake('public');
    $this->seed([UnitSeeder::class, MenuCategorySeeder::class, PermissionSeeder::class]);
    $this->as = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
});

/** A valid slide request; later keys win. */
function slideData(array $over = []): array
{
    return $over + ['builtin' => 'good-food', 'title' => 'Weekend Game Marathon', 'text' => '2 hours free play', 'button_label' => 'See menu', 'target_type' => 'pos', 'is_active' => true];
}

function slide(array $over = []): BannerSlide
{
    return BannerSlide::create($over + ['builtin' => 'good-food', 'title' => 'Promo', 'sort' => BannerSlide::count()])->fresh(); // fresh: column defaults
}

function dashboardBanner(): array
{
    $table = Table::firstOrCreate(['name' => 'T1'], ['area' => 'Main hall', 'seats' => 4]);

    return test()->get("/t/{$table->qr_token}")->viewData('page')['props']['banner'];
}

it('lets only settings.banner holders use the five routes', function () {
    $s = slide();
    // The order list is read when sent: it must name every slide, and the first route adds one.
    $routes = [['post', '/settings/banner/slides', fn () => slideData()], ['put', "/settings/banner/slides/{$s->id}", fn () => slideData()], ['put', '/settings/banner/slides/order', fn () => ['ids' => BannerSlide::pluck('id')->all()]],
        ['put', '/settings/banner/options', fn () => ['rotate' => false]], ['delete', "/settings/banner/slides/{$s->id}", fn () => []]];

    ($this->as)('Kasir');
    foreach ($routes as [$method, $uri, $body]) {
        $this->{$method}($uri, $body())->assertForbidden();
    }
    expect(BannerSlide::count())->toBe(1)->and(Setting::get('banner_rotate'))->toBeTrue();
    $this->get('/settings')->assertInertia(fn ($p) => $p->where('can.banner', false)->where('banner', null));

    ($this->as)('Owner');
    foreach ($routes as [$method, $uri, $body]) {
        $this->{$method}($uri, $body())->assertRedirect();
    }
    $this->get('/settings')->assertInertia(fn ($p) => $p->where('can.banner', true)->has('banner.slides')->where('banner.limit', 6));
});

it('adds, edits and deletes a slide and audits each change', function () {
    ($this->as)('Owner');

    $this->post('/settings/banner/slides', slideData())->assertSessionHasNoErrors();
    $s = BannerSlide::firstOrFail();
    expect($s->builtin)->toBe('good-food')->and($s->sort)->toBe(0)->and($s->target_type)->toBe('pos');

    $this->put("/settings/banner/slides/{$s->id}", slideData(['builtin' => null, 'title' => 'Renamed', 'target_type' => 'none', 'button_label' => 'ignored']))->assertSessionHasNoErrors();
    $s->refresh();
    expect($s->title)->toBe('Renamed')->and($s->builtin)->toBe('good-food')->and($s->button_label)->toBeNull(); // no new image: keeps the old one; no target: no button

    $this->delete("/settings/banner/slides/{$s->id}");
    expect(BannerSlide::count())->toBe(0)->and(AuditLog::orderBy('id')->pluck('action')->all())->toBe(['banner.saved', 'banner.saved', 'banner.deleted']);
});

it('stops at six slides, on the server', function () {
    ($this->as)('Owner');
    foreach (range(1, 6) as $i) {
        $this->post('/settings/banner/slides', slideData(['title' => "Slide $i"]))->assertSessionHasNoErrors();
    }

    $this->post('/settings/banner/slides', slideData(['title' => 'One too many']))->assertSessionHasErrors('title');
    expect(BannerSlide::count())->toBe(6)->and(BannerSlide::max('sort'))->toBe(5);
});

it('refuses a bad image name, target, length and file', function (array $bad, string $field) {
    ($this->as)('Owner');
    MenuCategory::where('name', 'Drinks')->update(['is_active' => false]);
    Bundle::create(['name' => 'Hidden', 'price' => 1000, 'days' => [1], 'show_banner' => false]);

    $this->post('/settings/banner/slides', slideData(array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $bad)))->assertSessionHasErrors($field);
    expect(BannerSlide::count())->toBe(0);
})->with([
    'unknown graphic' => [['builtin' => '../../etc/passwd'], 'builtin'],
    'no image at all' => [['builtin' => null], 'builtin'],
    'graphic and upload together' => [['image' => fn () => UploadedFile::fake()->image('a.png')], 'builtin'],
    'svg upload' => [['builtin' => null, 'image' => fn () => UploadedFile::fake()->create('a.svg', 10, 'image/svg+xml')], 'image'],
    'upload over 2 MB' => [['builtin' => null, 'image' => fn () => UploadedFile::fake()->image('a.png')->size(2049)], 'image'],
    'pdf upload' => [['builtin' => null, 'image' => fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], 'image'],
    'target is a URL' => [['target_type' => 'https://evil.test'], 'target_type'],
    'category that does not exist' => [['target_type' => 'category', 'target_id' => 9999], 'target_id'],
    'inactive category' => [['target_type' => 'category', 'target_id' => fn () => MenuCategory::where('name', 'Drinks')->value('id')], 'target_id'],
    'category without id' => [['target_type' => 'category'], 'target_id'],
    'bundle not ticked for the banner' => [['target_type' => 'bundles', 'target_id' => fn () => Bundle::value('id')], 'target_id'],
    'id on a target without one' => [['target_type' => 'pos', 'target_id' => 1], 'target_id'],
    'title too long' => [['title' => str_repeat('a', 25)], 'title'],
    'text too long' => [['text' => str_repeat('a', 71)], 'text'],
    'button without label' => [['button_label' => ''], 'button_label'],
    'end before start' => [['starts_on' => '2026-12-10', 'ends_on' => '2026-12-09'], 'ends_on'],
    'not a date' => [['starts_on' => '10/12/2026'], 'starts_on'],
]);

it('keeps the upload in the public disk and replaces or removes it cleanly', function () {
    ($this->as)('Owner');
    $this->post('/settings/banner/slides', slideData(['builtin' => null, 'image' => UploadedFile::fake()->image('a.webp', 1600, 520)]))->assertSessionHasNoErrors();
    $s = BannerSlide::firstOrFail();
    expect($s->builtin)->toBeNull()->and($s->image_path)->toStartWith('banners/');
    Storage::disk('public')->assertExists($first = $s->image_path);

    // Another upload replaces the file.
    $this->put("/settings/banner/slides/{$s->id}", slideData(['builtin' => null, 'image' => UploadedFile::fake()->image('b.jpg', 1600, 520)]));
    $s->refresh();
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second = $s->image_path);

    // Saving the words alone keeps it.
    $this->put("/settings/banner/slides/{$s->id}", slideData(['builtin' => null, 'title' => 'New words']));
    expect($s->fresh()->image_path)->toBe($second);
    Storage::disk('public')->assertExists($second);

    // A ready-made graphic takes over and the upload is deleted.
    $this->put("/settings/banner/slides/{$s->id}", slideData(['builtin' => 'christmas']));
    $s->refresh();
    expect($s->builtin)->toBe('christmas')->and($s->image_path)->toBeNull();
    Storage::disk('public')->assertMissing($second);

    // Deleting a slide deletes its upload.
    $this->put("/settings/banner/slides/{$s->id}", slideData(['builtin' => null, 'image' => UploadedFile::fake()->image('c.png', 1600, 520)]));
    $path = $s->fresh()->image_path;
    $this->delete("/settings/banner/slides/{$s->id}");
    Storage::disk('public')->assertMissing($path);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('orders slides by the list it is sent and refuses a list that misses one', function () {
    ($this->as)('Owner');
    [$a, $b, $c] = [slide(['title' => 'A']), slide(['title' => 'B']), slide(['title' => 'C'])];

    $this->put('/settings/banner/slides/order', ['ids' => [$c->id, $a->id, $b->id]])->assertRedirect();
    expect(BannerSlide::orderBy('sort')->pluck('title')->all())->toBe(['C', 'A', 'B']);

    $this->put('/settings/banner/slides/order', ['ids' => [$a->id, $b->id]])->assertStatus(422);
    $this->put('/settings/banner/slides/order', ['ids' => [$a->id, $a->id, $b->id]])->assertSessionHasErrors('ids.1');
    expect(BannerSlide::orderBy('sort')->pluck('title')->all())->toBe(['C', 'A', 'B']);
});

it('saves the switches and the interval from a short list, audited', function () {
    ($this->as)('Owner');

    $this->put('/settings/banner/options', ['rotate' => false, 'pause' => false, 'interval' => 10])->assertSessionHasNoErrors();
    expect(Setting::get('banner_rotate'))->toBeFalse()->and(Setting::get('banner_pause_on_hover'))->toBeFalse()->and(Setting::get('banner_interval'))->toBe(10)
        ->and(AuditLog::where('action', 'banner.options')->count())->toBe(1);

    $this->put('/settings/banner/options', ['interval' => 7])->assertSessionHasErrors('interval');
    $this->put('/settings/banner/options', ['rotate' => false]); // unchanged: nothing to audit
    expect(Setting::get('banner_interval'))->toBe(10)->and(AuditLog::where('action', 'banner.options')->count())->toBe(1);
});

it('shows a slide on both its first and its last day and not outside them', function (string $now, string $from, string $to, string $shown) {
    Carbon::setTestNow($now);
    ($this->as)('Owner');
    $s = slide(['starts_on' => $from, 'ends_on' => $to]);

    expect(count(dashboardBanner()['slides']))->toBe($shown === 'Active' ? 1 : 0)
        ->and($s->status(substr($now, 0, 10)))->toBe($shown);
})->with([
    'last day, last minute' => ['2026-12-10 23:59:00 Asia/Jakarta', '2026-12-08', '2026-12-10', 'Active'],
    'first day, first minute' => ['2026-12-10 00:00:00 Asia/Jakarta', '2026-12-10', '2026-12-12', 'Active'],
    // 02:00 Jakarta is still the 9th by the business day, but slides are whole calendar days: it is the 10th.
    'night before the business day starts' => ['2026-12-10 02:00:00 Asia/Jakarta', '2026-12-10', '2026-12-10', 'Active'],
    'the day after the last day' => ['2026-12-11 00:00:00 Asia/Jakarta', '2026-12-08', '2026-12-10', 'Ended'],
    'the day before the first day' => ['2026-12-09 23:59:00 Asia/Jakarta', '2026-12-10', '2026-12-12', 'Scheduled'],
]);

it('hides off slides, keeps order and sends the words and the graphic', function () {
    ($this->as)('Owner');
    slide(['title' => 'Second', 'sort' => 2, 'builtin' => 'christmas']);
    slide(['title' => 'First', 'sort' => 1]);
    slide(['title' => 'Off', 'sort' => 0, 'is_active' => false]);

    $b = dashboardBanner();
    expect(collect($b['slides'])->pluck('title')->all())->toBe(['First', 'Second'])
        ->and($b['slides'][1]['image_url'])->toBe('/images/banners/christmas.png')
        ->and($b)->toMatchArray(['rotate' => true, 'pause' => true, 'interval' => 6]);
});

it('points the guest button at a menu tab, and hides it when the target is not on the QR menu', function () {
    $food = MenuCategory::where('name', 'Food')->value('id');
    $drinks = MenuCategory::where('name', 'Drinks')->value('id');
    alwaysOpen();
    $burger = dish('Burger', [stocked('Bun', 10)->id => 1]);
    $bundle = Bundle::create(['name' => 'Combo', 'price' => 40000, 'days' => [1, 2, 3, 4, 5, 6, 7], 'show_qr' => true]);
    $bundle->items()->create(['menu_item_id' => $burger->id, 'qty' => 1]);
    slide(['title' => 'cat', 'target_type' => 'category', 'target_id' => $food, 'button_label' => 'Go']);
    slide(['title' => 'empty cat', 'target_type' => 'category', 'target_id' => $drinks, 'button_label' => 'Go']);
    slide(['title' => 'bundles', 'target_type' => 'bundles', 'button_label' => 'Go']);
    slide(['title' => 'pos', 'target_type' => 'pos', 'button_label' => 'Go']);
    slide(['title' => 'no label', 'target_type' => 'category', 'target_id' => $food]);
    slide(['title' => 'off', 'is_active' => false]);
    $targets = fn () => collect(dashboardBanner()['slides'])->pluck('target', 'title')->all();

    expect($targets())->toBe(['cat' => $food, 'empty cat' => null, 'bundles' => 0, 'pos' => null, 'no label' => null]);

    // The only item is hidden from the QR menu and the bundle is off it: nothing to open.
    $burger->update(['show_in_qr' => false]);
    $bundle->update(['show_qr' => false]);
    expect($targets())->toBe(['cat' => null, 'empty cat' => null, 'bundles' => null, 'pos' => null, 'no label' => null]);
});

it('adds a text slide for each promo running now that covers a QR item', function () {
    alwaysOpen();
    $burger = dish('Burger', []);
    $secret = dish('Staff Meal', []);
    $secret->update(['show_in_qr' => false]);
    $all = [1, 2, 3, 4, 5, 6, 7];
    $percent = MenuDiscount::create(['name' => 'Happy Hour', 'type' => 'percent', 'value' => 20, 'days' => $all, 'starts_at' => '10:00', 'ends_at' => '16:00', 'is_active' => true]);
    $percent->items()->attach($burger);
    $amount = MenuDiscount::create(['name' => 'Rp off', 'type' => 'amount', 'value' => 5000, 'days' => $all, 'is_active' => true]);
    $amount->items()->attach($burger);
    MenuDiscount::create(['name' => 'Hidden only', 'type' => 'percent', 'value' => 10, 'days' => $all, 'is_active' => true])->items()->attach($secret);
    MenuDiscount::create(['name' => 'Off', 'type' => 'percent', 'value' => 10, 'days' => $all, 'is_active' => false])->items()->attach($burger);
    MenuDiscount::create(['name' => 'Evening', 'type' => 'percent', 'value' => 10, 'days' => $all, 'starts_at' => '18:00', 'ends_at' => '22:00', 'is_active' => true])->items()->attach($burger);

    $slides = collect(dashboardBanner()['slides']);
    $food = MenuCategory::where('name', 'Food')->value('id');
    expect($slides->pluck('title')->all())->toBe(['Happy Hour', 'Rp off'])
        ->and($slides[0])->toMatchArray(['text' => '−20% · until 16:00', 'button_label' => 'See menu', 'target' => $food])
        ->and($slides[1]['text'])->toBe('−Rp 5.000');
});
