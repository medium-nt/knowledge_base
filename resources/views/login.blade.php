<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Вход · База знаний</title>
<link rel="preload" href="{{ asset('css/app.css') }}" as="style">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body class="login-body">
<div class="login-wrap">
  <div class="login-card">
    <div class="ws">
      <div class="ws-mark">Б</div>
      <div>
        <div class="ws-name">База знаний</div>
        <div class="ws-plan">Ассистент по документам</div>
      </div>
    </div>

    <h1 class="login-title">Вход</h1>

    @if ($errors->any())
      <div class="login-error" role="alert">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/></svg>
        {{ $errors->first() }}
      </div>
    @endif

    <form method="post" action="{{ route('login.attempt') }}">
      @csrf
      <label class="field">
        <span>Email</span>
        <input type="email" name="email" value="{{ old('email') }}" required
          autocomplete="username" autofocus placeholder="name@company.ru">
      </label>
      <label class="field">
        <span>Пароль</span>
        <input type="password" name="password" required
          autocomplete="current-password" placeholder="••••••••">
      </label>
      <button class="login-btn" type="submit">Войти</button>
    </form>
  </div>
</div>
</body>
</html>
