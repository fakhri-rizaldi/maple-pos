<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(fn () => $this->seed(PermissionSeeder::class));

it('renders Maple\'s 404 page for a missing page, the table version for a stale table QR, and JSON for XHRs', function () {
    $this->get('/no-such-page')->assertNotFound()->assertInertia(fn ($p) => $p->component('errors/not-found')->where('guest', false));
    $this->get('/t/stale-token')->assertNotFound()->assertInertia(fn ($p) => $p->component('errors/not-found')->where('guest', true));
    $this->getJson('/no-such-page')->assertNotFound()->assertJsonStructure(['message']);

    // A missing record on a signed-in page (route model binding) gets the same page.
    $this->actingAs(User::factory()->create()->assignRole('Owner'));
    $this->get('/goods-receipts/999999')->assertNotFound()->assertInertia(fn ($p) => $p->component('errors/not-found'));
});
