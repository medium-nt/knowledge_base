<?php

use App\AI\Exceptions\EmbeddingException;
use App\AI\Exceptions\LlmException;
use App\Http\Middleware\EnsureRole;
use App\Services\Ingestion\IngestionException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API живёт в том же origin на сессии, что и Blade-страницы. Кука
        // сессии шифруется web-группой, поэтому для /api/* нужен полный
        // stateful-набор (как у Sanctum SPA): расшифровка куки → сессия →
        // CSRF; дальше роуты под auth (X-CSRF-TOKEN из meta).
        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ValidateCsrfToken::class,
        ]);

        $middleware->alias([
            'role' => EnsureRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Гость в закрытом контуре: API отвечает 401 JSON, страницы уводит на логин.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Требуется вход в систему.'], 401);
            }

            return redirect('/login');
        });

        // Сбой ИИ-провайдера в чате: 502 с понятным сообщением вместо 500.
        $exceptions->render(function (LlmException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'ИИ-провайдер недоступен: '.mb_substr($e->getMessage(), 0, 200)], 502);
            }

            return null;
        });

        // Сбой эмбеддинг-провайдера (проверка ключа, переиндексация): тот же контракт 502.
        $exceptions->render(function (EmbeddingException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Эмбеддинг-провайдер недоступен: '.mb_substr($e->getMessage(), 0, 200)], 502);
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
