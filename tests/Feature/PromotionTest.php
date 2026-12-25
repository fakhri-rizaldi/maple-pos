<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->with = fn (string ...$p) => tap(User::factory()->create(), fn ($u) => $u->givePermissionTo($p));
    $this->as = fn (string $role) => tap(User::factory()->create(), fn ($u) => $u->assignRole($role));
});

it('shows the Owner both tabs, with the sidebar item under POS', function () {
    $page = $this->actingAs(($this->as)('Owner'))->get('/promotions')->assertOk();
    $page->assertInertia(fn ($p) => $p->component('promotions/index')->has('discounts', 0)->has('banner.slides'));
    $pos = collect($page->viewData('page')['props']['nav'])->firstWhere('title', 'POS');
    expect(collect($pos['children'])->pluck('href', 'title')->all())->toHaveKey('Promotions', '/promotions');
});

it('gives a user with one permission only that tab', function (string $permission, bool $discounts, bool $banner) {
    $this->actingAs(($this->with)($permission))->get('/promotions?tab=banner')->assertOk()
        ->assertInertia(fn ($p) => $p->where('discounts', fn ($v) => ($v !== null) === $discounts)->where('banner', fn ($v) => ($v !== null) === $banner));
})->with([
    'master.menu' => ['master.menu', true, false],
    'settings.banner' => ['settings.banner', false, true],
]);

it('refuses a Kasir', function () {
    $this->actingAs(($this->as)('Kasir'))->get('/promotions')->assertForbidden();
});

it('redirects the old Discounts and Menu banner addresses', function () {
    $this->actingAs(($this->as)('Owner'));
    $this->get('/menu?view=discounts')->assertRedirect('/promotions?tab=discounts');
    $this->get('/settings?section=banner')->assertRedirect('/promotions?tab=banner');
});

it('no longer sends discounts to the Menu List or the banner to Settings', function () {
    $this->actingAs(($this->as)('Owner'))->get('/menu')->assertInertia(fn ($p) => $p->missing('discounts'));
    $this->get('/settings')->assertInertia(fn ($p) => $p->missing('banner')->missing('can.banner'));
});
