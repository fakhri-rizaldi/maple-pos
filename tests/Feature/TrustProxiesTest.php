<?php

use Illuminate\Support\Facades\Route;

it('honours X-Forwarded-For and X-Forwarded-Proto from the proxy', function () {
    Route::middleware('web')->get('/_proxy', fn () => response()->json(['ip' => request()->ip(), 'url' => url('/x')]));

    $this->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'pos.example.com'])
        ->getJson('/_proxy')
        ->assertJson(['ip' => '203.0.113.9', 'url' => 'https://pos.example.com/x']);
});
