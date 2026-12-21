<?php

use App\Models\Setting;
use App\Models\Table;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->as = fn (string $role) => $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole($role)));
});

it('renders light by default and never reads the OS', function () {
    ($this->as)('Owner');

    $html = $this->get('/dashboard')->getContent();

    expect($html)->not->toContain('prefers-color-scheme')->and($html)->not->toMatch('/<html[^>]*class="[^"]*dark/');
});

it('applies dark from the cookie on first paint', function () {
    ($this->as)('Owner');

    expect($this->withUnencryptedCookie('appearance', 'dark')->get('/dashboard')->getContent())->toMatch('/<html[^>]*class="[^"]*dark/');
    // Junk values count as light.
    expect($this->withUnencryptedCookie('appearance', 'system')->get('/dashboard')->getContent())->not->toMatch('/<html[^>]*class="[^"]*dark/');
});

it('lets Dapur open Settings but only Appearance', function () {
    ($this->as)('Dapur');

    $this->get('/settings')->assertOk()->assertInertia(fn ($p) => $p->where('can', ['outlet' => false, 'printer' => false, 'notifications' => false, 'banner' => false])->where('settings', []));
    $this->put('/settings', ['outlet_name' => 'X'])->assertForbidden();
    $this->put('/settings', ['paper_width' => 58])->assertForbidden();
    $this->post('/settings/appearance', ['appearance' => 'dark'])->assertRedirect();
    expect(Setting::get('outlet_name'))->not->toBe('X');
});

it('saves the appearance choice', function () {
    ($this->as)('Kasir');

    $this->post('/settings/appearance', ['appearance' => 'dark'])->assertRedirect()->assertCookie('appearance', 'dark', false);
    $this->post('/settings/appearance', ['appearance' => 'system'])->assertSessionHasErrors('appearance');
});

it('needs a signed-in user to save it', function () {
    $this->post('/settings/appearance', ['appearance' => 'dark'])->assertRedirect('/login');
});

it('keeps login, guest and queue pages light', function () {
    $dark = fn () => $this->withUnencryptedCookie('appearance', 'dark');
    $isDark = fn ($r) => (bool) preg_match('/<html[^>]*class="[^"]*dark/', $r->getContent());

    expect($isDark($dark()->get('/login')))->toBeFalse();

    $this->seed(DemoSeeder::class);
    ($this->as)('Owner');
    $token = Setting::get('queue_display_token');
    $table = Table::first();

    expect($isDark($dark()->get("/queue?token=$token")))->toBeFalse()
        ->and($isDark($dark()->get("/t/{$table->qr_token}")))->toBeFalse()
        ->and($isDark($dark()->get('/dashboard')))->toBeTrue();
});

it('shares the resolved appearance as a prop, forced light on login', function () {
    $dark = fn () => $this->withUnencryptedCookie('appearance', 'dark');

    $dark()->get('/login')->assertInertia(fn ($p) => $p->where('appearance', 'light'));

    ($this->as)('Owner');
    $dark()->get('/dashboard')->assertInertia(fn ($p) => $p->where('appearance', 'dark'));
});

it('links the Maple favicon with a cache-buster when no Mark logo is set', function () {
    ($this->as)('Owner');

    expect($this->get('/dashboard')->getContent())
        ->toContain('href="/favicon.svg?v=2"')->toContain('href="/apple-touch-icon.png?v=2"')->toContain('href="/favicon.ico?v=2"');
});
