<?php

// Crafted-input-only endpoints: the UI always sends well-formed rows, so a raw key never reaches a person.
const NESTED_MESSAGES_ALLOWED = [
    'AccessController.php' => 'permission matrix is built from checkboxes',
    'NotificationSettingController.php' => 'toggle matrix is built from switches',
    'GuestOrderController.php' => 'cart rows come from the QR menu, never typed',
    'FeedbackController.php' => 'rating rows come from star pickers',
];

it('gives every nested row rule a readable message', function () {
    $missing = collect(Symfony\Component\Finder\Finder::create()->files()->name('*.php')->in([app_path('Http/Requests'), app_path('Http/Controllers')]))
        ->filter(fn ($f) => preg_match("/'\w+\.\*\./", $f->getContents()))
        ->reject(fn ($f) => isset(NESTED_MESSAGES_ALLOWED[$f->getFilename()]))
        ->reject(fn ($f) => str_contains($f->getContents(), ':position') || str_contains($f->getContents(), 'function messages'))
        ->map(fn ($f) => $f->getFilename())->values()->all();

    expect($missing)->toBe([]);
});
