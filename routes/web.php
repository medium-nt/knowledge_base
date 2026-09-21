<?php

use Illuminate\Support\Facades\Route;

// «База знаний»: SPA без сборки — Blade-каркас, данные и чат живут в public/js/app.js
// поверх JSON API (/api/collections/*).
Route::view('/', 'chat');
