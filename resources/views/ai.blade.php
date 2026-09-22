<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>ИИ-подключение · База знаний</title>
<link rel="preload" href="{{ asset('css/app.css') }}" as="style">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body class="cur-body">
<div class="cur-app">

  <header class="cur-head">
    <a class="cur-back" href="/">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
      <span>К чату</span>
    </a>
    <div class="cur-title">
      <div class="ws-mark">Б</div>
      <div>
        <div class="cur-name">ИИ-подключение</div>
        <div class="cur-sub">Генерация ответов и эмбеддинги · переключение без правки кода</div>
      </div>
    </div>
    <div class="top-user">
      <a class="top-link" href="/users">Пользователи</a>
      <span class="top-user-name">{{ auth()->user()->name }}</span>
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="top-link" type="submit">Выйти</button>
      </form>
    </div>
  </header>

  <main class="cur-main ai-main">
    <section class="corr-form" id="llmForm">
      <h3>Генерация ответов (LLM)</h3>
      <div class="pane-hint">Переключается мгновенно, переиндексация не нужна — чат и документы работают как были.</div>
      <label class="field">
        <span>Провайдер</span>
        <select id="llmDriver">
          <option value="gigachat">GigaChat</option>
          <option value="openai-compatible">OpenAI-совместимый (GPT, DeepSeek, OpenRouter, Ollama…)</option>
          <option value="anthropic">Anthropic (Claude)</option>
        </select>
      </label>
      <label class="field">
        <span>Модель</span>
        <input id="llmModel" maxlength="100" placeholder="Например: GigaChat-Max">
      </label>
      <label class="field">
        <span>API-ключ</span>
        <input id="llmKey" type="password" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять сохранённый">
      </label>
      <label class="field ai-url-field">
        <span>Base URL (для OpenAI-совместимого)</span>
        <input id="llmUrl" placeholder="https://api.openai.com/v1">
      </label>
      <div class="form-actions">
        <button class="btn-ghost" type="button" id="llmTest">Проверить подключение</button>
        <button class="btn" type="button" id="llmSave">Сохранить</button>
      </div>
      <div class="ai-result" id="llmResult" hidden></div>
    </section>

    <section class="corr-form" id="embedForm">
      <h3>Эмбеддинги (поиск по документам)</h3>
      <div class="pane-hint">Смена модели пересчитывает все векторы базы. Пока идёт переиндексация,
        чат отвечает по старому индексу, загрузка документов приостановлена.</div>
      <label class="field">
        <span>Провайдер</span>
        <select id="embDriver">
          <option value="gigachat">GigaChat Embeddings</option>
          <option value="openai-compatible">OpenAI-совместимый</option>
        </select>
      </label>
      <label class="field">
        <span>Модель</span>
        <input id="embModel" maxlength="100" placeholder="Например: EmbeddingsGigaR">
      </label>
      <label class="field">
        <span>API-ключ</span>
        <input id="embKey" type="password" autocomplete="new-password" placeholder="Оставьте пустым, чтобы не менять сохранённый">
      </label>
      <label class="field ai-url-field">
        <span>Base URL (для OpenAI-совместимого)</span>
        <input id="embUrl" placeholder="https://api.openai.com/v1">
      </label>
      <div class="form-actions">
        <button class="btn-ghost" type="button" id="embTest">Проверить подключение</button>
        <button class="btn" type="button" id="embSave">Сохранить и переиндексировать</button>
      </div>
      <div class="ai-result" id="embResult" hidden></div>
      <div class="ai-reindex" id="reindexBox" hidden>
        <div class="ai-reindex-title">Переиндексация</div>
        <div class="ai-reindex-progress"><div class="ai-reindex-bar" id="reindexBar"></div></div>
        <div class="ai-reindex-note" id="reindexNote"></div>
      </div>
    </section>
  </main>
</div>

<script src="{{ asset('js/ai.js') }}" defer></script>
</body>
</html>
