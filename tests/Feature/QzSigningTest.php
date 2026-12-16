<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
});

it('signs a QZ Tray request with the configured key', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    config(['maple.qz_certificate' => base64_encode('CERT'), 'maple.qz_private_key' => base64_encode($pem)]);
    $hash = hash('sha256', 'call');

    $this->actingAs($this->kasir)->get('/qz/certificate')->assertOk()->assertContent('CERT');
    $signature = $this->postJson('/qz/sign', ['request' => $hash])->assertOk()->getContent();

    expect(openssl_verify($hash, base64_decode($signature), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA512))->toBe(1);
    $this->postJson('/qz/sign', ['request' => 'anything else'])->assertUnprocessable();
});

it('answers empty without keys, so QZ Tray asks the cashier', function () {
    config(['maple.qz_certificate' => null, 'maple.qz_private_key' => null]);

    $this->actingAs($this->kasir)->get('/qz/certificate')->assertOk()->assertContent('');
    $this->postJson('/qz/sign', ['request' => hash('sha256', 'x')])->assertOk()->assertContent('');
});

it('signs only for staff who print', function () {
    $this->postJson('/qz/sign', ['request' => hash('sha256', 'x')])->assertUnauthorized();
    $this->actingAs(User::factory()->create())->postJson('/qz/sign', ['request' => hash('sha256', 'x')])->assertForbidden();
});
