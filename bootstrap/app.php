<?php

use App\AI\Exceptions\LlmException;
use App\Services\Ingestion\IngestionException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Сбой ИИ-провайдера в чате: 502 с понятным сообщением вместо 500.
        $exceptions->render(function (LlmException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'ИИ-провайдер недоступен: '.mb_substr($e->getMessage(), 0, 200)], 502);
            }

            return null;
        });

        // Конфликт ingestion-а (дубликат файла): 409 вместо 500.
        $exceptions->render(function (IngestionException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 409);
            }

            return null;
        });
    })->create();
