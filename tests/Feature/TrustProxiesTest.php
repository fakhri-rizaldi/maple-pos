<?php

use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('web')->get('/_proxy', fn () => response()->json(['ip' => request()->ip(), 'url' => url('/x')]));
});

$headers = ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'pos.example.com'];

it('honours X-Forwarded-* from a private-network proxy', function () use ($headers) {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders($headers)->getJson('/_proxy')
        ->assertJson(['ip' => '203.0.113.9', 'url' => 'https://pos.example.com/x']);
});

it('ignores X-Forwarded-* from a public-IP caller', function () use ($headers) {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->withHeaders($headers)->getJson('/_proxy')
        ->assertJson(['ip' => '198.51.100.7'])->assertJsonMissing(['url' => 'https://pos.example.com/x']);
});

it('trims spaces in a TRUSTED_PROXIES list', function () {
    putenv('TRUSTED_PROXIES=10.0.0.0/8, 172.16.0.0/12 , 192.168.0.0/16');
    $this->refreshApplication();
    Route::middleware('web')->get('/_proxy', fn () => response()->json(['ip' => request()->ip()]));

    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.2'])->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->getJson('/_proxy')
        ->assertJson(['ip' => '203.0.113.9']);
    putenv('TRUSTED_PROXIES');
});
