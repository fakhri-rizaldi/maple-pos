<?php

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->as = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
});

it('has the documented defaults and a stable queue token', function () {
    expect(Setting::get('tax_rate'))->toBe(10)
        ->and(Setting::get('business_day_start'))->toBe('04:00');

    $token = Setting::get('queue_display_token');
    expect(strlen($token))->toBe(32)->and(Setting::get('queue_display_token'))->toBe($token);
});

it('lets only settings.outlet / settings.printer holders save their fields', function () {
    ($this->as)('Kasir');

    $this->put('/settings', ['paper_width' => 58])->assertRedirect();
    expect(Setting::get('paper_width'))->toBe(58);

    $this->put('/settings', ['tax_rate' => 0])->assertForbidden();
    expect(Setting::get('tax_rate'))->toBe(10);

    ($this->as)('Dapur');
    $this->get('/settings')->assertForbidden();
    $this->put('/settings', ['paper_width' => 80])->assertForbidden();
});

it('lets Kasir save the printer section when the form sends an empty logo', function () {
    ($this->as)('Kasir');

    $this->put('/settings', ['paper_width' => 58, 'logo' => ''])->assertRedirect()->assertSessionHasNoErrors();
    expect(Setting::get('paper_width'))->toBe(58);
});

it('shows a printer-only user just the printer section', function () {
    ($this->as)('Kasir');

    $this->get('/settings')->assertOk()->assertInertia(fn ($p) => $p
        ->where('settings.paper_width', 80)->missing('settings.tax_rate')->missing('settings.queue_display_token'));
});

it('validates tax 0–100, rounding in [1,100,500,1000], paper width in [58,80]', function () {
    ($this->as)('Owner');

    $this->put('/settings', ['tax_rate' => 101, 'rounding' => 50, 'paper_width' => 72, 'service_rate' => -1, 'business_day_start' => '25:00', 'kitchen_late_minutes' => 0])
        ->assertSessionHasErrors(['tax_rate', 'rounding', 'paper_width', 'service_rate', 'business_day_start', 'kitchen_late_minutes']);

    $this->put('/settings', ['tax_rate' => 11, 'rounding' => 500, 'paper_width' => 58])->assertSessionHasNoErrors();
    expect(Setting::get('tax_rate'))->toBe(11)->and(Setting::get('rounding'))->toBe(500);
});

it('saves outlet fields, logs the changed keys and stores a logo', function () {
    Storage::fake('public');
    ($this->as)('Owner');

    $this->put('/settings', ['outlet_name' => 'Maple Two', 'logo' => UploadedFile::fake()->image('l.png')])->assertRedirect();

    expect(Setting::get('outlet_name'))->toBe('Maple Two');
    Storage::disk('public')->assertExists(Setting::get('logo_path'));
    expect(AuditLog::where('action', 'settings.changed')->first()->data['keys'])->toEqualCanonicalizing(['outlet_name', 'logo_path']);
});

it('rejects a logo that is not png/jpg or is over 2 MB', function () {
    Storage::fake('public');
    ($this->as)('Owner');

    $this->put('/settings', ['logo' => UploadedFile::fake()->create('x.svg', 1, 'image/svg+xml')])->assertSessionHasErrors('logo');
    $this->put('/settings', ['logo' => UploadedFile::fake()->image('big.png')->size(2049)])->assertSessionHasErrors('logo');
});

it('regenerates the queue token for settings.outlet only', function () {
    ($this->as)('Owner');
    $old = Setting::get('queue_display_token');

    $this->post('/settings/queue-token')->assertRedirect();

    expect(Setting::get('queue_display_token'))->not->toBe($old)
        ->and(AuditLog::where('action', 'settings.queue_token_regenerated')->exists())->toBeTrue();

    ($this->as)('Kasir');
    $this->post('/settings/queue-token')->assertForbidden();
});

it('rejects fractional tax and service rates', function () {
    ($this->as)('Owner');

    $this->put('/settings', ['tax_rate' => 11.5])->assertSessionHasErrors('tax_rate');
    $this->put('/settings', ['service_rate' => 2.5])->assertSessionHasErrors('service_rate');
    expect(Setting::get('tax_rate'))->toBe(10);
});
