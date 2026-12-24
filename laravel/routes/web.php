<?php

use App\Http\Controllers\Auth\DeviceLockController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Dashboard\AccountController;
use App\Http\Controllers\Dashboard\PageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest pages: login, register, device lock
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:30,1')->name('login.store');

    Route::get('/register', [RegisterController::class, 'show'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:10,1')->name('register.store');

    Route::get('/device-locked', [DeviceLockController::class, 'show'])->name('device.locked');
    Route::post('/device-locked', [DeviceLockController::class, 'store'])->middleware('throttle:5,1')->name('device.request');
});

/*
|--------------------------------------------------------------------------
| Signed-in app (bound device + single active session only)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'device.session'])->group(function () {
    Route::get('/', [PageController::class, 'home'])->name('home');
    Route::get('/templates', [PageController::class, 'templates'])->name('templates');
    Route::get('/designs', [PageController::class, 'designs'])->name('designs');
    Route::get('/plans', [PageController::class, 'plans'])->name('plans');

    Route::get('/account', [AccountController::class, 'show'])->name('account');
    Route::put('/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:6,1')->name('account.password');

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});
