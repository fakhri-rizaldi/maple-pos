<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\Auth\PinLoginController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\UserController;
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

    Route::middleware('can:master.users')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/reset-pin', [UserController::class, 'resetPin'])->name('users.reset-pin');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });

    // Per-field-group permission checks live in the controller (settings.outlet / settings.printer).
    Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
    Route::post('settings/queue-token', [SettingController::class, 'regenerateToken'])->middleware('can:settings.outlet')->name('settings.queue-token');

    Route::middleware('can:settings.access')->group(function () {
        Route::get('access', [AccessController::class, 'index'])->name('access.index');
        Route::put('access', [AccessController::class, 'update'])->name('access.update');
        Route::post('access/roles', [AccessController::class, 'storeRole'])->name('access.roles.store');
    });
});
