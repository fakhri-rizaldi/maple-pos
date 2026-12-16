<?php

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\ParameterValue;
use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Settings > General identity (App name, Short name, Mark logo, WhatsApp) and the table-tent Wi-Fi. Each is saved, used, validated and 403 for everyone else.
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Storage::fake('public');
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $this->tables = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo('master.tables')); // prints tents, may not change settings
});

function pageProps(User $as, string $url)
{
    return test()->actingAs($as)->get($url)->assertOk()->viewData('page')['props'];
}

it('has today\'s names as defaults, so an untouched outlet looks as before', function () {
    $p = pageProps($this->owner, '/dashboard');
    expect($p['name'])->toBe('Maple POS')->and($p['brand'])->toMatchArray(['short_name' => 'The Maple', 'outlet_name' => 'The Maple Board Game Cafe', 'logo_url' => null, 'mark_url' => null, 'whatsapp' => null]);
    auth()->logout();
    $this->get('/login')->assertSee('<title>Maple POS</title>', false)->assertSee('/favicon.svg', false);
});

it('saves the app name and short name and uses them in the tab title, sign-in, sidebar brand, Kitchen and the pickup TV', function () {
    $this->actingAs($this->owner)->put('/settings', ['app_name' => 'Pawn POS', 'short_name' => 'Pawn Cafe'])->assertSessionHasNoErrors();
    expect(Setting::get('app_name'))->toBe('Pawn POS')->and(Setting::get('short_name'))->toBe('Pawn Cafe');

    auth()->logout();
    $this->get('/login')->assertSee('<title>Pawn POS</title>', false)->assertInertia(fn (Assert $p) => $p->where('name', 'Pawn POS')->where('brand.short_name', 'Pawn Cafe'));
    // The shared brand is on the kitchen board and the TV too (they read brand.short_name).
    expect(pageProps($this->owner, '/kitchen')['brand']['short_name'])->toBe('Pawn Cafe')
        ->and(pageProps($this->owner, '/queue?token='.Setting::get('queue_display_token'))['brand']['short_name'])->toBe('Pawn Cafe');
});

it('validates the names and refuses everyone without settings.outlet', function () {
    $this->actingAs($this->owner)->put('/settings', ['app_name' => '', 'short_name' => str_repeat('x', 31)])->assertSessionHasErrors(['app_name', 'short_name']);
    $this->put('/settings', ['app_name' => str_repeat('x', 41)])->assertSessionHasErrors('app_name');

    foreach ([$this->kasir, $this->tables] as $u) {
        $this->actingAs($u)->put('/settings', ['app_name' => 'Hacked'])->assertForbidden();
        $this->put('/settings', ['short_name' => 'Hacked'])->assertForbidden();
        $this->put('/settings', ['outlet_whatsapp' => '0812 1111 2222'])->assertForbidden();
        $this->put('/settings', ['wifi_name' => 'x'])->assertForbidden();
        $this->post('/settings', ['_method' => 'put', 'mark_logo' => UploadedFile::fake()->image('m.png')])->assertForbidden();
    }
    expect(Setting::get('app_name'))->toBe('Maple POS');
});

it('stores the WhatsApp number once (62…), shows it as 0812 …, and uses it on the guest pages, the Settings preview and the shared brand (the receipt: ReceiptTest)', function () {
    $this->actingAs($this->owner)->put('/settings', ['outlet_whatsapp' => '+62 812-7180-2233'])->assertSessionHasNoErrors();
    expect(Setting::get('outlet_whatsapp'))->toBe('6281271802233');

    $p = pageProps($this->owner, '/settings');
    expect($p['settings']['outlet_whatsapp'])->toBe('0812 7180 2233')->and($p['outlet']['whatsapp'])->toBe('0812 7180 2233')
        ->and(pageProps($this->owner, '/dashboard')['brand'])->toMatchArray(['whatsapp' => '0812 7180 2233', 'whatsapp_url' => 'https://wa.me/6281271802233']);

    // Guests may see it: it is the outlet's own number.
    $table = Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 2]);
    auth()->logout();
    $this->get("/t/{$table->qr_token}")->assertInertia(fn (Assert $p) => $p->where('brand.whatsapp_url', 'https://wa.me/6281271802233'));

    $this->actingAs($this->owner);
    // Cleared again.
    $this->put('/settings', ['outlet_whatsapp' => ''])->assertSessionHasNoErrors();
    expect(Setting::get('outlet_whatsapp'))->toBe('');
});

it('refuses a WhatsApp number that fails the phone rule', function () {
    $this->actingAs($this->owner);
    foreach (['12345', '0812abc', '021 7180 2233', str_repeat('8', 31)] as $bad) {
        $this->put('/settings', ['outlet_whatsapp' => $bad])->assertSessionHasErrors('outlet_whatsapp');
    }
    expect(Setting::get('outlet_whatsapp'))->toBe('');
});

it('stores the Mark logo like the logo, deletes the old file, and uses it as the app icon and in the sidebar mark', function () {
    $this->actingAs($this->owner)->post('/settings', ['_method' => 'put', 'mark_logo' => UploadedFile::fake()->image('a.png', 512, 512)])->assertSessionHasNoErrors();
    $first = Setting::get('mark_path');
    expect($first)->toStartWith('logos/');
    Storage::disk('public')->assertExists($first);

    $this->post('/settings', ['_method' => 'put', 'mark_logo' => UploadedFile::fake()->image('b.jpg', 512, 512)])->assertSessionHasNoErrors();
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists(Setting::get('mark_path'));
    expect(AuditLog::where('action', 'settings.changed')->latest('id')->first()->data['keys'])->toBe(['mark_path']);

    $url = Storage::disk('public')->url(Setting::get('mark_path'));
    expect(pageProps($this->owner, '/dashboard')['brand']['mark_url'])->toBe($url)->and(pageProps($this->owner, '/settings')['settings']['mark_url'])->toBe($url);
    auth()->logout();
    $this->get('/login')->assertSee('<link rel="icon" href="'.$url.'">', false)->assertDontSee('/favicon.svg', false);
});

it('refuses any SVG as a Mark logo, whatever it is named, and oversize or non-image files', function () {
    $this->actingAs($this->owner);
    // Real files (the fake ones report a type from their name): an SVG renamed to .png or .jpg is still sniffed as SVG.
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
    $real = function (string $name) use ($svg) {
        file_put_contents($tmp = tempnam(sys_get_temp_dir(), 'svg'), $svg);

        return new UploadedFile($tmp, $name, 'image/png', null, true);
    };
    foreach (['m.svg', 'm.png', 'm.jpg'] as $name) {
        $this->post('/settings', ['_method' => 'put', 'mark_logo' => $real($name)])->assertSessionHasErrors('mark_logo');
        $this->post('/settings', ['_method' => 'put', 'logo' => $real($name)])->assertSessionHasErrors('logo');
    }
    $this->post('/settings', ['_method' => 'put', 'mark_logo' => UploadedFile::fake()->image('big.png')->size(2049)])->assertSessionHasErrors('mark_logo');
    $this->post('/settings', ['_method' => 'put', 'mark_logo' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')])->assertSessionHasErrors('mark_logo');
    expect(Setting::get('mark_path'))->toBeNull()->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('keeps the general fields out of a printer-only user\'s settings page', function () {
    $p = pageProps($this->kasir, '/settings');
    expect($p['settings'])->not->toHaveKeys(['app_name', 'short_name', 'outlet_whatsapp', 'mark_url', 'wifi_name', 'wifi_password']);
});

// ---- Wi-Fi -------------------------------------------------------------------------------------------------------------

it('saves the Wi-Fi name and password, an open network (no password), and drops the password when the name goes', function () {
    $this->actingAs($this->owner);
    $this->put('/settings', ['wifi_name' => 'Maple Guest', 'wifi_password' => 'boardgames2026'])->assertSessionHasNoErrors();
    expect(Setting::get('wifi_name'))->toBe('Maple Guest')->and(Setting::get('wifi_password'))->toBe('boardgames2026');

    $this->put('/settings', ['wifi_name' => 'Open Cafe', 'wifi_password' => ''])->assertSessionHasNoErrors();
    expect(Setting::get('wifi_name'))->toBe('Open Cafe')->and(Setting::get('wifi_password'))->toBe('');

    $this->put('/settings', ['wifi_name' => 'Maple Guest', 'wifi_password' => 'boardgames2026'])->assertSessionHasNoErrors();
    $this->put('/settings', ['wifi_name' => '', 'wifi_password' => 'left-over'])->assertSessionHasErrors('wifi_name'); // a password needs its network
    $this->put('/settings', ['wifi_name' => '', 'wifi_password' => ''])->assertSessionHasNoErrors();
    expect(Setting::get('wifi_name'))->toBe('')->and(Setting::get('wifi_password'))->toBe('');
});

it('validates the Wi-Fi lengths (32 and 63, the limits of the standard)', function () {
    $this->actingAs($this->owner)->put('/settings', ['wifi_name' => str_repeat('n', 33), 'wifi_password' => str_repeat('p', 64)])->assertSessionHasErrors(['wifi_name', 'wifi_password']);
    $this->put('/settings', ['wifi_name' => str_repeat('n', 32), 'wifi_password' => str_repeat('p', 63)])->assertSessionHasNoErrors();
});

it('never leaks the Wi-Fi password: not in shared props, the guest menu, the settings page, tables for non-owners, or the audit log', function () {
    Setting::put('wifi_name', 'Maple Guest');
    Setting::put('wifi_password', 'S3cretPassw0rd');
    $this->actingAs($this->owner)->put('/settings', ['wifi_name' => 'Maple Guest', 'wifi_password' => 'N3wSecretPassw0rd'])->assertSessionHasNoErrors();
    $secret = 'N3wSecretPassw0rd';

    // Whole page payloads of other staff pages, the settings page and the guest menu.
    $table = Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 2]);
    foreach (['/dashboard', '/settings', '/reports/sales', '/kitchen', '/orders'] as $url) {
        expect(json_encode(pageProps($this->owner, $url)))->not->toContain($secret);
    }
    expect(json_encode(pageProps($this->kasir, '/dashboard')))->not->toContain($secret);
    auth()->logout();
    $this->get("/t/{$table->qr_token}")->assertOk()->assertDontSee($secret, false);
    $this->get('/login')->assertDontSee($secret, false);

    // Tables: only the owner (settings.outlet) receives it, and nobody else ever sees the network's password in the page.
    $tables = pageProps($this->tables, '/tables');
    expect($tables['wifi'])->toBe(['name' => 'Maple Guest', 'has_password' => true, 'can_edit' => false])->and(json_encode($tables))->not->toContain($secret);
    expect(pageProps($this->owner, '/tables')['wifi'])->toMatchArray(['name' => 'Maple Guest', 'can_edit' => true, 'password' => $secret]);

    // Audit: the key names only, never the value.
    expect(json_encode(AuditLog::all()->map->getAttributes()))->not->toContain($secret)->not->toContain('S3cretPassw0rd');
    expect(AuditLog::where('action', 'settings.changed')->latest('id')->first()->data['keys'])->toBe(['wifi_password']);
});

it('prints the Wi-Fi on the tent only when asked for and a name is set; otherwise the tent props are as before', function () {
    Table::create(['name' => 'T1', 'area' => 'Main hall', 'seats' => 2]);

    // No network yet: asking for it prints nothing extra.
    expect(pageProps($this->tables, '/tables/print?wifi=1')['wifi'])->toBeNull()->and(pageProps($this->tables, '/tables/print')['wifi'])->toBeNull();

    Setting::put('wifi_name', 'Maple Guest');
    Setting::put('wifi_password', 'boardgames2026');
    expect(pageProps($this->tables, '/tables/print')['wifi'])->toBeNull() // not ticked
        ->and(pageProps($this->tables, '/tables/print?wifi=1')['wifi'])->toBe(['name' => 'Maple Guest', 'password' => 'boardgames2026']);

    Setting::put('wifi_password', ''); // an open network
    expect(pageProps($this->tables, '/tables/print?wifi=1')['wifi'])->toBe(['name' => 'Maple Guest', 'password' => '']);
    $this->actingAs($this->kasir)->get('/tables/print?wifi=1')->assertForbidden();
});

it('shows Manage areas data: the area options come from Parameters > Table areas', function () {
    ParameterValue::ensure('table_area', 'Terrace');
    expect(pageProps($this->owner, '/tables')['area_options'])->toContain('Terrace');
    $this->actingAs($this->owner)->get('/parameters?group=table_area')->assertOk()->assertInertia(fn (Assert $p) => $p->where('group', 'table_area'));
    $this->actingAs($this->tables)->get('/parameters?group=table_area')->assertForbidden();
});
