<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;

// The bucket stays private: /media streams uploads through the app. Guest-facing images are public; receipt photos and staff avatars need a sign-in.
beforeEach(function () {
    Storage::fake('public');
    Storage::disk('public')->put('menu/burger.jpg', 'burger-bytes');
    Storage::disk('public')->put('goods-receipts/nota.jpg', 'nota-bytes');
    Storage::disk('public')->put('avatars/tazrin.jpg', 'avatar-bytes');
});

it('serves guest-facing images to anyone, cacheable', function () {
    $res = $this->get('/media/menu/burger.jpg')->assertOk();

    expect($res->streamedContent())->toBe('burger-bytes')
        ->and($res->headers->get('Content-Type'))->toStartWith('image/jpeg')
        ->and($res->headers->get('Cache-Control'))->toContain('max-age=86400');
});

it('keeps receipt photos and staff avatars for signed-in staff', function () {
    $this->get('/media/goods-receipts/nota.jpg')->assertNotFound();
    $this->get('/media/avatars/tazrin.jpg')->assertNotFound();

    $this->seed(PermissionSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($u) => $u->assignRole('Dapur')));
    expect($this->get('/media/goods-receipts/nota.jpg')->assertOk()->streamedContent())->toBe('nota-bytes');
    $this->get('/media/avatars/tazrin.jpg')->assertOk();
});

it('refuses unknown folders, missing files and path tricks', function (string $path) {
    $this->get("/media/$path")->assertNotFound();
})->with(['menu/missing.jpg', 'secrets/key.txt', 'menu/../goods-receipts/nota.jpg', '..%2F.env']);
