<?php

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Route::middleware('web')->post('/_probe_back', fn () => back());
});

it('returns to X-Return-To when the browser trims the Referer to the origin', function () {
    $this->actingAs(User::factory()->create())
        ->post('/_probe_back', [], ['Referer' => url('/'), 'X-Return-To' => url('/kitchen')])
        ->assertRedirect(url('/kitchen'));
});

it('ignores an X-Return-To on another origin', function () {
    $this->actingAs(User::factory()->create())
        ->post('/_probe_back', [], ['Referer' => url('/pos'), 'X-Return-To' => 'https://evil.example/x'])
        ->assertRedirect(url('/pos'));
});
