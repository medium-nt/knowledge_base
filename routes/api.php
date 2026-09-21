<?php

use App\Http\Controllers\Api\ChatApiController;
use App\Http\Controllers\Api\CollectionApiController;
use App\Http\Controllers\Api\DocumentApiController;
use Illuminate\Support\Facades\Route;

// API чат-рантайма базы знаний. Auth появится на этапе ролей (этап 6),
// до этого эндпоинты открыты внутри контура установки.

Route::get('/collections', [CollectionApiController::class, 'index']);
Route::get('/collections/{collection}', [CollectionApiController::class, 'show']);

Route::post('/collections/{collection}/ask', [ChatApiController::class, 'ask']);
Route::get('/collections/{collection}/messages', [ChatApiController::class, 'history']);
Route::get('/collections/{collection}/sessions', [ChatApiController::class, 'sessions']);
Route::delete('/collections/{collection}/sessions/{session}', [ChatApiController::class, 'destroySession']);

Route::get('/collections/{collection}/documents', [DocumentApiController::class, 'index']);
Route::post('/collections/{collection}/documents', [DocumentApiController::class, 'store']);
Route::delete('/collections/{collection}/documents/{document}', [DocumentApiController::class, 'destroy']);
