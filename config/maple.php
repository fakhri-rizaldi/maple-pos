<?php

// Read via config() so values survive `config:cache`.
return [
    'owner_username' => env('OWNER_USERNAME'),
    'owner_pin' => env('OWNER_PIN'),
    // Allows `php artisan maple:demo-history` (fake order history). Keep false on a real outlet.
    'demo_data' => env('MAPLE_DEMO_DATA', false),
    // QZ Tray signing keys, each file base64-encoded on one line (docs/printer.md).
    'qz_certificate' => env('QZ_CERTIFICATE'),
    'qz_private_key' => env('QZ_PRIVATE_KEY'),
];
