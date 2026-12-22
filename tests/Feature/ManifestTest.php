<?php

use App\Models\Setting;

it('serves an installable manifest locked to landscape', function () {
    $res = $this->get('/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json');
    $m = $res->json();

    expect($m)->toMatchArray(['display' => 'standalone', 'orientation' => 'landscape', 'start_url' => '/dashboard', 'scope' => '/', 'background_color' => '#FCF8F4', 'theme_color' => '#FCF8F4'])
        ->and(collect($m['icons'])->pluck('sizes')->all())->toBe(['192x192', '512x512']);
    foreach ($m['icons'] as $icon) {
        expect(public_path(ltrim($icon['src'], '/')))->toBeFile();
        [$w, $h] = getimagesize(public_path(ltrim($icon['src'], '/')));
        expect("{$w}x{$h}")->toBe($icon['sizes']);
    }
});

it('names the app after the outlet setting', function () {
    Setting::put('app_name', 'Kopi Senja');

    expect($this->get('/manifest.webmanifest')->json('name'))->toBe('Kopi Senja');
});

it('links the manifest from every page', function () {
    $this->get('/login')->assertOk()->assertSee('rel="manifest"', false)->assertSee('name="theme-color"', false);
});
