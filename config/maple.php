<?php

// Read via config() so values survive `config:cache`.
return [
    'owner_username' => env('OWNER_USERNAME'),
    'owner_pin' => env('OWNER_PIN'),
];
