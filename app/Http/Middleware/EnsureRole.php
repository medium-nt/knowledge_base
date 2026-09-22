<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Пропускает только перечисленные роли (role:admin,curator).
 * Для API — 403 JSON, для страницы — тихий возврат на чат.
 */
final class EnsureRole
{
    /**
     * Проверить роль пользователя против белого списка.
     *
     * @param  Closure(Request): SymfonyResponse  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): SymfonyResponse
    {
        $user = $request->user();

        if ($user === null || ! in_array($user->role, $roles, true)) {
            if ($request->is('api/*') || $request->expectsJson()) {
                abort(403, 'Недостаточно прав.');
            }

            return redirect('/');
        }

        return $next($request);
    }
}
