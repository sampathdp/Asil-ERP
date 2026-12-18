<?php

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\ProfileController;
use App\Modules\Identity\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Public authentication endpoints (strict per-IP rate limit).
Route::middleware('throttle:auth')->prefix('auth')->name('auth.')->group(function (): void {
    Route::post('login', [AuthController::class, 'login'])->name('login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->name('forgot-password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->name('reset-password');
});

Route::middleware('authenticated')->group(function (): void {
    Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('profile/password', [ProfileController::class, 'changePassword'])
        ->middleware('throttle:auth')->name('profile.password');
    Route::get('profile/sessions', [ProfileController::class, 'sessions'])->name('profile.sessions');
    Route::delete('profile/sessions', [ProfileController::class, 'revokeOtherSessions'])->name('profile.sessions.revoke-others');
    Route::delete('profile/sessions/{session}', [ProfileController::class, 'revokeSession'])
        ->where('session', '[a-f0-9]{32}')->name('profile.sessions.revoke');

    Route::get('users/role-options', [UserController::class, 'roleOptions'])->name('users.role-options');
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->middleware('idempotent')->name('users.store');
    Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    Route::post('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
});
