<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login')->name('home');

// Component catalog for developers; never exposed in production.
if (app()->environment(['local', 'testing'])) {
    Route::inertia('dev/kit', 'dev/kit')->name('dev.kit');
}

Route::middleware(['auth'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});
