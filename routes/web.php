<?php

use App\Http\Controllers\Auth\PinLoginController;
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

Route::middleware(['auth'])->group(function () {
    Route::post('logout', [PinLoginController::class, 'destroy'])->name('logout');
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});
