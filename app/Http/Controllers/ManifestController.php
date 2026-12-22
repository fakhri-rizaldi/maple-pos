<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;

/** Lets staff install the POS from Chrome ("Install app"); the installed app opens full screen and stays landscape. Public: the login page links it. */
class ManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $name = Setting::get('app_name');

        return response()->json([
            'name' => $name,
            'short_name' => Setting::get('short_name') ?: $name,
            'start_url' => '/dashboard',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'landscape',
            'background_color' => '#FCF8F4',
            'theme_color' => '#FCF8F4',
            'icons' => [
                ['src' => '/icons/maple-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/icons/maple-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json']);
    }
}
