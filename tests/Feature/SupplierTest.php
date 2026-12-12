<?php

use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Owner')));
});

it('creates, updates and deactivates a supplier', function () {
    $this->post('/suppliers', ['name' => 'Pasar Induk', 'contact_name' => 'Darto', 'phone' => '0812', 'payment_terms' => 'Cash', 'lead_time_days' => 1, 'delivery_days' => ['mon', 'thu'], 'note' => 'Bring crates', 'is_active' => true])->assertRedirect();
    $s = Supplier::firstOrFail();
    expect($s->delivery_days)->toBe(['mon', 'thu']);
    $this->get('/suppliers')->assertOk();

    $this->put("/suppliers/{$s->id}", ['name' => 'Pasar Induk 2', 'lead_time_days' => 3, 'delivery_days' => [], 'is_active' => true])->assertRedirect();
    expect($s->fresh())->name->toBe('Pasar Induk 2')->lead_time_days->toBe(3);

    $this->delete("/suppliers/{$s->id}")->assertRedirect();
    expect($s->fresh()->is_active)->toBeFalse();
});

it('validates the supplier', function () {
    $this->post('/suppliers', ['name' => '', 'lead_time_days' => -1, 'delivery_days' => ['xyz']])
        ->assertSessionHasErrors(['name', 'lead_time_days', 'delivery_days.0']);
});

it('blocks supplier pages without master.suppliers', function () {
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir')))->get('/suppliers')->assertForbidden();
});
