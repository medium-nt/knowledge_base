<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>База знаний · Ассистент по документам</title>
<link rel="preload" href="{{ asset('css/app.css') }}" as="style">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
<div class="app">

  <nav class="sidebar" aria-label="Разделы ассистента">
    <div class="ws">
      <div class="ws-mark">Б</div>
      <div>
        <div class="ws-name">База знаний</div>
        <div class="ws-plan">Ассистент по документам</div>
      </div>
    </div>

    <div class="side-label">Базы знаний</div>
    <div id="collList"><div class="side-loading">Загружаем базы…</div></div>

    <div class="side-label">Диалоги</div>
    <button class="side-new" id="newDialog" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
      Новый диалог
    </button>
    <div id="dialogList"></div>
  </nav>

  <main class="main">
    <header class="topbar">
      <div class="crumb"><span id="crumbColl">База знаний</span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 18l6-6-6-6"/></svg>
        <b>Диалог</b>
      </div>
      @role('admin', 'curator')
      <a class="top-link" href="/curation" title="Очередь проблемных ответов и проверенные ответы">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 22h16M6 18h12M10 22v-4h4v4"/><path d="M12 2a7 7 0 0 0-4 12.7V18h8v-3.3A7 7 0 0 0 12 2z"/></svg>
        Триаж
      </a>
      @endrole
      @role('admin')
      <a class="top-link" href="/ai" title="Подключение ИИ-провайдеров">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2L3 14h7l-1 8 10-12h-7l1-8z"/></svg>
        ИИ
      </a>
      <a class="top-link" href="/users" title="Учётные записи и роли">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Пользователи
      </a>
      @endrole
      <div class="top-user">
        <span class="top-user-name">{{ auth()->user()->name }}</span>
        <form method="post" action="{{ route('logout') }}">
          @csrf
          <button class="top-link" type="submit">Выйти</button>
        </form>
      </div>
    </header>

    <div class="scroll" id="scroll">
      <div class="col">
        <div class="page-head">
          <div class="page-mark" id="pageMark">?</div>
          <div>
            <h1 id="pageTitle">База знаний</h1>
            <div class="page-meta" id="pageMeta">&nbsp;</div>
          </div>
        </div>
        <p class="page-desc" id="pageDesc">Задайте вопрос — ассистент найдёт ответ в документах базы и покажет источник каждого вывода.</p>

        <div class="notice">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>
          <div><b>ИИ может ошибаться.</b> Отвечает только по загруженным документам — важное проверяйте по первоисточнику.</div>
        </div>

        @role('admin', 'curator')
        <details class="doc-panel" id="docPanel">
          <summary>Документы <span class="doc-panel-count" id="docPanelCount"></span></summary>
          <div class="doc-body">
            <div class="doc-upload">
              <input type="file" id="docFile" multiple
                accept=".pdf,.docx,.md,.txt,.html,.htm" class="sr-only">
              <label class="upload-btn" for="docFile">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                Загрузить документы
              </label>
              <span class="doc-hint">PDF, DOCX, MD, TXT, HTML · до 20 МБ</span>
            </div>
            <input type="file" id="docReplace" class="sr-only"
              accept=".pdf,.docx,.md,.txt,.html,.htm" tabindex="-1" aria-hidden="true">
            <div class="doc-msg" id="docMsg" hidden></div>
            <div id="docList" class="doc-list"></div>
          </div>
        </details>
        @endrole

        <div id="messages"></div>
      </div>
    </div>

    <div class="dock">
      <div class="dock-inner">
        <div class="ask">
          <label for="question" class="sr-only">Ваш вопрос</label>
          <textarea id="question" rows="1" maxlength="2000" autocomplete="off"
            placeholder="Спросите по базе знаний…"></textarea>
          <div class="ask-row">
            <span class="ask-hint">Enter — отправить · Shift+Enter — перенос строки</span>
            <span class="counter" id="counter">0 / 2000</span>
            <button class="send-btn" id="sendBtn" disabled type="button">
              Спросить
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>
            </button>
          </div>
        </div>
      </div>
    </div>
  </main>
</div>

<script src="{{ asset('js/app.js') }}" defer></script>
</body>
</html>
