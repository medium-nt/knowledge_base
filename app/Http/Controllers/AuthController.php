<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Вход и выход по сессии: страница логина, авторизация по email/паролю
 * (сидовые пользователи admin/curator/user), выход с очисткой сессии.
 */
final class AuthController extends Controller
{
    /**
     * Страница входа для гостя.
     */
    public function show(): View
    {
        return view('login');
    }

    /**
     * Проверить креды, залогинить и обновить сессию (анти-фиксация).
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            return back()
                ->withErrors(['email' => 'Неверный email или пароль.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect('/');
    }

    /**
     * Выйти: сброс auth, сессии и CSRF-токена.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
