<?php

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($this->owner);
});

it('lists users for the owner', function () {
    $this->get('/users')->assertOk();
});

it('lists users in creation order with their start date and lock time, and never a PIN', function () {
    $rafi = User::factory()->create(['name' => 'Aaa first alphabetically']);
    $rafi->forceFill(['locked_at' => now()->setTime(11, 40), 'failed_pin_attempts' => 5])->save();

    $this->get('/users')->assertInertia(fn ($page) => $page
        ->where('users.0.id', $this->owner->id)
        ->where('users.1.id', $rafi->id)
        ->where('users.1.locked_at', 'today at 11:40')
        ->where('users.0.since', $this->owner->created_at->format('j M Y'))
        ->missing('users.0.pin')
        ->where('roles', ['Owner', 'Kasir', 'Dapur']));
});

it('creates a user with a role and PIN', function () {
    $this->post('/users', ['name' => 'Rafi', 'username' => 'rafi', 'role' => 'Kasir', 'pin' => '246810'])->assertRedirect();

    $user = User::where('username', 'rafi')->firstOrFail();
    expect($user->hasRole('Kasir'))->toBeTrue()
        ->and($user->pin)->not->toBe('246810')
        ->and($user->verifyPin('246810'))->toBeTrue();
});

it('validates the new user', function () {
    $this->post('/users', ['name' => 'X', 'username' => $this->owner->username, 'role' => 'Nope', 'pin' => '12'])
        ->assertSessionHasErrors(['username', 'role', 'pin']);
});

it('updates name, username, role and status', function () {
    $u = User::factory()->create();
    $u->assignRole('Kasir');

    $this->put("/users/{$u->id}", ['name' => 'New', 'username' => 'newname', 'role' => 'Dapur', 'is_active' => true])->assertRedirect();

    expect($u->fresh())->name->toBe('New')->and($u->fresh()->hasRole('Dapur'))->toBeTrue();
});

it('resets a PIN, unlocks and logs it', function () {
    $u = User::factory()->create(['failed_pin_attempts' => 5, 'locked_at' => now()]);

    $this->post("/users/{$u->id}/reset-pin", ['pin' => '654321'])->assertRedirect();

    $u->refresh();
    expect($u->locked_at)->toBeNull()->and($u->failed_pin_attempts)->toBe(0)->and($u->verifyPin('654321'))->toBeTrue();
    expect(AuditLog::where('action', 'user.pin_reset')->where('subject_id', $u->id)->exists())->toBeTrue();
});

it('deactivates instead of deleting', function () {
    $u = User::factory()->create();

    $this->delete("/users/{$u->id}")->assertRedirect();

    expect($u->fresh()->is_active)->toBeFalse();
});

it('never lets the last active owner be deactivated or demoted', function () {
    $this->delete("/users/{$this->owner->id}")->assertForbidden();
    $this->put("/users/{$this->owner->id}", ['name' => 'a', 'username' => 'a1', 'role' => 'Kasir', 'is_active' => true])->assertForbidden();

    expect($this->owner->fresh()->is_active)->toBeTrue()->and($this->owner->hasRole('Owner'))->toBeTrue();
});
