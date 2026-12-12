<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

it('answers an Inertia request that hits an HTTP error with JSON the page can toast', function () {
    $this->delete('/users/'.auth()->id(), [], ['X-Inertia' => 'true'])
        ->assertForbidden()->assertJsonPath('message', 'Keep at least one active Owner.');
});

it('still redirects back with errors when an Inertia request fails validation', function () {
    $this->post('/users', [], ['X-Inertia' => 'true'])->assertRedirect()->assertSessionHasErrors('name');
});

it('keeps the HTML error page for a normal page load', function () {
    $this->delete('/users/'.auth()->id())->assertForbidden()->assertHeader('content-type', 'text/html; charset=utf-8');
});
