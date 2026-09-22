<?php

use App\Http\Controllers\AuthController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// «База знаний»: SPA без сборки — Blade-каркас, данные и чат живут в public/js/app.js
// поверх JSON API (/api/collections/*). Весь контур закрыт входом; роли:
// admin — всё, curator — триаж/документы/базы, user — чат.

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::view('/', 'chat')->name('chat');

    Route::view('/curation', 'curation')
        ->middleware('role:'.User::ROLE_ADMIN.','.User::ROLE_CURATOR)
        ->name('curation');

    Route::view('/ai', 'ai')
        ->middleware('role:'.User::ROLE_ADMIN)
        ->name('ai');

    Route::view('/users', 'users')
        ->middleware('role:'.User::ROLE_ADMIN)
        ->name('users');
});
