<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Пользователи · База знаний</title>
<link rel="preload" href="{{ asset('css/app.css') }}" as="style">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body class="cur-body" data-me="{{ auth()->id() }}">
<div class="cur-app">

  <header class="cur-head">
    <a class="cur-back" href="/">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
      <span>К чату</span>
    </a>
    <div class="cur-title">
      <div class="ws-mark">Б</div>
      <div>
        <div class="cur-name">Пользователи</div>
        <div class="cur-sub">Учётные записи и роли доступа</div>
      </div>
    </div>
    <div class="top-user">
      <span class="top-user-name">{{ auth()->user()->name }}</span>
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="top-link" type="submit">Выйти</button>
      </form>
    </div>
  </header>

  <main class="cur-main">
    <div class="pane-head">
      <button class="btn" id="userNew" type="button">+ Новый пользователь</button>
    </div>
    <div class="pane-hint">admin — всё (ИИ, пользователи), curator — триаж/документы/базы, user — чат.
      Роль меняется сразу после подтверждения; собственную роль изменить нельзя.
      Удаление безвозвратно убирает отзывы пользователя; диалоги остаются без автора.
      Создать администратора можно и из консоли: <code>php artisan kb:create-admin</code>.</div>

    <div class="users-wrap">
      <table class="users-table">
        <thead>
          <tr>
            <th>Пользователь</th>
            <th>Email</th>
            <th>Роль</th>
            <th>Активность</th>
            <th>Создан</th>
            <th class="th-actions"></th>
          </tr>
        </thead>
        <tbody id="userRows"></tbody>
      </table>
    </div>

    <form class="corr-form" id="userForm" hidden>
      <h3>Новый пользователь</h3>
      <label class="field">
        <span>Имя</span>
        <input id="userName" maxlength="100" required placeholder="Например: Мария Петрова">
      </label>
      <label class="field">
        <span>Email</span>
        <input id="userEmail" type="email" maxlength="200" required placeholder="maria@company.ru">
      </label>
      <label class="field">
        <span>Пароль</span>
        <input id="userPassword" type="password" autocomplete="new-password" minlength="8"
          required placeholder="Минимум 8 символов">
      </label>
      <label class="field">
        <span>Роль</span>
        <select id="userRole">
          <option value="user">user — чат</option>
          <option value="curator">curator — триаж, документы, базы</option>
          <option value="admin">admin — всё</option>
        </select>
      </label>
      <div class="form-actions">
        <button class="btn" type="button" id="userSave">Создать</button>
        <button class="btn-ghost" type="button" id="userCancel">Отмена</button>
      </div>
    </form>
  </main>
</div>

<script src="{{ asset('js/users.js') }}" defer></script>
</body>
</html>
