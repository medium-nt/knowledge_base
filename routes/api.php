<?php

use App\Http\Controllers\Api\AiSettingsApiController;
use App\Http\Controllers\Api\ChatApiController;
use App\Http\Controllers\Api\CollectionApiController;
use App\Http\Controllers\Api\CorrectionApiController;
use App\Http\Controllers\Api\DocumentApiController;
use App\Http\Controllers\Api\FeedbackApiController;
use App\Http\Controllers\Api\TriageApiController;
use App\Http\Controllers\Api\UserApiController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// API чат-рантайма базы знаний. Весь контур за входом (session auth);
// роли: admin — всё, curator — контент и самоисправление, user — чат.

Route::middleware('auth')->group(function (): void {
    Route::get('/collections', [CollectionApiController::class, 'index']);
    Route::get('/collections/{collection}', [CollectionApiController::class, 'show']);

    Route::post('/collections/{collection}/ask', [ChatApiController::class, 'ask']);
    Route::get('/collections/{collection}/messages', [ChatApiController::class, 'history']);
    Route::get('/collections/{collection}/sessions', [ChatApiController::class, 'sessions']);
    Route::delete('/collections/{collection}/sessions/{session}', [ChatApiController::class, 'destroySession']);

    Route::post('/collections/{collection}/messages/{message}/feedback', [FeedbackApiController::class, 'store']);

    // Самоисправление, документы и управление базами — зона куратора и админа.
    Route::middleware('role:'.User::ROLE_ADMIN.','.User::ROLE_CURATOR)->group(function (): void {
        Route::post('/collections', [CollectionApiController::class, 'store']);
        Route::patch('/collections/{collection}', [CollectionApiController::class, 'update']);
        Route::delete('/collections/{collection}', [CollectionApiController::class, 'destroy']);

        Route::get('/collections/{collection}/triage', [TriageApiController::class, 'index']);
        Route::patch('/feedback/{feedback}/dismiss', [TriageApiController::class, 'dismiss']);

        Route::get('/collections/{collection}/corrections', [CorrectionApiController::class, 'index']);
        Route::post('/collections/{collection}/corrections', [CorrectionApiController::class, 'store']);
        Route::patch('/collections/{collection}/corrections/{correction}', [CorrectionApiController::class, 'update']);
        Route::delete('/collections/{collection}/corrections/{correction}', [CorrectionApiController::class, 'destroy']);

        Route::get('/collections/{collection}/documents', [DocumentApiController::class, 'index']);
        Route::post('/collections/{collection}/documents', [DocumentApiController::class, 'store']);
        Route::post('/collections/{collection}/documents/{document}/replace', [DocumentApiController::class, 'replace']);
        Route::delete('/collections/{collection}/documents/{document}', [DocumentApiController::class, 'destroy']);
    });

    // Подключения ИИ и переиндексация — только админ.
    Route::middleware('role:'.User::ROLE_ADMIN)->prefix('ai')->group(function (): void {
        Route::get('/settings', [AiSettingsApiController::class, 'settings']);
        Route::post('/test-llm', [AiSettingsApiController::class, 'testLlm']);
        Route::put('/llm', [AiSettingsApiController::class, 'saveLlm']);
        Route::post('/test-embedding', [AiSettingsApiController::class, 'testEmbedding']);
        Route::put('/embedding', [AiSettingsApiController::class, 'saveEmbedding']);
        Route::get('/reindex', [AiSettingsApiController::class, 'reindexState']);
    });

    // Управление пользователями — только админ.
    Route::middleware('role:'.User::ROLE_ADMIN)->prefix('users')->group(function (): void {
        Route::get('/', [UserApiController::class, 'index']);
        Route::post('/', [UserApiController::class, 'store']);
        Route::patch('/{user}', [UserApiController::class, 'update']);
        Route::patch('/{user}/password', [UserApiController::class, 'password']);
        Route::delete('/{user}', [UserApiController::class, 'destroy']);
    });
});
