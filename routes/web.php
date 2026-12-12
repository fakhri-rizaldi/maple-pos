<?php

use App\Http\Controllers\Auth\PinLoginController;
use App\Http\Middleware\EnsureUserCanSignIn;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login')->name('home');

// Component catalog for developers; never exposed in production.
if (app()->environment(['local', 'testing'])) {
    Route::inertia('dev/kit', 'dev/kit')->name('dev.kit');
}

Route::middleware('guest')->group(function () {
    Route::get('login', [PinLoginController::class, 'create'])->name('login');
    Route::post('login', [PinLoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::post('logout', [PinLoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware(['auth', EnsureUserCanSignIn::class])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});
