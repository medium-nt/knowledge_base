<?php

use App\Http\Controllers\Api\ChatApiController;
use App\Http\Controllers\Api\CollectionApiController;
use App\Http\Controllers\Api\CorrectionApiController;
use App\Http\Controllers\Api\DocumentApiController;
use App\Http\Controllers\Api\FeedbackApiController;
use App\Http\Controllers\Api\TriageApiController;
use Illuminate\Support\Facades\Route;

// API чат-рантайма базы знаний. Auth появится на этапе ролей (этап 6),
// до этого эндпоинты открыты внутри контура установки.

Route::get('/collections', [CollectionApiController::class, 'index']);
Route::get('/collections/{collection}', [CollectionApiController::class, 'show']);

Route::post('/collections/{collection}/ask', [ChatApiController::class, 'ask']);
Route::get('/collections/{collection}/messages', [ChatApiController::class, 'history']);
Route::get('/collections/{collection}/sessions', [ChatApiController::class, 'sessions']);
Route::delete('/collections/{collection}/sessions/{session}', [ChatApiController::class, 'destroySession']);

// Самоисправление: фидбек на ответы, триаж куратора, проверенные ответы.
Route::post('/collections/{collection}/messages/{message}/feedback', [FeedbackApiController::class, 'store']);
Route::get('/collections/{collection}/triage', [TriageApiController::class, 'index']);
Route::patch('/feedback/{feedback}/dismiss', [TriageApiController::class, 'dismiss']);

Route::get('/collections/{collection}/corrections', [CorrectionApiController::class, 'index']);
Route::post('/collections/{collection}/corrections', [CorrectionApiController::class, 'store']);
Route::patch('/collections/{collection}/corrections/{correction}', [CorrectionApiController::class, 'update']);
Route::delete('/collections/{collection}/corrections/{correction}', [CorrectionApiController::class, 'destroy']);

Route::get('/collections/{collection}/documents', [DocumentApiController::class, 'index']);
Route::post('/collections/{collection}/documents', [DocumentApiController::class, 'store']);
Route::delete('/collections/{collection}/documents/{document}', [DocumentApiController::class, 'destroy']);
